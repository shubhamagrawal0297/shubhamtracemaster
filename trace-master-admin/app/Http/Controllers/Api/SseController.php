<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\WipLabelStageCheckTypeResolver;
use App\Support\WipPrintStageCheckKeys;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;

class SseController extends Controller
{
    public function __construct(
        private readonly WipLabelStageCheckTypeResolver $wipLabelStageCheckTypeResolver
    ) {
    }

    /**
     * How often (seconds) to check for changes while the client is idle.
     */
    private const POLL_INTERVAL = 1;

    /**
     * Maximum seconds to keep the SSE connection alive before forcing a reconnect.
     * Keeps PHP memory clean; client EventSource auto-reconnects.
     */
    private const MAX_LIFETIME = 90;

    /**
     * Stream SSE events to the client.
     *
     * Query params:
     *   model_stage_id  (optional) – scope wip_label_stage_checks to a specific stage
     *   since           (optional) – ISO timestamp; treat anything newer as a change
     */
    public function stream(Request $request, int $production_planning_id)
    {
        // EventSource cannot send Authorization headers, so we accept the token
        // as a query parameter and validate it manually here.
        $rawToken = $request->query('token');
        if (!$rawToken) {
            abort(401, 'Unauthenticated');
        }

        $pat = PersonalAccessToken::findToken($rawToken);
        if (!$pat || !$pat->tokenable) {
            abort(401, 'Unauthenticated');
        }

        $modelStageId = $request->query('model_stage_id') ? (int) $request->query('model_stage_id') : null;

        // Initialise cursors to the latest timestamps already in the DB.
        // We only push events for changes that happen AFTER the connection opens.
        $cursors = $this->latestTimestamps($production_planning_id, $modelStageId);

        return response()->stream(function () use ($production_planning_id, $modelStageId, $cursors) {
            $startedAt = time();

            // Disable output buffering so data reaches the client immediately.
            while (ob_get_level() > 0) {
                ob_end_flush();
            }

            // Send an initial "connected" event so the frontend knows the stream is alive.
            $this->emit('connected', [
                'production_planning_id' => $production_planning_id,
                'model_stage_id'         => $modelStageId,
                'server_time'            => now()->toISOString(),
            ]);

            while (true) {
                // Respect max lifetime — client EventSource reconnects automatically.
                if ((time() - $startedAt) >= self::MAX_LIFETIME) {
                    $this->emit('reconnect', ['reason' => 'max_lifetime']);
                    break;
                }

                // Abort if the client disconnected.
                if (connection_aborted()) {
                    break;
                }

                sleep(self::POLL_INTERVAL);

                // Re-check after sleep in case client dropped.
                if (connection_aborted()) {
                    break;
                }

                $latest = $this->latestTimestamps($production_planning_id, $modelStageId);
                $changed = $this->detectChanges($cursors, $latest);

                if (!empty($changed)) {
                    // Advance cursors so we don't re-emit the same change.
                    foreach ($changed as $table => $_) {
                        $cursors[$table] = $latest[$table];
                    }

                    if (array_key_exists('production_planning_stages', $changed)) {
                        $completed = $this->latestCompletedPlanningStageSnapshot($production_planning_id, $modelStageId);
                        if ($completed !== null) {
                            $this->emit('stage_completed', [
                                'production_planning_id' => $production_planning_id,
                                'model_stage_id' => (int) ($completed->model_stage_id ?? 0),
                                'next_model_stage_id' => $completed->next_model_stage_id !== null
                                    ? (int) $completed->next_model_stage_id
                                    : null,
                                'next_stage_name' => $completed->next_stage_name !== null
                                    ? (string) $completed->next_stage_name
                                    : null,
                                'server_time' => now()->toISOString(),
                            ]);
                        }
                    }

                    $isWipStageContext = $this->isWipStageContext($production_planning_id, $modelStageId);
                    $emittedWipGeneratedEvent = false;
                    if ($isWipStageContext) {
                        // For WIP stage: emit wip_label_generated once the checklist is ready but print is not
                        // finalized yet. After print (or other post-ready checklist updates), emit
                        // station_checks_updated so clients refresh without re-firing the generation event.
                        if (array_key_exists('wip_labels', $changed) || array_key_exists('wip_label_stage_checks', $changed)) {
                            $latestWipLabel = $this->latestWipLabelSnapshot($production_planning_id, $modelStageId);
                            $wipLabelId = (int) ($latestWipLabel->id ?? 0);
                            $checklistReady = $latestWipLabel !== null
                                && $this->isChecklistReadyForGeneratedLabel(
                                    $production_planning_id,
                                    $modelStageId,
                                    $wipLabelId
                                );
                            $printNotFinalized = $checklistReady && ! $this->hasFinalizedPrintStatusForLabel(
                                $production_planning_id,
                                $modelStageId,
                                $wipLabelId
                            );

                            if ($checklistReady && $printNotFinalized) {
                                $payload = [
                                    'production_planning_id' => $production_planning_id,
                                    'model_stage_id' => $modelStageId,
                                    'wip_label_id' => $wipLabelId,
                                    'wip_code' => (string) ($latestWipLabel->wip_code ?? ''),
                                    'server_time' => now()->toISOString(),
                                ];
                                if ($this->isMqttValidationWipStage($production_planning_id, $modelStageId)) {
                                    $this->emit('wip_generate_completed', $payload);
                                } else {
                                    $this->emit('wip_label_generated', $payload);
                                }
                                $emittedWipGeneratedEvent = true;
                            } elseif (
                                $checklistReady
                                && ! $emittedWipGeneratedEvent
                                && (
                                    array_key_exists('wip_label_stage_checks', $changed)
                                    || (
                                        array_key_exists('wip_labels', $changed)
                                        && $this->hasFinalizedPrintStatusForLabel(
                                            $production_planning_id,
                                            $modelStageId,
                                            $wipLabelId
                                        )
                                    )
                                )
                            ) {
                                // Stage checks and/or WIP label row updated after checklist was ready (e.g. print
                                // completes: stage_checks + is_printed). Emit only after DB timestamps advance.
                                $this->emit('station_checks_updated', [
                                    'production_planning_id' => $production_planning_id,
                                    'model_stage_id' => $modelStageId,
                                    'wip_label_id' => $wipLabelId,
                                    'wip_code' => (string) ($latestWipLabel->wip_code ?? ''),
                                    'server_time' => now()->toISOString(),
                                ]);
                                $emittedWipGeneratedEvent = true;
                            }

                        }
                    } else {
                        // [Kiran-Designx | 2026-07-20] Non-WIP print-action / checklist updates (e.g. LQC)
                        // only advanced stage_checks timestamps before — emit station_checks_updated so
                        // the operator UI refreshes without waiting on a generic `change` event.
                        if (array_key_exists('wip_label_stage_checks', $changed)) {
                            $touchedWip = $this->latestWipLabelTouchedViaStageChecks(
                                $production_planning_id,
                                $modelStageId
                            );
                            $this->emit('station_checks_updated', [
                                'production_planning_id' => $production_planning_id,
                                'model_stage_id' => $modelStageId,
                                'wip_label_id' => (int) ($touchedWip->id ?? 0),
                                'wip_code' => (string) ($touchedWip->wip_code ?? ''),
                                'server_time' => now()->toISOString(),
                            ]);
                            $emittedWipGeneratedEvent = true;
                        }

                        if (array_key_exists('wip_labels', $changed)) {
                            $latestWipLabel = $this->latestWipLabelSnapshot($production_planning_id, $modelStageId);
                            if (
                                $latestWipLabel !== null
                                && $this->isChecklistReadyForGeneratedLabel(
                                    $production_planning_id,
                                    $modelStageId,
                                    (int) ($latestWipLabel->id ?? 0)
                                )
                            ) {
                                $this->emit('wip_label_generated', [
                                    'production_planning_id' => $production_planning_id,
                                    'model_stage_id' => $modelStageId,
                                    'wip_label_id' => (int) ($latestWipLabel->id ?? 0),
                                    'wip_code' => (string) ($latestWipLabel->wip_code ?? ''),
                                    'server_time' => now()->toISOString(),
                                ]);
                                $emittedWipGeneratedEvent = true;
                            }
                        }
                    }

                    if ($emittedWipGeneratedEvent) {
                        unset($changed['wip_labels'], $changed['wip_label_stage_checks']);
                    }

                    if (!empty($changed)) {
                        $this->emit('change', [
                            'tables'                 => array_keys($changed),
                            'production_planning_id' => $production_planning_id,
                            'model_stage_id'         => $modelStageId,
                            'server_time'            => now()->toISOString(),
                        ]);
                    }
                } else {
                    // Heartbeat keeps the connection alive through proxies/load-balancers.
                    $this->emitComment('heartbeat');
                }

                // Flush output to the client.
                if (ob_get_level() > 0) {
                    ob_flush();
                }
                flush();
            }
        }, 200, [
            'Content-Type'      => 'text/event-stream',
            'Cache-Control'     => 'no-cache, no-store',
            'X-Accel-Buffering' => 'no',   // Disable Nginx buffering
            'Connection'        => 'keep-alive',
        ]);
    }

