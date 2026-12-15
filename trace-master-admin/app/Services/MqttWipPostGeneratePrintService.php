<?php

namespace App\Services;

use App\Models\ProductionPlanningTraceMap;
use App\Models\WipLabel;
use App\Models\WipLabelStageCheck;
use App\Models\WipLabelStageCheckAttempt;
use App\Support\WipPrintStageCheckKeys;
use Illuminate\Support\Collection;

/**
 * Publishes MQTT print job(s) immediately after MQTT hardware WIP generation (post-transaction),
 * aligned with {@see \App\Http\Controllers\Api\StationValidationController::mqttPrint} for WIP stages.
 */
class MqttWipPostGeneratePrintService
{
    public function __construct(
        protected MqttStageChecksService $mqttStageChecksService,
        protected WipLabelStageCheckAttemptService $stageCheckAttemptService,
        protected MqttPrintNomenclatureService $mqttPrintNomenclatureService
    ) {}

    /**
     * @return array{
     *     attempted: bool,
     *     skipped_reason: ?string,
     *     fallback_without_station_row?: bool,
     *     fallback_published?: bool,
     *     stations: list<array<string, mixed>>
     * }
     */
    public function dispatchForMqttWipLabel(WipLabel $wipLabel, ?Collection $preloadedStageTraceRows = null): array
    {
        $productionPlanningId = (int) $wipLabel->production_planning_id;
        $modelStageId = (int) $wipLabel->model_stage_id;

        $traceMaps = $preloadedStageTraceRows !== null && $preloadedStageTraceRows->isNotEmpty()
            ? $preloadedStageTraceRows
                ->sortBy(fn ($row) => [(int) ($row->stage_sequence ?? 0), (int) ($row->id ?? 0)])
                ->values()
            : ProductionPlanningTraceMap::query()
                ->where('production_planning_id', $productionPlanningId)
                ->where('model_stage_id', $modelStageId)
                ->orderBy('stage_sequence')
                ->orderBy('id')
                ->get();

        if ($traceMaps->isEmpty()) {
            return [
                'attempted' => false,
                'skipped_reason' => 'no_trace_maps',
                'stations' => [],
            ];
        }

        $requiresPrinting = $traceMaps->contains(function ($traceMap) {
            return $this->isPrintingEnabled($traceMap->stage_label_option ?? null);
        });

        if (! $requiresPrinting) {
            return [
                'attempted' => false,
                'skipped_reason' => 'printing_not_required',
                'stations' => [],
            ];
        }

        $firstMap = $traceMaps->first();
        $lineCode = trim((string) ($firstMap->line_code ?? ''));
        $stageCode = trim((string) ($firstMap->stage_code ?? ''));
        if ($lineCode === '' || $stageCode === '') {
            return [
                'attempted' => false,
                'skipped_reason' => 'missing_line_or_stage_code',
                'stations' => [],
            ];
        }

        if (! (bool) ($firstMap->is_wip_stage ?? false)) {
            return [
                'attempted' => false,
                'skipped_reason' => 'not_wip_stage',
                'stations' => [],
            ];
        }

        $wipLabelId = (int) $wipLabel->id;
        $cssNo = (string) $wipLabel->wip_code;
        $productionModelData = $this->buildProductionModelDataForPayload($firstMap);

        $printStations = WipPrintStageCheckKeys::expectedPrintStations($modelStageId, $traceMaps);
        $stationsOut = [];
        $anyPublished = false;

        foreach ($printStations as $station) {
            $ref = (string) ($station['reference_key'] ?? '');
            if ($ref === '') {
                continue;
            }

            $printStationCheck = WipLabelStageCheck::query()
                ->where('wip_label_id', $wipLabelId)
                ->where('production_planning_id', $productionPlanningId)
                ->where('model_stage_id', $modelStageId)
                ->where('check_type', 'print')
                ->where('reference_key', $ref)
                ->orderBy('id')
                ->first();

            if (! $printStationCheck instanceof WipLabelStageCheck) {
                $stationsOut[] = [
                    'reference_key' => $ref,
                    'skipped' => true,
                    'skip_reason' => 'print_station_check_not_found',
                ];

                continue;
            }

            if ((bool) ($printStationCheck->mqtt_print_sent ?? false)) {
                $stationsOut[] = [
                    'reference_key' => $ref,
                    'station_id' => (int) $printStationCheck->id,
                    'skipped' => true,
                    'skip_reason' => 'mqtt_print_already_sent',
                ];

                continue;
            }

            $cssnoNomenclatureData = $this->mqttPrintNomenclatureService->buildCssnoNomenclatureDataForMqttPayload(
                $wipLabel,
                $traceMaps,
                $printStationCheck,
                true,
                $cssNo
            );

            $mqttResult = $this->mqttStageChecksService->publishWipLabelPrintJob([
                'wip_label_id' => $wipLabelId,
                'model_stage_id' => $modelStageId,
                'wip_code' => (string) $wipLabel->wip_code,
                'CSSNO' => $cssNo,
                'cssno_nomenclature_data' => $cssnoNomenclatureData,
                'production_planning_id' => $productionPlanningId,
                'line_code' => $lineCode,
                'stage_code' => $stageCode,
                'station_id' => (string) (int) $printStationCheck->id,
                'production_model_data' => $productionModelData,
            ]);

            $isPublishSkipped = (bool) ($mqttResult['skipped'] ?? false);
            $isPublishConnected = (bool) ($mqttResult['connected'] ?? false);
            $publishOk = ! $isPublishSkipped && $isPublishConnected;

            if ($publishOk) {
                $printStationCheck->forceFill([
                    'mqtt_print_sent' => true,
                    'mqtt_print_sent_at' => now(),
                ])->save();
                $anyPublished = true;
            }

            $this->stageCheckAttemptService->recordAttempt(
                $printStationCheck->fresh(),
                $publishOk
                    ? WipLabelStageCheckAttempt::RESULT_PASSED
                    : WipLabelStageCheckAttempt::RESULT_FAILED,
                [
                    'actual_value' => $cssNo,
                    'failure_reason' => $publishOk
                        ? null
                        : ($isPublishSkipped
                            ? (string) ($mqttResult['skip_reason'] ?? 'MQTT print skipped')
                            : (string) ($mqttResult['error'] ?? 'Could not publish MQTT print request')),
                    'payload_json' => [
                        'phase' => 'mqtt_publish_post_wip_generate',
                        'topic' => $mqttResult['publish']['topic'] ?? null,
                        'connected' => $isPublishConnected,
                        'skipped' => $isPublishSkipped,
                    ],
                    'station_identifier' => $lineCode.'/'.$stageCode,
                ]
            );

            $stationsOut[] = [
                'reference_key' => $ref,
                'station_id' => (int) $printStationCheck->id,
                'published' => $publishOk,
                'skipped' => ! $publishOk && $isPublishSkipped,
                'error' => $publishOk
                    ? null
                    : ($isPublishSkipped
                        ? (string) ($mqttResult['skip_reason'] ?? 'MQTT print skipped')
                        : (string) ($mqttResult['error'] ?? 'Could not publish MQTT print request')),
            ];
        }

        $allNotFound = $stationsOut !== []
            && collect($stationsOut)->every(static fn (array $s) => ($s['skip_reason'] ?? '') === 'print_station_check_not_found');

        if (! $anyPublished && ($stationsOut === [] || $allNotFound)) {
            $fallbackNomenclature = $this->mqttPrintNomenclatureService->buildCssnoNomenclatureDataForMqttPayload(
                $wipLabel,
                $traceMaps,
                null,
                true,
                $cssNo
            );
            $mqttResult = $this->mqttStageChecksService->publishWipLabelPrintJob([
                'wip_label_id' => $wipLabelId,
                'model_stage_id' => $modelStageId,
                'wip_code' => (string) $wipLabel->wip_code,
                'CSSNO' => $cssNo,
                'cssno_nomenclature_data' => $fallbackNomenclature,
                'production_planning_id' => $productionPlanningId,
                'line_code' => $lineCode,
                'stage_code' => $stageCode,
                'station_id' => '',
                'production_model_data' => $productionModelData,
            ]);

            $isPublishSkipped = (bool) ($mqttResult['skipped'] ?? false);
            $isPublishConnected = (bool) ($mqttResult['connected'] ?? false);
            $fallbackOk = ! $isPublishSkipped && $isPublishConnected;

            return [
                'attempted' => true,
                'skipped_reason' => null,
                'fallback_without_station_row' => true,
                'fallback_published' => $fallbackOk,
                'fallback_error' => $fallbackOk
                    ? null
                    : ($isPublishSkipped
                        ? (string) ($mqttResult['skip_reason'] ?? 'MQTT print skipped')
                        : (string) ($mqttResult['error'] ?? 'Could not publish MQTT print request')),
                'stations' => $stationsOut,
            ];
        }

        return [
            'attempted' => true,
            'skipped_reason' => null,
            'stations' => $stationsOut,
        ];
    }

    private function isPrintingEnabled(?string $labelOption): bool
    {
        $value = strtolower(trim((string) $labelOption));

        if ($value === '') {
            return false;
        }

        return ! in_array($value, ['na', 'none', 'no', 'no_print', 'without_printing'], true);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function buildProductionModelDataForPayload(ProductionPlanningTraceMap $firstMap): ?array
    {
        if ((int) ($firstMap->production_model_id ?? 0) <= 0) {
            return null;
        }

        return [
            'id' => (int) $firstMap->production_model_id,
            'material_type' => $firstMap->model_material_type,
            'base_code' => $firstMap->model_base_code,
            'erp_code' => $firstMap->model_erp_code,
            'kit_number' => $firstMap->model_kit_number,
            'inverter_code' => $firstMap->model_inverter_code,
            'ac_type_code' => $firstMap->model_ac_type_code,
            'model_code_rating' => $firstMap->model_code_rating,
            'item_no' => $firstMap->model_item_no,
            'model_code' => $firstMap->model_code,
            'wip_prefix' => $firstMap->wip_prefix,
            'brand_id' => $firstMap->model_brand_id !== null ? (int) $firstMap->model_brand_id : null,
            'brand_name' => null,
        ];
    }
}
