<?php

namespace App\Services;

use App\Models\WipLabelStageCheck;
use App\Models\WipLabelStageCheckAttempt;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Single entry point for writing rows into `wip_label_stage_check_attempts`.
 *
 * Why a service instead of inline `Model::create(...)` calls at every site:
 *   - Computes `attempt_no` atomically with the insert (locks the parent check row, reads
 *     `MAX(attempt_no)`, inserts, retries once on the unique-index race).
 *   - Denormalizes scope keys (planning, label, stage, check_type, reference_key,
 *     printing_master_id) from the parent check so callers don't have to.
 *   - Swallows logging-only errors so a failure here NEVER breaks the operator workflow.
 *
 * @see \App\Models\WipLabelStageCheckAttempt
 */
class WipLabelStageCheckAttemptService
{
    /**
     * Append one attempt row for the given stage check.
     *
     * @param  WipLabelStageCheck  $check   Parent stage-check row this attempt belongs to.
     * @param  string              $result  One of WipLabelStageCheckAttempt::RESULT_*.
     * @param  array{
     *     actual_value?: mixed,
     *     expected_value_snapshot?: mixed,
     *     failure_reason?: string|null,
     *     payload_json?: array<mixed>|null,
     *     station_identifier?: string|null,
     *     attempted_by?: int|null,
     *     attempted_at?: \DateTimeInterface|string|null,
     * }                          $context
     */
    public function recordAttempt(
        WipLabelStageCheck $check,
        string $result,
        array $context = []
    ): ?WipLabelStageCheckAttempt {
        if (! in_array($result, [
            WipLabelStageCheckAttempt::RESULT_PASSED,
            WipLabelStageCheckAttempt::RESULT_FAILED,
            WipLabelStageCheckAttempt::RESULT_SKIPPED,
        ], true)) {
            return null;
        }

        try {
            return DB::transaction(function () use ($check, $result, $context) {
                $checkId = (int) $check->id;
                if ($checkId <= 0) {
                    return null;
                }

                $lastAttemptNo = (int) WipLabelStageCheckAttempt::query()
                    ->where('wip_label_stage_check_id', $checkId)
                    ->lockForUpdate()
                    ->max('attempt_no');

                return $this->insertAttempt(
                    $check,
                    $result,
                    $context,
                    $lastAttemptNo + 1
                );
            });
        } catch (QueryException $e) {
            // Race on the unique (check_id, attempt_no) index — try once more without lock.
            if ($this->isUniqueAttemptNoCollision($e)) {
                return $this->retryInsertAfterRace($check, $result, $context);
            }
            $this->reportSilentlySwallowed($e);
            return null;
        } catch (Throwable $e) {
            $this->reportSilentlySwallowed($e);
            return null;
        }
    }

    private function retryInsertAfterRace(
        WipLabelStageCheck $check,
        string $result,
        array $context
    ): ?WipLabelStageCheckAttempt {
        try {
            $lastAttemptNo = (int) WipLabelStageCheckAttempt::query()
                ->where('wip_label_stage_check_id', (int) $check->id)
                ->max('attempt_no');

            return $this->insertAttempt($check, $result, $context, $lastAttemptNo + 1);
        } catch (Throwable $e) {
            $this->reportSilentlySwallowed($e);
            return null;
        }
    }

    private function insertAttempt(
        WipLabelStageCheck $check,
        string $result,
        array $context,
        int $attemptNo
    ): WipLabelStageCheckAttempt {
        return WipLabelStageCheckAttempt::create([
            'wip_label_stage_check_id' => (int) $check->id,
            'attempt_no' => $attemptNo,
            'production_planning_id' => (int) $check->production_planning_id,
            'wip_label_id' => (int) $check->wip_label_id,
            'model_stage_id' => (int) $check->model_stage_id,
            'stage_id' => $check->stage_id !== null ? (int) $check->stage_id : null,
            'check_type' => (string) $check->check_type,
            'reference_key' => $check->reference_key,
            'printing_master_id' => $check->printing_master_id !== null
                ? (int) $check->printing_master_id
                : null,
            'result' => $result,
            'actual_value' => $this->stringifyOrNull($context['actual_value'] ?? null),
            'expected_value_snapshot' => $this->stringifyOrNull(
                $context['expected_value_snapshot'] ?? null
            ),
            'failure_reason' => $this->trimOrNull($context['failure_reason'] ?? null),
            'payload_json' => $this->normalizePayload($context['payload_json'] ?? null),
            'station_identifier' => $this->trimOrNull($context['station_identifier'] ?? null),
            'attempted_by' => array_key_exists('attempted_by', $context)
                ? ($context['attempted_by'] !== null ? (int) $context['attempted_by'] : null)
                : (auth()->id() ?: null),
            'attempted_at' => $context['attempted_at'] ?? now(),
        ]);
    }

    private function stringifyOrNull(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (is_scalar($value) || $value instanceof \Stringable) {
            $string = (string) $value;
            return $string === '' ? null : $string;
        }
        $encoded = json_encode($value);
        return $encoded === false || $encoded === 'null' ? null : $encoded;
    }

    private function trimOrNull(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $string = trim((string) $value);
        return $string === '' ? null : $string;
    }

    /**
     * @param  mixed  $payload
     * @return array<mixed>|null
     */
    private function normalizePayload(mixed $payload): ?array
    {
        if ($payload === null) {
            return null;
        }
        if (is_array($payload)) {
            return $payload;
        }
        if (is_string($payload) && $payload !== '') {
            $decoded = json_decode($payload, true);
            return is_array($decoded) ? $decoded : ['raw' => $payload];
        }
        return null;
    }

    private function isUniqueAttemptNoCollision(QueryException $e): bool
    {
        $message = strtolower((string) $e->getMessage());
        return str_contains($message, 'duplicate entry')
            && str_contains($message, 'wlsca_check_attempt_no_unique');
    }

    private function reportSilentlySwallowed(Throwable $e): void
    {
        try {
            // Logging is best-effort; never propagate failures from this layer to the caller.
            \Log::warning('WipLabelStageCheckAttemptService failed to record attempt', [
                'error' => $e->getMessage(),
            ]);
        } catch (Throwable) {
            // ignore
        }
    }
}