    // -------------------------------------------------------------------------
    // Private helpers
    // -------------------------------------------------------------------------

    /**
     * Fetch the latest created_at / updated_at across both monitored tables.
     *
     * @return array{wip_labels: string|null, wip_label_stage_checks: string|null, production_planning_stages: string|null}
     */
    private function latestTimestamps(int $planningId, ?int $modelStageId): array
    {
        // wip_labels — scoped to this planning
        $wipLabelsQuery = DB::table('wip_labels')
            ->where('production_planning_id', $planningId);

        if ($modelStageId) {
            $wipLabelsQuery->where('model_stage_id', $modelStageId);
        }

        $wipLabelsTs = $wipLabelsQuery
            ->selectRaw(
                "GREATEST(
                    COALESCE(MAX(updated_at), '1970-01-01 00:00:00'),
                    COALESCE(MAX(created_at), '1970-01-01 00:00:00'),
                    COALESCE(MAX(deleted_at), '1970-01-01 00:00:00')
                ) as ts"
            )
            ->value('ts');

        // wip_label_stage_checks — scoped to planning (and optionally stage)
        $checksQuery = DB::table('wip_label_stage_checks')
            ->where('production_planning_id', $planningId);

        if ($modelStageId) {
            $checksQuery->where('model_stage_id', $modelStageId);
        }

