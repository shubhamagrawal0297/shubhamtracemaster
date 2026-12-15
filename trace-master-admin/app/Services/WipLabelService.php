<?php

namespace App\Services;

use App\Models\CustomerLabel;
use App\Models\NomenclatureField;
use App\Models\PrintingMaster;
use App\Models\ProductionModel;
use App\Support\LabelCodeAvailability;
use App\Support\MaxSequenceSerialForModelAndPrinter;
use App\Support\WipPrintStageCheckKeys;
use App\Models\ProductionPlanning;
use App\Models\ProductionPlanningTraceMap;
use App\Models\WipLabel;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class WipLabelService
{
    /** @var array<int, string> */
    private const DISABLED_CODES = ['YA', 'MALPH', 'WA', 'SRL', 'RS', 'ST', 'INT', 'DT'];

    /** @var array<int, string> */
    private const DISABLED_COLUMN_KEYS = [
        'year_alphabet',
        'month_alphabet',
        'week_alphabet',
        'serial_limit',
        'reset_serial',
        'status',
        'inverter_type',
        'ac_type',
    ];

    protected WipLabelJourneyService $journeyService;
    protected PlanningStageCompletionService $planningStageCompletionService;

    public function __construct(
        WipLabelJourneyService $journeyService,
        PlanningStageCompletionService $planningStageCompletionService
    ) {
        $this->journeyService = $journeyService;
        $this->planningStageCompletionService = $planningStageCompletionService;
    }

    public function generateAndCompleteStage(
        int $productionPlanningId,
        int $modelStageId,
        int $stageId,
        int $targetQuantity
    ): array {
        $planning = ProductionPlanning::with(['production_model.brand', 'line'])->find($productionPlanningId);
        if (!$planning) {
            throw new \Exception("Production planning not found", 404);
        }

        $traceMap = ProductionPlanningTraceMap::query()
            ->where('production_planning_id', $productionPlanningId)
            ->where('model_stage_id', $modelStageId)
            ->where('stage_id', $stageId)
            ->orderBy('id')
            ->first();

        $printingMaster = null;
        if (!empty($traceMap?->printing_master_id)) {
            $printingMaster = PrintingMaster::with(['printingCategory', 'brand'])->find($traceMap->printing_master_id);
        }

        // Always prefer latest nomenclature from printing_masters table for MQTT station flow.
        $nomenclature = (string) ($printingMaster?->nomenclature ?? $traceMap?->printing_master_nomenclature ?? '');
        $nomenclatureFieldsByCode = $this->resolveNomenclatureFieldsByCode($nomenclature);
        $terminalSerialConfig = $traceMap
            ? $this->resolveTerminalSerialConfig(
                $traceMap,
                $nomenclature,
                $nomenclatureFieldsByCode,
                (int) ($traceMap->production_model_id ?? $planning->production_model_id ?? 0),
                (int) ($traceMap->printing_master_id ?? 0)
            )
            : ['enabled' => false, 'column_key' => null, 'base_numeric' => 0, 'padding_width' => 0];

        return DB::transaction(function () use (
            $planning,
            $modelStageId,
            $stageId,
            $targetQuantity,
            $traceMap,
            $printingMaster,
            $nomenclature,
            $nomenclatureFieldsByCode,
            $terminalSerialConfig
        ) {
            $planningGeneratedCount = (int) WipLabel::query()
                ->where('production_planning_id', $planning->id)
                ->lockForUpdate()
                ->count();
            $remaining = (int) $planning->quantity - $planningGeneratedCount;

            if ($targetQuantity > $remaining) {
                throw new \Exception(
                    "Target quantity exceeds remaining limit. Remaining allowed: {$remaining}",
                    422
                );
            }

            $modelLabelsBaseQuery = WipLabel::query()
                ->forProductionModel((int) $planning->production_model_id);

            $modelGeneratedCount = (clone $modelLabelsBaseQuery)->count();

            $lastSequence = (clone $modelLabelsBaseQuery)
                ->lockForUpdate()
                ->max('sequence_no');

            $nextSequence = $lastSequence
                ? ((int) $lastSequence + 1)
                : ((int) ($planning->starting_sequence ?? 0) + 1);

            $existingCodes = WipLabel::query()
                ->where('production_planning_id', (int) $planning->id)
                ->pluck('wip_code')
                ->filter()
                ->all();
            $existingCodeLookup = array_fill_keys($existingCodes, true);

            $labels = [];
            $newCodeLookup = [];
            for ($i = 0; $i < $targetQuantity; $i++) {
                $sequence = $nextSequence + $i;
                $attempt = 0;
                $maxAttempts = 200;
                $wipCode = null;

                while ($attempt < $maxAttempts) {
                    $terminalSerialSegment = null;
                    if (($terminalSerialConfig['enabled'] ?? false) === true) {
                        $terminalSerialSegment = WipPrintStageCheckKeys::formatSerialWithPadding(
                            (int) ($terminalSerialConfig['base_numeric'] ?? 0),
                            (int) ($terminalSerialConfig['padding_width'] ?? 0),
                            $planningGeneratedCount + $i + $attempt
                        );
                    }

                    if ($traceMap) {
                        $wipCode = $this->generateWipCodeFromTraceMap(
                            $traceMap,
                            $nomenclature,
                            $sequence,
                            $terminalSerialConfig['column_key'] ?? null,
                            $terminalSerialSegment,
                            $nomenclatureFieldsByCode,
                            false,
                            $printingMaster,
                            $planning->production_model
                        );
                    } else {
                        $wipCode = $this->generateFallbackWipCode($planning, $sequence);
                    }

                    if (!isset($existingCodeLookup[$wipCode]) && !isset($newCodeLookup[$wipCode])) {
                        break;
                    }

                    $attempt++;
                }

                if ($wipCode === null || isset($existingCodeLookup[$wipCode]) || isset($newCodeLookup[$wipCode])) {
                    throw new \Exception('Failed to generate a unique WIP code after multiple retries.', 422);
                }

                if (isset($existingCodeLookup[$wipCode]) || isset($newCodeLookup[$wipCode])) {
                    throw LabelCodeAvailability::duplicateException();
                }

                LabelCodeAvailability::assertAvailable($wipCode);
                $newCodeLookup[$wipCode] = true;

                try {
                    $labels[] = WipLabel::create([
                        'company_id' => $planning->company_id,
                        'production_planning_id' => $planning->id,
                        'production_model_id' => (int) $planning->production_model_id,
                        'printing_master_id' => ! empty($traceMap?->printing_master_id)
                            ? (int) $traceMap->printing_master_id
                            : null,
                        'wip_code' => $wipCode,
                        'sequence_no' => $sequence,
                        'model_stage_id' => $modelStageId,
                        'stage_id' => $stageId,
                        'status' => 1,
                    ]);
                } catch (QueryException $e) {
                    if ($this->isDuplicateWipCodeException($e)) {
                        throw LabelCodeAvailability::duplicateException($e);
                    }

                    throw $e;
                }
            }

            $newTotal = $planningGeneratedCount + count($labels);

            $updatedAt = $labels ? collect($labels)->max('created_at') : now();

            $this->journeyService->initializeHistoriesForLabels(
                (int) $planning->id,
                collect($labels),
                $modelStageId
            );
            $isStageCompleted = $this->planningStageCompletionService->syncStageCompletionStatus(
                (int) $planning->id,
                $modelStageId,
                $labels !== [] ? (int) $labels[0]->id : null
            );

            return [
                'generated_count' => count($labels),
                'labels' => $labels,
                'generated_records' => $labels,
                'is_stage_completed' => $isStageCompleted,
                'wip_label_data' => [
                    'planned_quantity' => (int) $planning->quantity,
                    'total_generated_wip' => (int) $newTotal,
                    'remaining_quantity' => max((int) $planning->quantity - (int) $newTotal, 0),
                ],
                'updated_at' => optional($updatedAt)->toISOString(),
            ];
        });
    }

    /**
     * Fast-path generation for MQTT station endpoint (one label per request).
     *
     * Uses preloaded current-stage trace-map rows from the controller (single trace-map query).
     * Inserts only current-stage histories + station checks (one bulk INSERT for checks).
     * MQTT print and generation attempt logs run after the HTTP response via {@see dispatchMqttPostGenerateWork}.
     */
    public function generateSingleLabelForMqttStation(
        ProductionPlanningTraceMap $traceMap,
        Collection $stageTraceRows
    ): array {
        if ($stageTraceRows->isEmpty()) {
            throw new \Exception('Trace map not found for MQTT station generation', 404);
        }

        $nomenclature = (string) ($traceMap->printing_master_nomenclature ?? '');
        $nomenclatureFieldsByCode = $this->resolveNomenclatureFieldsByCode($nomenclature);
        $stageIsActive = $this->isMqttTraceMapStageActive($traceMap);

        return DB::transaction(function () use (
            $traceMap,
            $stageTraceRows,
            $nomenclature,
            $nomenclatureFieldsByCode,
            $stageIsActive
        ) {
            $productionPlanningId = (int) $traceMap->production_planning_id;
            $resolvedModelStageId = (int) $traceMap->model_stage_id;
            $resolvedStageId = (int) $traceMap->stage_id;
            $printingMasterId = (int) ($traceMap->printing_master_id ?? 0);
            $productionModelId = (int) ($traceMap->production_model_id ?? 0);
            if ($productionModelId <= 0) {
                $productionModelId = (int) ProductionPlanning::query()
                    ->where('id', $productionPlanningId)
                    ->value('production_model_id');
            }

            $stageStats = WipLabel::query()
                ->withTrashed()
                ->where('production_planning_id', $productionPlanningId)
                ->where('model_stage_id', $resolvedModelStageId)
                ->selectRaw('COUNT(wip_labels.id) as generated_count, MAX(CAST(wip_labels.sequence_no AS UNSIGNED)) as last_sequence')
                ->lockForUpdate()
                ->first();
            $stageGeneratedCount = (int) ($stageStats->generated_count ?? 0);
            $plannedQuantity = (int) ($traceMap->planning_quantity ?? 0);
            $remaining = $plannedQuantity - $stageGeneratedCount;

            if ($remaining < 1) {
                throw new \Exception("Target quantity exceeds remaining limit. Remaining allowed: {$remaining}", 422);
            }

            $lastSequence = $stageStats && $stageStats->last_sequence !== null
                ? (int) $stageStats->last_sequence
                : null;
            $nextSequence = $lastSequence
                ? ((int) $lastSequence + 1)
                : ((int) ($traceMap->planning_starting_sequence ?? 0) + 1);

            $terminalSerialConfig = $this->resolveTerminalSerialConfig(
                $traceMap,
                $nomenclature,
                $nomenclatureFieldsByCode,
                $productionModelId,
                $printingMasterId
            );
            $baseSerialStart = (int) ($terminalSerialConfig['base_numeric'] ?? 0);
            $nextSequenceSerial = 1;
            if (($terminalSerialConfig['enabled'] ?? false) === true && $productionModelId > 0 && $printingMasterId > 0) {
                $lastKnownSequenceSerial = $this->resolveMaxSequenceSerialForModelAndPrintingMaster(
                    $productionModelId,
                    $printingMasterId,
                    (string) ($traceMap->reset_serial ?? '')
                );
                $nextSequenceSerial = max($lastKnownSequenceSerial + 1, $baseSerialStart > 0 ? $baseSerialStart : 1);
            }

            $sequence = (int) $nextSequence;
            $sequenceSerialNumeric = $nextSequenceSerial;
            $terminalSerialSegment = null;
            if (($terminalSerialConfig['enabled'] ?? false) === true) {
                $terminalSerialOffset = max($sequenceSerialNumeric - $baseSerialStart, 0);
                $terminalSerialSegment = WipPrintStageCheckKeys::formatSerialWithPadding(
                    $baseSerialStart,
                    (int) ($terminalSerialConfig['padding_width'] ?? 0),
                    $terminalSerialOffset
                );
            }

            $wipCode = $this->generateWipCodeFromTraceMap(
                $traceMap,
                $nomenclature,
                $sequence,
                $terminalSerialConfig['column_key'] ?? null,
                $terminalSerialSegment,
                $nomenclatureFieldsByCode,
                true,
                null,
                null
            );

            LabelCodeAvailability::assertAvailable($wipCode);

            $sequenceSerialForDb = (($terminalSerialConfig['enabled'] ?? false) === true) && $terminalSerialSegment !== null
                ? (string) $terminalSerialSegment
                : (string) $sequenceSerialNumeric;

            try {
                $label = WipLabel::create([
                    'company_id' => (int) $traceMap->company_id,
                    'production_planning_id' => $productionPlanningId,
                    'production_model_id' => $productionModelId,
                    'printing_master_id' => $printingMasterId > 0 ? $printingMasterId : null,
                    'wip_code' => $wipCode,
                    'sequence_no' => $sequence,
                    'sequence_serial_number' => $sequenceSerialForDb,
                    'model_stage_id' => $resolvedModelStageId,
                    'stage_id' => $resolvedStageId,
                    'status' => 1,
                ]);
            } catch (QueryException $e) {
                if ($this->isDuplicateWipCodeException($e)) {
                    throw LabelCodeAvailability::duplicateException($e);
                }

                throw $e;
            }

            $this->journeyService->initializeForMqttStationLabel(
                $label,
                $stageTraceRows,
                $stageIsActive
            );

            return [
                'generated_count' => 1,
                'labels' => [$label],
                'generated_records' => [$label],
                'stage_trace_rows' => $stageTraceRows,
                'is_stage_completed' => false,
                'wip_label_data' => [
                    'planned_quantity' => $plannedQuantity,
                    'total_generated_wip' => (int) ($stageGeneratedCount + 1),
                    'remaining_quantity' => max($plannedQuantity - (int) ($stageGeneratedCount + 1), 0),
                ],
                'updated_at' => optional($label->created_at ?? now())->toISOString(),
            ];
        });
    }

    /**
     * MQTT print + generation attempt rows (non-blocking for hardware response time).
     */
    public function dispatchMqttPostGenerateWork(
        int $wipLabelId,
        int $modelStageId,
        ?Collection $stageTraceRows = null
    ): void {
        dispatch(function () use ($wipLabelId, $modelStageId, $stageTraceRows) {
            $label = WipLabel::query()->find($wipLabelId);
            if (! $label) {
                return;
            }

            app(MqttWipPostGeneratePrintService::class)->dispatchForMqttWipLabel(
                $label,
                $stageTraceRows
            );

            app(WipLabelJourneyService::class)->recordWipGenerationAttemptsAfterBulkInsert(
                $label,
                $modelStageId
            );
        })->afterResponse();
    }

    private function isMqttTraceMapStageActive(ProductionPlanningTraceMap $traceMap): bool
    {
        $status = $traceMap->planning_stage_status;
        if ($status === null) {
            return true;
        }

        return (int) $status === 1;
    }

    private function resolveMaxSequenceSerialForModelAndPrintingMaster(
        int $productionModelId,
        int $printingMasterId,
        ?string $resetSerial = null
    ): int {
        return MaxSequenceSerialForModelAndPrinter::resolve(
            $productionModelId,
            $printingMasterId,
            resetSerial: $resetSerial
        );
    }

    private function generateWipCodeFromTraceMap(
        ProductionPlanningTraceMap $traceMap,
        string $nomenclature,
        int $sequence,
        ?string $terminalSerialColumnKey,
        ?string $terminalSerialSegment,
        $fieldsByCode = null,
        bool $strictResolve = false,
        ?PrintingMaster $printingMasterPreloaded = null,
        ?ProductionModel $productionModelPreloaded = null
    ): string {
        if (trim($nomenclature) === '') {
            if ($strictResolve) {
                throw new \Exception('Printing master nomenclature is required for WIP generation.', 422);
            }
            return $this->generateFallbackWipCodeFromTraceMap($traceMap, $sequence);
        }

        $codes = array_values(array_filter(array_map('trim', explode('-', $nomenclature))));
        $codes = array_values(array_filter($codes, fn (string $code) => ! $this->isDisabledCode($code)));
        if (empty($codes)) {
            if ($strictResolve) {
                throw new \Exception('Nomenclature codes are invalid for WIP generation.', 422);
            }
            return $this->generateFallbackWipCodeFromTraceMap($traceMap, $sequence);
        }

        if ($fieldsByCode === null) {
            $fieldsByCode = NomenclatureField::query()
                ->whereIn('code', $codes)
                ->get()
                ->keyBy('code');
        }

        $printingMaster = $printingMasterPreloaded;
        if ($printingMaster === null && ! empty($traceMap->printing_master_id)) {
            $printingMaster = PrintingMaster::withoutGlobalScopes()
                ->with(['printingCategory', 'brand'])
                ->find((int) $traceMap->printing_master_id);
        }

        $productionModel = $productionModelPreloaded;
        if ($productionModel === null && ! empty($traceMap->production_model_id)) {
            $productionModel = ProductionModel::withTrashed()
                ->with('brand')
                ->find((int) $traceMap->production_model_id);
        }

        $segments = [];
        foreach ($codes as $code) {
            $field = $fieldsByCode->get($code);
            if (!$field || empty($field->column_key)) {
                if ($strictResolve) {
                    throw new \Exception("Nomenclature code '{$code}' is not mapped in nomenclature_fields.", 422);
                }
                $segments[] = '';
                continue;
            }

            $segments[] = $this->resolveNomenclatureValueFromTraceMap(
                (string) $code,
                (string) $field->column_key,
                $traceMap,
                $sequence,
                $terminalSerialColumnKey,
                $terminalSerialSegment,
                $printingMaster,
                $productionModel
            );
        }

        // If any nomenclature segment cannot be resolved from the trace-map snapshot,
        // fall back to the legacy deterministic WIP format.
        if (collect($segments)->contains(fn ($segment) => trim((string) $segment) === '')) {
            if ($strictResolve) {
                throw new \Exception('Unable to resolve all nomenclature segments from trace map values.', 422);
            }
            return $this->generateFallbackWipCodeFromTraceMap($traceMap, $sequence);
        }

        return implode('', $segments);
    }

    private function generateWipCode(
        ProductionPlanning $planning,
        ?PrintingMaster $printingMaster,
        string $nomenclature,
        int $sequence,
        ?int $customerSerialNumber,
        ?int $wipSerialNumber,
        $fieldsByCode = null,
        ?string $lineCode = null
    ): string
    {
        if (trim($nomenclature) === '') {
            return $this->generateFallbackWipCode($planning, $sequence);
        }

        $codes = array_values(array_filter(array_map('trim', explode('-', $nomenclature))));
        $codes = array_values(array_filter($codes, fn (string $code) => ! $this->isDisabledCode($code)));
        if (empty($codes)) {
            return $this->generateFallbackWipCode($planning, $sequence);
        }

        if ($fieldsByCode === null) {
            $fieldsByCode = NomenclatureField::query()
                ->whereIn('code', $codes)
                ->get()
                ->keyBy('code');
        }

        $segments = [];
        foreach ($codes as $code) {
            $field = $fieldsByCode->get($code);
            if (!$field || empty($field->column_key)) {
                $segments[] = $code;
                continue;
            }

            $segments[] = $this->resolveNomenclatureValue(
                (string) $field->column_key,
                $planning,
                $printingMaster,
                $sequence,
                $customerSerialNumber,
                $wipSerialNumber,
                $lineCode
            );
        }

        return implode('', $segments);
    }

    private function resolveNomenclatureFieldsByCode(string $nomenclature)
    {
        $codes = array_values(array_filter(array_map('trim', explode('-', $nomenclature))));
        $codes = array_values(array_filter($codes, fn (string $code) => ! $this->isDisabledCode($code)));
        if (empty($codes)) {
            return collect();
        }

        return NomenclatureField::query()
            ->whereIn('code', $codes)
            ->get()
            ->keyBy('code');
    }

    private function resolveNomenclatureValue(
        string $columnKey,
        ProductionPlanning $planning,
        ?PrintingMaster $printingMaster,
        int $sequence,
        ?int $customerSerialNumber,
        ?int $wipSerialNumber,
        ?string $lineCode = null
    ): string {
        $columnKey = trim($columnKey);
        if ($this->isDisabledColumnKey($columnKey)) {
            return '';
        }
        $productionModel = $planning->production_model;

        // Serial fields must always be generated sequentially per label.
        if ($columnKey === 'customer_serial_number') {
            $serialValue = $customerSerialNumber ?? $sequence;
            return (string) $serialValue;
        }

        $value = null;

        if ($printingMaster) {
            $value = data_get($printingMaster, $columnKey);

            if (is_null($value)) {
                $value = match ($columnKey) {
                    'printing_category' => data_get($printingMaster, 'printingCategory.name'),
                    'brand' => data_get($printingMaster, 'brand.name'),
                    default => null,
                };
            }
        }

        if (is_null($value) && $productionModel) {
            $value = data_get($productionModel, $columnKey);

            if (is_null($value)) {
                $value = match ($columnKey) {
                    'brand' => data_get($productionModel, 'brand.name'),
                    'inverter_type' => data_get($productionModel, 'inverter_code'),
                    'ac_type' => data_get($productionModel, 'ac_type_code'),
                    'customer_serial_number' => data_get($productionModel, 'customer_serial_start_number'),
                    'model_code_rating' => data_get($productionModel, 'model_code'),
                    default => null,
                };
            }
        }

        if (is_null($value)) {
            $value = match ($columnKey) {
                'line_code' => $lineCode !== null && trim($lineCode) !== '' ? $lineCode : data_get($planning, 'line.line_code'),
                'customer_serial_number' => $customerSerialNumber,
                default => null,
            };
        }

        return trim((string) ($value ?? ''));
    }

    private function resolveNomenclatureValueFromTraceMap(
        string $token,
        string $columnKey,
        ProductionPlanningTraceMap $traceMap,
        int $sequence,
        ?string $terminalSerialColumnKey,
        ?string $terminalSerialSegment,
        ?PrintingMaster $printingMaster = null,
        ?ProductionModel $productionModel = null
    ): string {
        $columnKey = trim($columnKey);
        if ($this->isDisabledColumnKey($columnKey)) {
            return '';
        }

        $configured = $this->fixedValueFromPrintingMasterConfigByToken($printingMaster, $token);
        if ($configured !== '') {
            return $configured;
        }

        if (strtoupper(trim($token)) === 'W' || $columnKey === 'week') {
            return $this->isoWeekSegmentFromSystemDate();
        }

        if (! $this->tokenAllowsTraceMapFallback($token)) {
            return '';
        }

        if ($columnKey === 'serial_start_number' && $terminalSerialColumnKey === 'serial_start_number') {
            if ($terminalSerialSegment !== null && $terminalSerialSegment !== '') {
                return (string) $terminalSerialSegment;
            }

            return (string) $sequence;
        }

        if ($columnKey === 'serial_start_number' && $terminalSerialColumnKey !== 'serial_start_number') {
            $spec = WipPrintStageCheckKeys::parseSerialStartSpec($traceMap);

            return WipPrintStageCheckKeys::formatSerialWithPadding(
                $spec['base_numeric'],
                $spec['padding_width'],
                0
            );
        }

        $value = data_get($traceMap, $columnKey);
        if (is_null($value)) {
            $value = data_get($traceMap, 'model_' . $columnKey);
        }

        if (is_null($value)) {
            $value = match ($columnKey) {
                'line_code' => (string) ($traceMap->line_code ?? ''),
                'line_name' => (string) ($traceMap->line_name ?? ''),
                'stage_code' => (string) ($traceMap->stage_code ?? ''),
                'stage_name' => (string) ($traceMap->stage_name ?? ''),
                'inverter_type' => (string) ($traceMap->model_inverter_code ?? ''),
                'ac_type' => (string) ($traceMap->model_ac_type_code ?? ''),
                'brand' => (string) ($traceMap->model_brand_id ?? ''),
                'model_code_rating' => (string) ($traceMap->model_code_rating ?? $traceMap->model_code ?? ''),
                'model_code' => (string) ($traceMap->model_code ?? ''),
                'kit_number' => (string) ($traceMap->model_kit_number ?? ''),
                'factory_code' => (string) ($traceMap->factory_code ?? ''),
                'location_code' => (string) ($traceMap->location_code ?? ''),
                'year' => (string) ($traceMap->year ?? ''),
                'year_alphabet' => (string) ($traceMap->year_alphabet ?? ''),
                'month' => (string) ($traceMap->month ?? ''),
                'month_alphabet' => (string) ($traceMap->month_alphabet ?? ''),
                'week' => (string) ($traceMap->week ?? ''),
                'week_alphabet' => (string) ($traceMap->week_alphabet ?? ''),
                'day' => (string) ($traceMap->day ?? ''),
                'special_character' => (string) ($traceMap->special_character ?? ''),
                'serial_limit' => (string) ($traceMap->serial_limit ?? ''),
                'reset_serial' => (string) ($traceMap->reset_serial ?? ''),
                'wip_prefix' => $traceMap->wip_prefix ?? null,
                'customer_serial_number' => '',
                default => null,
            };
        }

        return trim((string) ($value ?? ''));
    }

    private function isEmptyNomenclatureValue(mixed $value): bool
    {
        if ($value === null) {
            return true;
        }

        return trim((string) $value) === '';
    }

    private function resolveTerminalSerialConfig(
        ProductionPlanningTraceMap $traceMap,
        string $nomenclature,
        $fieldsByCode,
        int $productionModelId,
        int $printingMasterId
    ): array {
        $codes = array_values(array_filter(array_map('trim', explode('-', $nomenclature))));
        $codes = array_values(array_filter($codes, fn (string $code) => ! $this->isDisabledCode($code)));
        if (empty($codes)) {
            return ['enabled' => false, 'column_key' => null, 'base_numeric' => 0, 'padding_width' => 0];
        }

        // SSNO can appear anywhere in nomenclature (not only the last token).
        $hasTerminalSerialToken = false;
        foreach ($codes as $code) {
            $field = $fieldsByCode->get($code);
            $columnKey = trim((string) ($field->column_key ?? $code));
            if ($columnKey === 'serial_start_number') {
                $hasTerminalSerialToken = true;
                break;
            }
        }
        if (! $hasTerminalSerialToken) {
            return ['enabled' => false, 'column_key' => null, 'base_numeric' => 0, 'padding_width' => 0];
        }

        $spec = $this->resolveSerialStartSpecFromTraceMaps($productionModelId, $printingMasterId, $traceMap);

        return [
            'enabled' => true,
            'column_key' => 'serial_start_number',
            'base_numeric' => $spec['base_numeric'],
            'padding_width' => $spec['padding_width'],
        ];
    }

    /**
     * Resolve SSNO base from production_planning_trace_maps for a
     * (production_model_id, printing_master_id) pair; fallback to current trace row.
     *
     * @return array{base_numeric: int, padding_width: int}
     */
    private function resolveSerialStartSpecFromTraceMaps(
        int $productionModelId,
        int $printingMasterId,
        ProductionPlanningTraceMap $fallbackTraceMap
    ): array {
        $fromFallback = trim((string) ($fallbackTraceMap->serial_start_number ?? ''));
        if ($fromFallback !== '') {
            return WipPrintStageCheckKeys::parseSerialStartSpec($fallbackTraceMap);
        }

        if ($productionModelId > 0 && $printingMasterId > 0) {
            $serialStart = ProductionPlanningTraceMap::query()
                ->where('production_model_id', $productionModelId)
                ->where('printing_master_id', $printingMasterId)
                ->whereNotNull('serial_start_number')
                ->where('serial_start_number', '!=', '')
                ->orderByDesc('production_planning_id')
                ->orderByDesc('id')
                ->value('serial_start_number');

            if ($serialStart !== null && trim((string) $serialStart) !== '') {
                return WipPrintStageCheckKeys::parseSerialStartSpec([
                    'serial_start_number' => (string) $serialStart,
                ]);
            }
        }

        return WipPrintStageCheckKeys::parseSerialStartSpec($fallbackTraceMap);
    }

    private function generateFallbackWipCode(ProductionPlanning $planning, int $sequence): string
    {
        $prefix = 'WIP';
        $lineCode = str_pad((string) $planning->line_id, 3, '0', STR_PAD_LEFT);
        $modelCode = str_pad((string) $planning->production_model_id, 2, '0', STR_PAD_LEFT);
        $year = date('y');
        $sequenceStr = str_pad((string) $sequence, 5, '0', STR_PAD_LEFT);

        return $prefix . $lineCode . $modelCode . $year . $sequenceStr;
    }

    private function generateFallbackWipCodeFromTraceMap(ProductionPlanningTraceMap $traceMap, int $sequence): string
    {
        $prefix = 'WIP';
        $lineCode = str_pad((string) ($traceMap->line_id ?? 0), 3, '0', STR_PAD_LEFT);
        $modelCode = str_pad((string) ($traceMap->production_model_id ?? 0), 2, '0', STR_PAD_LEFT);
        $year = date('y');
        $sequenceStr = str_pad((string) $sequence, 5, '0', STR_PAD_LEFT);

        return $prefix . $lineCode . $modelCode . $year . $sequenceStr;
    }

    private function isDuplicateWipCodeException(QueryException $e): bool
    {
        $message = strtolower((string) $e->getMessage());
        return str_contains($message, 'duplicate entry') && str_contains($message, 'wip_code');
    }

    private function isDisabledCode(string $code): bool
    {
        return in_array(strtoupper(trim($code)), self::DISABLED_CODES, true);
    }

    private function isDisabledColumnKey(string $columnKey): bool
    {
        return in_array(trim($columnKey), self::DISABLED_COLUMN_KEYS, true);
    }

    private function currentMonthKey(): string
    {
        return now()->format('Y-m');
    }

    private function isoWeekSegmentFromSystemDate(): string
    {
        return str_pad((string) now(config('app.timezone'))->isoWeek(), 2, '0', STR_PAD_LEFT);
    }

    private function fixedValueFromPrintingMasterConfigByToken(?PrintingMaster $printingMaster, string $token): string
    {
        if (! $printingMaster) {
            return '';
        }
        $config = $printingMaster->nomenclature_config_json;
        if (is_string($config)) {
            $config = json_decode($config, true);
        }
        if (! is_array($config)) {
            return '';
        }
        $monthKey = $this->currentMonthKey();
        $monthRow = $config['month_configs'][$monthKey] ?? null;
        if (! is_array($monthRow)) {
            return '';
        }
        $segment = $monthRow['values'][$token] ?? null;
        if (! is_array($segment)) {
            return '';
        }
        return trim((string) ($segment['fixedValue'] ?? ''));
    }

    private function tokenAllowsTraceMapFallback(string $token): bool
    {
        return in_array(strtoupper(trim($token)), ['MC', 'MCR', 'INC', 'DTC', 'KIT', 'SSNO', 'LC', 'WIP'], true);
    }
}
