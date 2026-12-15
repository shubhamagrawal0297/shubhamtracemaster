<?php

// ============================================================
// Author : Kiran-Designx
// Date : 2026-07-17
// Description : Auto-publish MQTT print when the next pending
// wip_label_stage_checks row is type `print` (one at a time).
// ============================================================

namespace App\Services;

use App\Models\ProductionPlanningTraceMap;
use App\Models\WipLabel;
use App\Models\WipLabelStageCheck;
use App\Models\WipLabelStageCheckAttempt;
use App\Support\PrintStageReuseSupport;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class MqttPendingPrintDispatchService
{
    public function __construct(
        protected MqttStageChecksService $mqttStageChecksService,
        protected MqttPrintNomenclatureService $mqttPrintNomenclatureService,
        protected WipLabelStageCheckAttemptService $stageCheckAttemptService
    ) {
    }

    /**
     * After scan / MQTT / print-action: if next pending station is print, publish it.
     * Never throws. Callers ignore the return value.
     *
     * @return array{attempted: bool, skipped_reason: ?string}
     */
    public function dispatchIfPrintIsNext(WipLabel $wipLabel, int $modelStageId): array
    {
        $next = null;

        try {
            Log::info('Dispatching MQTT print for wip label', [
                'wip_label_id' => (int) $wipLabel->id,
                'model_stage_id' => $modelStageId,
                'production_planning_id' => (int) $wipLabel->production_planning_id,
            ]);

            $planningId = (int) $wipLabel->production_planning_id;

            // [Kiran-Designx | 2026-07-18] Use checklist step order (not DB id) — print rows can have
            // lower ids than parts, which incorrectly auto-printed before Speaker/part scan.
            $checks = WipLabelStageCheck::query()
                ->where('wip_label_id', (int) $wipLabel->id)
                ->where('production_planning_id', $planningId)
                ->where('model_stage_id', $modelStageId)
                ->orderBy('id')
                ->get();

            $next = $this->findNextPendingStation($checks);

            if ($next === null) {
                return $this->skip('no_pending_station');
            }
            if ((string) $next->check_type !== 'print') {
                return $this->skip('next_station_not_print');
            }
            if ((bool) ($next->mqtt_print_sent ?? false)) {
                return $this->skip('waiting_print_action_ack');
            }
            // [Kiran-Designx | 2026-07-23] Failed print is retried only via checklist Print — do not re-run on wip/part/mqtt
            if ((int) $next->status === WipLabelStageCheck::STATUS_FAILED) {
                return $this->skip('print_already_failed');
            }

            $traceMaps = ProductionPlanningTraceMap::query()
                ->where('production_planning_id', $planningId)
                ->where('model_stage_id', $modelStageId)
                ->orderBy('stage_sequence')
                ->orderBy('id')
                ->get();

            $firstMap = $traceMaps->first();
            if ($firstMap === null) {
                return $this->skip('no_trace_maps');
            }

            $lineCode = trim((string) ($firstMap->line_code ?? ''));
            $stageCode = trim((string) ($firstMap->stage_code ?? ''));
            if ($lineCode === '' || $stageCode === '') {
                return $this->skip('missing_line_or_stage_code');
            }

            $ok = $this->publishPrint(
                $wipLabel,
                $traceMaps,
                $next,
                (bool) ($firstMap->is_wip_stage ?? false),
                $lineCode,
                $stageCode
            );

            return ['attempted' => true, 'skipped_reason' => $ok ? null : 'publish_failed'];
        } catch (Throwable $e) {
            Log::warning('Backend auto-print dispatch failed', [
                'wip_label_id' => (int) $wipLabel->id,
                'model_stage_id' => $modelStageId,
                'error' => $e->getMessage(),
            ]);

            // [Kiran-Designx | 2026-07-23] Persist print failure on the stage check row
            if ($next !== null && (string) $next->check_type === 'print') {
                $this->markPrintCheckFailed($next, $e->getMessage());
            }

            return $this->skip('exception: '.$e->getMessage());
        }
    }

    /**
     * Same order as station-checks UI / buildProcessList:
     * wip → previous_label_scan → part → mqtt → print (then id within type).
     *
     * @param  Collection<int, WipLabelStageCheck>  $checks
     */
    private function findNextPendingStation(Collection $checks): ?WipLabelStageCheck
    {
        $typeOrder = [
            'wip_generate' => 10,
            'wip_scan' => 10,
            WipLabelStageCheck::CHECK_TYPE_PREVIOUS_LABEL_SCAN => 20,
            'part' => 30,
            'mqtt' => 40,
            'print' => 50,
        ];

        return $checks
            ->sortBy(static function (WipLabelStageCheck $check) use ($typeOrder) {
                $type = (string) $check->check_type;
                $rank = $typeOrder[$type] ?? 90;

                return sprintf('%03d-%010d', $rank, (int) $check->id);
            })
            ->values()
            ->first(static fn (WipLabelStageCheck $c) => ! WipLabelStageCheck::isPassEquivalent((int) $c->status));
    }

    /**
     * @param  Collection<int, ProductionPlanningTraceMap>  $traceMaps
     */
    private function publishPrint(
        WipLabel $wipLabel,
        Collection $traceMaps,
        WipLabelStageCheck $printCheck,
        bool $isWipStage,
        string $lineCode,
        string $stageCode
    ): bool {
        $planningId = (int) $wipLabel->production_planning_id;
        $stationId = (int) $printCheck->id;

        // [Kiran-Designx | 2026-07-23] On CSSNO/Excel error: status=3 + reason on wip_label_stage_checks
        try {
            $cssNo = $isWipStage
                ? (string) $wipLabel->wip_code
                : $this->resolveCssNo($wipLabel, $traceMaps, $printCheck, $planningId);
        } catch (Throwable $e) {
            $this->markPrintCheckFailed($printCheck, $e->getMessage());
            $this->stageCheckAttemptService->recordAttempt(
                $printCheck->fresh(),
                WipLabelStageCheckAttempt::RESULT_FAILED,
                [
                    'failure_reason' => $e->getMessage(),
                    'payload_json' => ['phase' => 'cssno_generate_backend_auto'],
                ]
            );

            return false;
        }

        // [Kiran-Designx | 2026-07-27] Bump updated_at so SSE detects mqtt_print_sent and refreshes operator UI
        $claimed = DB::table('wip_label_stage_checks')
            ->where('id', $stationId)
            ->where('mqtt_print_sent', false)
            ->update([
                'mqtt_print_sent' => true,
                'mqtt_print_sent_at' => now(),
                'updated_at' => now(),
            ]);

        if ($claimed === 0) {
            return false;
        }

        $firstMap = $traceMaps->first();
        $mqttResult = $this->mqttStageChecksService->publishWipLabelPrintJob([
            'wip_label_id' => (int) $wipLabel->id,
            'model_stage_id' => (int) $printCheck->model_stage_id,
            'wip_code' => (string) $wipLabel->wip_code,
            'CSSNO' => $cssNo,
            'cssno_nomenclature_data' => $this->mqttPrintNomenclatureService->buildCssnoNomenclatureDataForMqttPayload(
                $wipLabel,
                $traceMaps,
                $printCheck->fresh(),
                $isWipStage,
                $cssNo
            ),
            'production_planning_id' => $planningId,
            'line_code' => $lineCode,
            'stage_code' => $stageCode,
            'station_id' => (string) $stationId,
            'production_model_data' => $this->productionModelPayload($firstMap),
        ]);

        $ok = ! (bool) ($mqttResult['skipped'] ?? false) && (bool) ($mqttResult['connected'] ?? false);

        if (! $ok) {
            // [Kiran-Designx | 2026-07-27] Bump updated_at so SSE detects print claim rollback
            DB::table('wip_label_stage_checks')->where('id', $stationId)->update([
                'mqtt_print_sent' => false,
                'mqtt_print_sent_at' => null,
                'updated_at' => now(),
            ]);
        }

        $failReason = $ok
            ? null
            : (string) (($mqttResult['skipped'] ?? false)
                ? ($mqttResult['skip_reason'] ?? 'MQTT print skipped')
                : ($mqttResult['error'] ?? 'Could not publish MQTT print request'));

        // [Kiran-Designx | 2026-07-23] On MQTT publish error: status=3 + reason on wip_label_stage_checks
        if (! $ok && $failReason !== null && $failReason !== '') {
            $this->markPrintCheckFailed($printCheck, $failReason);
        }

        $this->stageCheckAttemptService->recordAttempt(
            $printCheck->fresh(),
            $ok ? WipLabelStageCheckAttempt::RESULT_PASSED : WipLabelStageCheckAttempt::RESULT_FAILED,
            [
                'actual_value' => $cssNo,
                'failure_reason' => $failReason,
                'payload_json' => [
                    'phase' => 'mqtt_publish_backend_auto',
                    'topic' => $mqttResult['publish']['topic'] ?? null,
                    'connected' => (bool) ($mqttResult['connected'] ?? false),
                    'skipped' => (bool) ($mqttResult['skipped'] ?? false),
                ],
                'station_identifier' => $lineCode.'/'.$stageCode,
            ]
        );

        return $ok;
    }

    // [Kiran-Designx | 2026-07-23] Store failure reason and mark print check status = 3 (FAILED) — print rows only
    private function markPrintCheckFailed(WipLabelStageCheck $printCheck, string $reason): void
    {
        if ((string) $printCheck->check_type !== 'print') {
            return;
        }

        $message = trim($reason) !== '' ? $reason : 'Print request failed';

        $printCheck->forceFill([
            'status' => WipLabelStageCheck::STATUS_FAILED,
            'reason' => $message,
            'validated_at' => now(),
            'validated_by' => auth()->id(),
        ])->save();
    }

    /**
     * @param  Collection<int, ProductionPlanningTraceMap>  $traceMaps
     */
    private function resolveCssNo(
        WipLabel $wipLabel,
        Collection $traceMaps,
        WipLabelStageCheck $printCheck,
        int $planningId
    ): string {
        $reuse = PrintStageReuseSupport::reuseTargetsForPrintStation($printCheck, $traceMaps);
        if ($reuse !== null) {
            return $this->mqttPrintNomenclatureService->persistReusedCssNoForMqttPrint(
                $wipLabel,
                $printCheck,
                $planningId,
                (int) $reuse['source_model_stage_id'],
                (int) $reuse['source_printing_master_id']
            );
        }

        return $this->mqttPrintNomenclatureService->generateAndPersistCssNoForMqttPrint(
            $wipLabel,
            $traceMaps,
            $printCheck
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    private function productionModelPayload(?ProductionPlanningTraceMap $map): ?array
    {
        if ($map === null || (int) ($map->production_model_id ?? 0) <= 0) {
            return null;
        }

        return [
            'id' => (int) $map->production_model_id,
            'material_type' => $map->model_material_type,
            'base_code' => $map->model_base_code,
            'erp_code' => $map->model_erp_code,
            'kit_number' => $map->model_kit_number,
            'inverter_code' => $map->model_inverter_code,
            'ac_type_code' => $map->model_ac_type_code,
            'model_code_rating' => $map->model_code_rating,
            'item_no' => $map->model_item_no,
            'model_code' => $map->model_code,
            'wip_prefix' => $map->wip_prefix,
            'brand_id' => $map->model_brand_id !== null ? (int) $map->model_brand_id : null,
            'brand_name' => null,
        ];
    }

    /**
     * @return array{attempted: bool, skipped_reason: ?string}
     */
    private function skip(string $reason): array
    {
        return ['attempted' => false, 'skipped_reason' => $reason];
    }
}