        $checksTs = $checksQuery
            ->selectRaw(
                "GREATEST(
                    COALESCE(MAX(updated_at), '1970-01-01 00:00:00'),
                    COALESCE(MAX(created_at), '1970-01-01 00:00:00'),
                    COALESCE(MAX(deleted_at), '1970-01-01 00:00:00')
                ) as ts"
            )
            ->value('ts');

        $stagesQuery = DB::table('production_planning_stages')
            ->where('production_planning_id', $planningId);
        if ($modelStageId) {
            $stagesQuery->where('model_stage_id', $modelStageId);
        }
        $stagesTs = $stagesQuery
            ->selectRaw(
                "GREATEST(
                    COALESCE(MAX(updated_at), '1970-01-01 00:00:00'),
                    COALESCE(MAX(created_at), '1970-01-01 00:00:00')
                ) as ts"
            )
            ->value('ts');

        return [
            'wip_labels'              => $wipLabelsTs,
            'wip_label_stage_checks'  => $checksTs,
            'production_planning_stages' => $stagesTs,
        ];
    }

    private function latestCompletedPlanningStageSnapshot(int $planningId, ?int $modelStageId): ?object
    {
        $query = DB::table('production_planning_stages')
            ->where('production_planning_id', $planningId)
            ->where('status', 2)
            ->select(['model_stage_id', 'updated_at', 'created_at'])
            ->orderByDesc('updated_at')
            ->orderByDesc('id');

        if ($modelStageId) {
            $query->where('model_stage_id', $modelStageId);
        }

        $stage = $query->first();
        if (! $stage) {
            return null;
        }

        $currentSequence = DB::table('production_planning_trace_maps')
            ->where('production_planning_id', $planningId)
            ->where('model_stage_id', (int) $stage->model_stage_id)
            ->min('stage_sequence');

        // [Kiran-Designx | 2026-07-20] Qualify columns — join makes production_planning_id / stage_sequence ambiguous
        $nextStage = DB::table('production_planning_trace_maps')
            ->join('production_planning_stages', function ($join) use ($planningId) {
                $join->on('production_planning_stages.model_stage_id', '=', 'production_planning_trace_maps.model_stage_id')
                    ->where('production_planning_stages.production_planning_id', '=', $planningId)
                    ->where('production_planning_stages.status', '=', 1);
            })
            ->where('production_planning_trace_maps.production_planning_id', $planningId)
            ->where('production_planning_trace_maps.stage_sequence', '>', (int) ($currentSequence ?? 0))
            ->orderBy('production_planning_trace_maps.stage_sequence')
            ->orderBy('production_planning_trace_maps.id')
            ->select(['production_planning_trace_maps.model_stage_id', 'production_planning_trace_maps.stage_name'])
            ->first();

        return (object) [
            'model_stage_id' => (int) $stage->model_stage_id,
            'next_model_stage_id' => $nextStage ? (int) $nextStage->model_stage_id : null,
            'next_stage_name' => $nextStage ? (string) ($nextStage->stage_name ?? '') : null,
        ];
    }

    private function latestWipLabelSnapshot(int $planningId, ?int $modelStageId): ?object
    {
        $query = DB::table('wip_labels')
            ->where('production_planning_id', $planningId)
            ->select(['id', 'wip_code', 'model_stage_id'])
            ->orderByDesc('id');

        if ($modelStageId) {
            $query->where('model_stage_id', $modelStageId);
        }

        return $query->first();
    }

    /**
     * WIP label most recently touched via stage checks on this planning/stage.
     * Used for non-WIP SSE payloads — wip_labels.model_stage_id is the WIP stage, not LQC/etc.
     */
    // [Kiran-Designx | 2026-07-20] Resolve WIP for non-WIP station_checks_updated SSE events
    private function latestWipLabelTouchedViaStageChecks(int $planningId, ?int $modelStageId): ?object
    {
        $query = DB::table('wip_label_stage_checks as c')
            ->join('wip_labels as w', 'w.id', '=', 'c.wip_label_id')
            ->where('c.production_planning_id', $planningId)
            ->select(['w.id', 'w.wip_code'])
            ->orderByDesc('c.updated_at')
            ->orderByDesc('c.id');

        if ($modelStageId) {
            $query->where('c.model_stage_id', $modelStageId);
        }

        return $query->first();
    }

    private function isWipStageContext(int $planningId, ?int $modelStageId): bool
    {
        if (!$modelStageId) {
            return false;
        }

        $isWip = DB::table('production_planning_trace_maps')
            ->where('production_planning_id', $planningId)
            ->where('model_stage_id', $modelStageId)
            ->value('is_wip_stage');

        return (int) ($isWip ?? 0) === 1;
    }

    /**
     * MQTT hardware WIP station uses SSE `wip_generate_completed` + frontend `mqtt-print` instead of broker publish on generate.
     */
    private function isMqttValidationWipStage(int $planningId, ?int $modelStageId): bool
    {
        if (!$modelStageId) {
            return false;
        }

        $type = DB::table('production_planning_trace_maps')
            ->where('production_planning_id', $planningId)
            ->where('model_stage_id', $modelStageId)
            ->value('stage_validation_type');

        return strtolower(trim((string) ($type ?? ''))) === 'mqtt';
    }

    private function hasFinalizedPrintStatusForLabel(int $planningId, ?int $modelStageId, int $wipLabelId): bool
    {
        if ($wipLabelId <= 0 || !$modelStageId) {
            return false;
        }

        $traceMaps = DB::table('production_planning_trace_maps')
            ->where('production_planning_id', $planningId)
            ->where('model_stage_id', $modelStageId)
            ->orderBy('id')
            ->get(['stage_label_option', 'model_stage_print_config_id', 'printing_master_id']);

        if ($traceMaps->isEmpty()) {
            return false;
        }

        $requiresPrinting = $traceMaps->contains(function ($traceMap) {
            return $this->isPrintingEnabled($traceMap->stage_label_option ?? null);
        });

        if (! $requiresPrinting) {
            return true;
        }

        $printKeys = WipPrintStageCheckKeys::expectedPrintReferenceKeys((int) $modelStageId, $traceMaps);

        foreach ($printKeys as $refKey) {
            $ok = DB::table('wip_label_stage_checks')
                ->where('production_planning_id', $planningId)
                ->where('model_stage_id', $modelStageId)
                ->where('wip_label_id', $wipLabelId)
                ->where('check_type', 'print')
                ->where('reference_key', $refKey)
                ->whereIn('status', [2, 3])
                ->exists();

            if (! $ok) {
                return false;
            }
        }

        return true;
    }

    private function isChecklistReadyForGeneratedLabel(int $planningId, ?int $modelStageId, int $wipLabelId): bool
    {
        if ($wipLabelId <= 0 || !$modelStageId) {
            return false;
        }

        $traceMaps = DB::table('production_planning_trace_maps')
            ->where('production_planning_id', $planningId)
            ->where('model_stage_id', $modelStageId)
            ->orderBy('id')
            ->get([
                'id',
                'model_stage_part_id',
                'part_id',
                'check_type',
                'stage_validation_type',
                'stage_label_option',
                'rules_json',
                'model_stage_print_config_id',
                'printing_master_id',
            ]);

        if ($traceMaps->isEmpty()) {
            return false;
        }

        $expectedKeys = [];
        $wipCheckType = $this->wipLabelStageCheckTypeResolver->resolveForModelStageId((int) $modelStageId);
        if ($wipCheckType) {
            $expectedKeys[] = $wipCheckType . ':' . (int) $modelStageId;
        }

        foreach ($traceMaps as $traceMap) {
            if ((string) ($traceMap->check_type ?? '') === 'part') {
                $partId = (int) ($traceMap->part_id ?? 0);
                if ($partId > 0) {
                    $expectedKeys[] = 'part:' . $partId;
                }
            }
        }

        foreach ($traceMaps as $traceMap) {
            if (strtolower((string) ($traceMap->stage_validation_type ?? '')) !== 'mqtt') {
                continue;
            }
            if (!in_array((string) ($traceMap->check_type ?? ''), ['mqtt', 'rule'], true)) {
                continue;
            }
            $decoded = $traceMap->rules_json;
            if (is_string($decoded) && trim($decoded) !== '') {
                $decoded = json_decode($decoded, true);
            }
            $rules = is_array($decoded) ? ($decoded['rules'] ?? []) : [];
            foreach ($rules as $rule) {
                $ruleId = (int) ($rule['id'] ?? 0);
                $expectedKeys[] = 'mqtt:' . ($ruleId > 0 ? $ruleId : (int) $traceMap->id);
            }
        }

        $requiresPrinting = $traceMaps->contains(function ($traceMap) {
            return $this->isPrintingEnabled($traceMap->stage_label_option ?? null);
        });
        if ($requiresPrinting) {
            foreach (WipPrintStageCheckKeys::expectedPrintReferenceKeys((int) $modelStageId, $traceMaps) as $pk) {
                $expectedKeys[] = $pk;
            }
        }

        $expectedKeys = array_values(array_unique(array_filter(array_map(
            static fn ($v) => is_string($v) && trim($v) !== '' ? trim($v) : null,
            $expectedKeys
        ))));
        if ($expectedKeys === []) {
            return true;
        }

        $actualKeys = DB::table('wip_label_stage_checks')
            ->where('production_planning_id', $planningId)
            ->where('model_stage_id', $modelStageId)
            ->where('wip_label_id', $wipLabelId)
            ->get(['check_type', 'reference_key', 'part_id'])
            ->map(function ($row) {
                if ((string) ($row->check_type ?? '') === 'part') {
                    return 'part:' . (int) ($row->part_id ?? 0);
                }

                return (string) ($row->reference_key ?? ($row->check_type . ':'));
            })
            ->filter(fn ($v) => trim((string) $v) !== '')
            ->unique()
            ->values()
            ->all();

        $actualLookup = array_fill_keys($actualKeys, true);
        foreach ($expectedKeys as $key) {
            if (!isset($actualLookup[$key])) {
                return false;
            }
        }

        return true;
    }

    private function isPrintingEnabled(?string $labelOption): bool
    {
        $value = strtolower(trim((string) $labelOption));
        if ($value === '') {
            return false;
        }

        return !in_array($value, ['na', 'none', 'no', 'no_print', 'without_printing'], true);
    }

    /**
     * Return only the tables whose latest timestamp advanced.
     *
     * @param  array<string, string|null>  $before
     * @param  array<string, string|null>  $after
     * @return array<string, true>
     */
    private function detectChanges(array $before, array $after): array
    {
        $changed = [];
        foreach ($after as $table => $ts) {
            if ($ts !== null && $ts !== ($before[$table] ?? null) && $ts > ($before[$table] ?? '')) {
                $changed[$table] = true;
            }
        }
        return $changed;
    }

    /**
     * Emit an SSE event with a JSON data payload.
     *
     * @param  array<string, mixed>  $data
     */
    private function emit(string $event, array $data): void
    {
        echo "event: {$event}\n";
        echo 'data: ' . json_encode($data) . "\n\n";

        if (ob_get_level() > 0) {
            ob_flush();
        }
        flush();
    }

    /**
     * Emit an SSE comment line (ignored by client, keeps connection alive).
     */
    private function emitComment(string $text): void
    {
        echo ": {$text}\n\n";

        if (ob_get_level() > 0) {
            ob_flush();
        }
        flush();
    }
}
