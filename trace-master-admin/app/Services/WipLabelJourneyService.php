<?php

namespace App\Services;

use App\Models\ModelStage;
use App\Models\ModelStagePrintConfig;
use App\Models\ModelStageScanType;
use App\Models\ProductionPlanningStage;
use App\Models\ProductionPlanningTraceMap;
use App\Models\WipLabel;
use App\Models\WipLabelScanLog;
use App\Models\WipLabelStageCheck;
use App\Models\WipLabelStageCheckAttempt;
use App\Models\WipLabelStageHistory;
use App\Support\WipPrintStageCheckKeys;
use Illuminate\Support\Collection;

class WipLabelJourneyService
{
    public function __construct(
        protected WipLabelStageCheckTypeResolver $wipLabelStageCheckTypeResolver,
        protected PlanningStageCompletionService $planningStageCompletionService,
        protected WipLabelStageCheckAttemptService $stageCheckAttemptService
    ) {
    }

    public function initializeHistoriesForLabels(
        int $productionPlanningId,
        Collection $labels,
        int $currentModelStageId
    ): void {
        if ($labels->isEmpty()) {
            return;
        }

        $stageMaps = ProductionPlanningTraceMap::query()
            ->where('production_planning_id', $productionPlanningId)
            ->orderBy('stage_sequence')
            ->orderBy('id')
            ->get()
            ->unique('model_stage_id')
            ->values();

        if ($stageMaps->isEmpty()) {
            return;
        }
        $activeModelStageIds = $this->activePlanningModelStageIdSet($productionPlanningId);

        foreach ($labels as $label) {
            foreach ($stageMaps as $stageMap) {
                $status = ((int) $stageMap->model_stage_id === $currentModelStageId) ? 2 : 0;
                $modelStageId = (int) $stageMap->model_stage_id;

                WipLabelStageHistory::updateOrCreate(
                    [
                        'wip_label_id' => (int) $label->id,
                        'model_stage_id' => $modelStageId,
                    ],
                    [
                        'company_id' => auth()->user()?->company_id,
                        'production_planning_id' => $productionPlanningId,
                        'stage_id' => (int) $stageMap->stage_id,
                        'stage_sequence' => (int) $stageMap->stage_sequence,
                        'status' => $status,
                        'entered_at' => $status === 2 ? now() : null,
                        'passed_at' => $status === 2 ? now() : null,
                        'exited_at' => $status === 2 ? now() : null,
                        'attempt_count' => $status === 2 ? 1 : 0,
                        'last_scanned_by' => auth()->id(),
                    ]
                );

                if (!isset($activeModelStageIds[$modelStageId])) {
                    WipLabelStageCheck::query()
                        ->where('wip_label_id', (int) $label->id)
                        ->where('model_stage_id', $modelStageId)
                        ->delete();
                    continue;
                }

                $definitions = $this->definitionsForPrimaryScanChecks(
                    $stageMap,
                    (int) $label->id,
                    (string) $label->wip_code,
                    $productionPlanningId,
                    $status,
                    now(),
                    auth()->id()
                );

                $expectedKeys = [];
                foreach ($definitions as $def) {
                    $expectedKeys[] = $def['reference_key'];
                    $values = collect($def)
                        ->except(['reference_key', 'check_type', 'created_at', 'updated_at'])
                        ->all();
                    $check = WipLabelStageCheck::updateOrCreate(
                        [
                            'wip_label_id' => (int) $label->id,
                            'model_stage_id' => (int) $stageMap->model_stage_id,
                            'check_type' => $def['check_type'],
                            'reference_key' => $def['reference_key'],
                        ],
                        $values
                    );
                    if ($status === 2 && in_array((string) $def['check_type'], ['wip_generate', 'wip_scan'], true)) {
                        $this->recordWipGenerationAttempt($check, (string) $label->wip_code, (string) $def['check_type']);
                    }
                }

                $deleteQuery = WipLabelStageCheck::query()
                    ->where('wip_label_id', (int) $label->id)
                    ->where('model_stage_id', (int) $stageMap->model_stage_id)
                    ->whereIn('check_type', [
                        'wip_scan',
                        'wip_generate',
                        WipLabelStageCheck::CHECK_TYPE_PREVIOUS_LABEL_SCAN,
                    ]);
                if ($expectedKeys !== []) {
                    $deleteQuery->whereNotIn('reference_key', $expectedKeys);
                }
                $deleteQuery->delete();
            }

            $this->initializeRequiredChecksForLabel(
                $productionPlanningId,
                (int) $label->id
            );

            WipLabelScanLog::create([
                'company_id' => auth()->user()?->company_id,
                'production_planning_id' => $productionPlanningId,
                'wip_label_id' => (int) $label->id,
                'model_stage_id' => $currentModelStageId,
                'stage_id' => (int) $label->stage_id,
                'scan_type' => 'generation',
                'result' => 'pass',
                'request_payload' => [
                    'wip_code' => $label->wip_code,
                ],
                'response_payload' => [
                    'message' => 'WIP label generated and initialized in journey',
                ],
                'scanned_by' => auth()->id(),
                'scanned_at' => now(),
            ]);
        }
    }

    /**
     * Inserts {@see WipLabelStageCheck} rows for a single model stage (primary scan definitions + print / part / MQTT).
     * No-op when rows already exist for this label + stage, or when the stage is not Active in planning.
     */
    public function insertStationChecksForModelStage(
        int $productionPlanningId,
        WipLabel $label,
        int $targetModelStageId,
        bool $markPrimaryChecksPassed,
        ?Collection $preloadedStageTraceRows = null,
        ?bool $stageIsActive = null
    ): void {
        if (WipLabelStageCheck::query()
            ->where('wip_label_id', (int) $label->id)
            ->where('model_stage_id', $targetModelStageId)
            ->exists()) {
            return;
        }

        $definitions = $this->collectExpectedStationCheckRows(
            $productionPlanningId,
            $label,
            $targetModelStageId,
            $markPrimaryChecksPassed,
            $preloadedStageTraceRows,
            $stageIsActive
        );

        if ($definitions === null || $definitions === []) {
            return;
        }

        $now = now();
        $defaults = $this->stationCheckRowDefaults($now);
        $normalizedChecks = array_map(
            static fn (array $row) => array_merge($defaults, $row),
            $definitions
        );

        WipLabelStageCheck::insert($normalizedChecks);
    }

    /**
     * Insert only expected station rows that are not yet present for this label + stage.
     * Does not reset or overwrite existing rows (preserves passed primary scans, etc.).
     *
     * @return int Number of rows inserted
     */
    public function upsertMissingStationChecksForModelStage(
        int $productionPlanningId,
        WipLabel $label,
        int $targetModelStageId,
        bool $markPrimaryChecksPassed = false
    ): int {
        $definitions = $this->collectExpectedStationCheckRows(
            $productionPlanningId,
            $label,
            $targetModelStageId,
            $markPrimaryChecksPassed
        );

        if ($definitions === null || $definitions === []) {
            return 0;
        }

        $now = now();
        $defaults = $this->stationCheckRowDefaults($now);
        $inserted = 0;

        foreach ($definitions as $row) {
            if ($this->stationCheckDefinitionExists($row)) {
                continue;
            }

            WipLabelStageCheck::query()->create(array_merge($defaults, $row));
            $inserted++;
        }

        return $inserted;
    }

    /**
     * @return list<string> Identity keys for expected station rows at this stage (empty when inactive/unconfigured).
     */
    public function expectedStationCheckIdentitiesForLabelStage(
        int $productionPlanningId,
        WipLabel $label,
        int $targetModelStageId,
        bool $markPrimaryChecksPassed = false
    ): array {
        $definitions = $this->collectExpectedStationCheckRows(
            $productionPlanningId,
            $label,
            $targetModelStageId,
            $markPrimaryChecksPassed
        );

        if ($definitions === null || $definitions === []) {
            return [];
        }

        return array_values(array_unique(array_map(
            fn (array $row) => self::stationCheckIdentityFromDefinition($row),
            $definitions
        )));
    }

    public static function stationCheckIdentityFromDefinition(array $row): string
    {
        $checkType = (string) ($row['check_type'] ?? '');

        if ($checkType === 'part') {
            return 'part:' . (int) ($row['part_id'] ?? 0);
        }

        return $checkType . ':' . (string) ($row['reference_key'] ?? '');
    }

    public static function stationCheckIdentityFromModel(WipLabelStageCheck $row): string
    {
        $checkType = (string) ($row->check_type ?? '');

        if ($checkType === 'part') {
            return 'part:' . (int) ($row->part_id ?? 0);
        }

        return $checkType . ':' . (string) ($row->reference_key ?? '');
    }

    /**
     * @return list<array<string, mixed>>|null Null when stage inactive or unconfigured; empty when no checks expected.
     */
    private function collectExpectedStationCheckRows(
        int $productionPlanningId,
        WipLabel $label,
        int $targetModelStageId,
        bool $markPrimaryChecksPassed,
        ?Collection $preloadedStageTraceRows = null,
        ?bool $stageIsActive = null
    ): ?array {
        if ($preloadedStageTraceRows !== null) {
            if ($stageIsActive === false) {
                return null;
            }
            if ($stageIsActive === null) {
                $activeModelStageIds = $this->activePlanningModelStageIdSet($productionPlanningId);
                if (! isset($activeModelStageIds[$targetModelStageId])) {
                    return null;
                }
            }

            $stageRows = $preloadedStageTraceRows->values();
            if ($stageRows->isEmpty()) {
                return null;
            }

            $traceMaps = $stageRows;
        } else {
            $traceMaps = ProductionPlanningTraceMap::query()
                ->select([
                    'id',
                    'model_stage_id',
                    'stage_id',
                    'stage_sequence',
                    'scan_type',
                    'is_wip_stage',
                    'production_model_id',
                    'check_type',
                    'stage_label_option',
                    'model_stage_part_id',
                    'part_id',
                    'part_nomenclature_value',
                    'stage_validation_type',
                    'rules_json',
                    'model_stage_print_config_id',
                    'printing_master_id',
                ])
                ->where('production_planning_id', $productionPlanningId)
                ->orderBy('stage_sequence')
                ->orderBy('id')
                ->get();

            if ($traceMaps->isEmpty()) {
                return null;
            }

            $activeModelStageIds = $this->activePlanningModelStageIdSet($productionPlanningId);
            if (! isset($activeModelStageIds[$targetModelStageId])) {
                return null;
            }

            $stageRows = $traceMaps->where('model_stage_id', $targetModelStageId)->values();
            if ($stageRows->isEmpty()) {
                return null;
            }
        }

        $stageMap = $stageRows->first();
        $modelStageId = (int) $stageMap->model_stage_id;

        $scanTypesForStage = ModelStageScanType::query()
            ->where('model_stage_id', $modelStageId)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $resolvedWipPrintingMasterIds = $traceMaps
            ->filter(fn ($row) => (bool) ($row->is_wip_stage ?? false))
            ->pluck('printing_master_id')
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id > 0)
            ->unique()
            ->values()
            ->all();
        $hasResolvedWipStage = $traceMaps->contains(fn ($row) => (bool) ($row->is_wip_stage ?? false));

        $primaryStatus = $markPrimaryChecksPassed ? 2 : 0;
        $userId = auth()->id();
        $now = now();

        $checkRows = [];

        foreach ($this->definitionsForPrimaryScanChecks(
            $stageMap,
            (int) $label->id,
            (string) $label->wip_code,
            $productionPlanningId,
            $primaryStatus,
            $now,
            $userId,
            $scanTypesForStage,
            $hasResolvedWipStage,
            $resolvedWipPrintingMasterIds
        ) as $row) {
            $checkRows[] = $row;
        }

        $stageId = (int) ($stageRows->first()->stage_id ?? 0);

        $requiresPrinting = $stageRows->contains(function ($traceMap) {
            return $this->isPrintingEnabled($traceMap->stage_label_option);
        });

        if ($requiresPrinting) {
            $printStations = WipPrintStageCheckKeys::expectedPrintStations($modelStageId, $stageRows);
            $fallbackPrintingMasterId = (int) ($stageRows->pluck('printing_master_id')
                ->map(fn ($id) => (int) $id)
                ->first(fn ($id) => $id > 0) ?? 0);
            foreach ($printStations as $station) {
                $srcStageId = isset($station['source_model_stage_id'])
                    ? (int) $station['source_model_stage_id']
                    : 0;
                $printingMasterId = isset($station['printing_master_id'])
                    ? (int) $station['printing_master_id']
                    : 0;
                if ($printingMasterId <= 0) {
                    $printingMasterId = $fallbackPrintingMasterId;
                }
                $checkRows[] = [
                    'production_planning_id' => $productionPlanningId,
                    'wip_label_id' => (int) $label->id,
                    'model_stage_id' => $modelStageId,
                    'stage_id' => $stageId,
                    'trace_map_id' => null,
                    'printing_master_id' => $printingMasterId > 0 ? $printingMasterId : null,
                    'source_model_stage_id' => $srcStageId > 0 ? $srcStageId : null,
                    'check_type' => 'print',
                    'reference_key' => $station['reference_key'],
                    'parameter_key' => null,
                    'status' => 0,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        foreach ($stageRows->where('check_type', 'part') as $traceMap) {
            $partId = (int) ($traceMap->part_id ?? 0);
            if ($partId <= 0) {
                continue;
            }
            $checkRows[] = [
                'production_planning_id' => $productionPlanningId,
                'wip_label_id' => (int) $label->id,
                'model_stage_id' => $modelStageId,
                'stage_id' => (int) $traceMap->stage_id,
                'trace_map_id' => (int) $traceMap->id,
                'part_id' => $partId > 0 ? $partId : null,
                'check_type' => 'part',
                'reference_key' => $partId > 0 ? ('part:' . $partId) : null,
                'parameter_key' => null,
                'status' => 0,
                'expected_value' => (string) ($traceMap->part_nomenclature_value ?? ''),
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        foreach ($stageRows as $traceMap) {
            if (strtolower((string) ($traceMap->stage_validation_type ?? '')) !== 'mqtt') {
                continue;
            }
            if (! in_array((string) $traceMap->check_type, ['mqtt', 'rule'], true)) {
                continue;
            }

            $decoded = $traceMap->rules_json;
            if (is_string($decoded)) {
                $decoded = json_decode($decoded, true);
            }
            $rules = is_array($decoded) ? ($decoded['rules'] ?? []) : [];
            if (empty($rules)) {
                continue;
            }

            foreach ($rules as $rule) {
                $ruleId = (int) ($rule['id'] ?? 0);
                $checkRows[] = [
                    'production_planning_id' => $productionPlanningId,
                    'wip_label_id' => (int) $label->id,
                    'model_stage_id' => $modelStageId,
                    'stage_id' => (int) $traceMap->stage_id,
                    'trace_map_id' => (int) $traceMap->id,
                    'check_type' => 'mqtt',
                    'reference_key' => 'mqtt:' . ($ruleId > 0 ? $ruleId : (int) $traceMap->id),
                    'parameter_key' => (string) ($rule['parameter_key'] ?? ''),
                    'status' => 0,
                    'expected_value' => json_encode([
                        'operator' => $rule['rule_operator'] ?? null,
                        'value' => $rule['rule_value'] ?? null,
                        'min' => $rule['rule_min_value'] ?? null,
                        'max' => $rule['rule_max_value'] ?? null,
                    ]),
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        $dedupedChecks = [];
        foreach ($checkRows as $row) {
            $key = implode('|', [
                (int) $row['wip_label_id'],
                (int) $row['model_stage_id'],
                (string) $row['check_type'],
                (string) (($row['check_type'] ?? '') === 'part'
                    ? ($row['part_id'] ?? '')
                    : ($row['reference_key'] ?? '')),
            ]);
            $dedupedChecks[$key] = $row;
        }

        return array_values($dedupedChecks);
    }

    /**
     * @return array<string, mixed>
     */
    private function stationCheckRowDefaults(\Illuminate\Support\Carbon $now): array
    {
        return [
            'production_planning_id' => null,
            'wip_label_id' => null,
            'model_stage_id' => null,
            'stage_id' => null,
            'trace_map_id' => null,
            'part_id' => null,
            'printing_master_id' => null,
            'source_model_stage_id' => null,
            'check_type' => null,
            'reference_key' => null,
            'parameter_key' => null,
            'status' => 0,
            'expected_value' => null,
            'actual_value' => null,
            'reason' => null,
            'validated_by' => null,
            'validated_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }

    private function stationCheckDefinitionExists(array $row): bool
    {
        $query = WipLabelStageCheck::query()
            ->where('wip_label_id', (int) ($row['wip_label_id'] ?? 0))
            ->where('model_stage_id', (int) ($row['model_stage_id'] ?? 0))
            ->where('check_type', (string) ($row['check_type'] ?? ''));

        if ((string) ($row['check_type'] ?? '') === 'part') {
            $query->where('part_id', (int) ($row['part_id'] ?? 0));
        } else {
            $query->where('reference_key', (string) ($row['reference_key'] ?? ''));
        }

        return $query->exists();
    }

    /**
     * Creates a single {@see WipLabelStageHistory} row for one model stage when absent.
     * Used with MQTT generation (passed) and when unlocking the next active stage (pending).
     */
    public function insertStageHistoryForModelStage(
        int $productionPlanningId,
        WipLabel $label,
        int $targetModelStageId,
        bool $markStagePassed,
        ?object $preloadedStageMap = null,
        ?bool $stageIsActive = null
    ): void {
        if (WipLabelStageHistory::query()
            ->where('wip_label_id', (int) $label->id)
            ->where('model_stage_id', $targetModelStageId)
            ->exists()) {
            return;
        }

        if ($preloadedStageMap !== null) {
            if ($stageIsActive === false) {
                return;
            }
            if ($stageIsActive === null) {
                $activeModelStageIds = $this->activePlanningModelStageIdSet($productionPlanningId);
                if (! isset($activeModelStageIds[$targetModelStageId])) {
                    return;
                }
            }
            $stageMap = $preloadedStageMap;
        } else {
            $activeModelStageIds = $this->activePlanningModelStageIdSet($productionPlanningId);
            if (! isset($activeModelStageIds[$targetModelStageId])) {
                return;
            }

            $stageMap = ProductionPlanningTraceMap::query()
                ->where('production_planning_id', $productionPlanningId)
                ->where('model_stage_id', $targetModelStageId)
                ->orderBy('stage_sequence')
                ->orderBy('id')
                ->first();

            if (! $stageMap) {
                return;
            }
        }

        $companyId = auth()->user()?->company_id;
        $userId = auth()->id();
        $now = now();
        $status = $markStagePassed ? 2 : 0;

        WipLabelStageHistory::create([
            'company_id' => $companyId,
            'production_planning_id' => $productionPlanningId,
            'wip_label_id' => (int) $label->id,
            'model_stage_id' => $targetModelStageId,
            'stage_id' => (int) $stageMap->stage_id,
            'stage_sequence' => (int) $stageMap->stage_sequence,
            'status' => $status,
            'entered_at' => $status === 2 ? $now : null,
            'passed_at' => $status === 2 ? $now : null,
            'exited_at' => $status === 2 ? $now : null,
            'attempt_count' => $status === 2 ? 1 : 0,
            'last_scanned_by' => $userId,
        ]);
    }

    /**
     * @see insertStageHistoryForModelStage
     */
    public function buildStageHistoryForStage(
        int $productionPlanningId,
        WipLabel $label,
        int $targetModelStageId,
        bool $markStagePassed = false
    ): void {
        $this->insertStageHistoryForModelStage(
            $productionPlanningId,
            $label,
            $targetModelStageId,
            $markStagePassed
        );
    }

    /**
     * @see insertStationChecksForModelStage
     */
    public function buildStationChecksForStage(
        int $productionPlanningId,
        WipLabel $label,
        int $targetModelStageId,
        bool $markPrimaryChecksPassed = false
    ): void {
        $this->insertStationChecksForModelStage(
            $productionPlanningId,
            $label,
            $targetModelStageId,
            $markPrimaryChecksPassed
        );
    }

    public function initializeForNewLabelFast(
        int $productionPlanningId,
        WipLabel $label,
        int $currentModelStageId
    ): void {
        if (! ProductionPlanningTraceMap::query()
            ->where('production_planning_id', $productionPlanningId)
            ->where('model_stage_id', $currentModelStageId)
            ->exists()) {
            return;
        }

        $companyId = auth()->user()?->company_id;
        $userId = auth()->id();
        $now = now();

        $this->buildStageHistoryForStage(
            $productionPlanningId,
            $label,
            $currentModelStageId,
            true
        );

        $this->buildStationChecksForStage(
            $productionPlanningId,
            $label,
            $currentModelStageId,
            true
        );

        WipLabelScanLog::create([
            'company_id' => $companyId,
            'production_planning_id' => $productionPlanningId,
            'wip_label_id' => (int) $label->id,
            'model_stage_id' => $currentModelStageId,
            'stage_id' => (int) $label->stage_id,
            'scan_type' => 'generation',
            'result' => 'pass',
            'request_payload' => [
                'wip_code' => $label->wip_code,
            ],
            'response_payload' => [
                'message' => 'WIP label generated and initialized in journey',
            ],
            'scanned_by' => $userId,
            'scanned_at' => $now,
        ]);

        $this->recordWipGenerationAttemptsAfterBulkInsert($label, $currentModelStageId);
    }

    /**
     * MQTT hardware path: preloaded current-stage trace rows only (no full-planning trace map load).
     */
    public function initializeForMqttStationLabel(
        WipLabel $label,
        Collection $stageTraceRows,
        bool $stageIsActive
    ): void {
        if ($stageTraceRows->isEmpty()) {
            return;
        }

        $productionPlanningId = (int) $label->production_planning_id;
        $currentModelStageId = (int) $label->model_stage_id;
        $stageMap = $stageTraceRows->sortBy('id')->first();

        $this->insertStageHistoryForModelStage(
            $productionPlanningId,
            $label,
            $currentModelStageId,
            true,
            $stageMap,
            $stageIsActive
        );

        $this->insertStationChecksForModelStage(
            $productionPlanningId,
            $label,
            $currentModelStageId,
            true,
            $stageTraceRows,
            $stageIsActive
        );

        WipLabelScanLog::create([
            'company_id' => auth()->user()?->company_id,
            'production_planning_id' => $productionPlanningId,
            'wip_label_id' => (int) $label->id,
            'model_stage_id' => $currentModelStageId,
            'stage_id' => (int) $label->stage_id,
            'scan_type' => 'generation',
            'result' => 'pass',
            'request_payload' => [
                'wip_code' => $label->wip_code,
            ],
            'response_payload' => [
                'message' => 'WIP label generated and initialized in journey',
            ],
            'scanned_by' => auth()->id(),
            'scanned_at' => now(),
        ]);
    }

    /**
     * Log append-only attempts for WIP label generation (wip_generate or auto-passed wip_scan
     * on the generation stage). Called after {@see initializeForNewLabelFast} bulk-inserts checks.
     */
    public function recordWipGenerationAttemptsAfterBulkInsert(WipLabel $label, int $currentModelStageId): void
    {
        $checks = WipLabelStageCheck::query()
            ->where('wip_label_id', (int) $label->id)
            ->where('model_stage_id', $currentModelStageId)
            ->whereIn('check_type', ['wip_generate', 'wip_scan'])
            ->where('status', 2)
            ->get([
                'id',
                'production_planning_id',
                'wip_label_id',
                'model_stage_id',
                'stage_id',
                'check_type',
                'reference_key',
                'printing_master_id',
            ]);

        if ($checks->isEmpty()) {
            return;
        }

        $now = now();
        $attemptedBy = auth()->id();
        $rows = [];
        foreach ($checks as $check) {
            $event = ((string) $check->check_type) === 'wip_generate'
                ? 'wip_generation'
                : 'wip_generation_auto_pass';

            $rows[] = [
                'wip_label_stage_check_id' => (int) $check->id,
                'attempt_no' => 1,
                'production_planning_id' => (int) $check->production_planning_id,
                'wip_label_id' => (int) $check->wip_label_id,
                'model_stage_id' => (int) $check->model_stage_id,
                'stage_id' => $check->stage_id !== null ? (int) $check->stage_id : null,
                'check_type' => (string) $check->check_type,
                'reference_key' => $check->reference_key,
                'printing_master_id' => $check->printing_master_id !== null ? (int) $check->printing_master_id : null,
                'result' => WipLabelStageCheckAttempt::RESULT_PASSED,
                'actual_value' => (string) $label->wip_code,
                'expected_value_snapshot' => null,
                'failure_reason' => null,
                'payload_json' => json_encode([
                    'event' => $event,
                    'source' => 'wip_label_generation',
                ]),
                'station_identifier' => null,
                'attempted_by' => $attemptedBy,
                'attempted_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        if ($rows !== []) {
            WipLabelStageCheckAttempt::query()->insert($rows);
        }
    }

    /**
     * One passed attempt row: label was created / generation satisfied this primary check.
     */
    private function recordWipGenerationAttempt(
        WipLabelStageCheck $check,
        string $wipCode,
        string $primaryCheckType
    ): void {
        $event = $primaryCheckType === 'wip_generate'
            ? 'wip_generation'
            : 'wip_generation_auto_pass';

        $this->stageCheckAttemptService->recordAttempt(
            $check,
            WipLabelStageCheckAttempt::RESULT_PASSED,
            [
                'actual_value' => $wipCode,
                'payload_json' => [
                    'event' => $event,
                    'source' => 'wip_label_generation',
                ],
                'attempted_by' => auth()->id(),
            ]
        );
    }

    public function markLabelStagePassed(
        int $productionPlanningId,
        int $modelStageId,
        int $stageId,
        string $wipCode
    ): array {
        $label = WipLabel::query()
            ->where('production_planning_id', $productionPlanningId)
            ->where('wip_code', $wipCode)
            ->first();

        if (!$label) {
            throw new \Exception('WIP label not found for this planning', 404);
        }

        $currentHistory = WipLabelStageHistory::query()
            ->where('wip_label_id', $label->id)
            ->where('model_stage_id', $modelStageId)
            ->first();

        if (!$currentHistory) {
            throw new \Exception('WIP stage history not initialized for this label', 422);
        }

        if ($this->hasSuccessfulStagePassScan($productionPlanningId, (int) $label->id, $modelStageId)) {
            return [
                'wip_label_id' => (int) $label->id,
                'wip_code' => $label->wip_code,
                'model_stage_id' => $modelStageId,
                'stage_id' => $stageId,
                'status' => 2,
                'status_name' => 'Passed',
                'is_planning_stage_completed' => $this->isPlanningStageMarkedCompleted($productionPlanningId, $modelStageId),
                'already_scanned' => true,
            ];
        }

        $previousHistory = WipLabelStageHistory::query()
            ->where('wip_label_id', $label->id)
            ->where('stage_sequence', '<', $currentHistory->stage_sequence)
            ->orderByDesc('stage_sequence')
            ->first();

        if ($previousHistory && (int) $previousHistory->status !== 2) {
            throw new \Exception('Previous stage is not completed for this label', 422);
        }

        $resolvedWipCheckType = $this->wipLabelStageCheckTypeResolver->resolveForModelStageId($modelStageId);
        $resolvedWipReferenceKey = $this->wipLabelStageCheckTypeResolver->referenceKeyForModelStageId($modelStageId);

        if ($resolvedWipCheckType && $resolvedWipReferenceKey) {
            WipLabelStageCheck::updateOrCreate(
                [
                    'wip_label_id' => (int) $label->id,
                    'model_stage_id' => $modelStageId,
                    'check_type' => $resolvedWipCheckType,
                    'reference_key' => $resolvedWipReferenceKey,
                ],
                [
                    'production_planning_id' => $productionPlanningId,
                    'stage_id' => $stageId,
                    'status' => 2,
                    'actual_value' => $wipCode,
                    'validated_by' => auth()->id(),
                    'validated_at' => now(),
                ]
            );
        }

        $stageTraceMaps = ProductionPlanningTraceMap::query()
            ->where('production_planning_id', $productionPlanningId)
            ->where('model_stage_id', $modelStageId)
            ->orderBy('id')
            ->get();

        $requiredPartKeys = $stageTraceMaps
            ->where('check_type', 'part')
            ->map(function ($traceMap) {
                return (int) ($traceMap->part_id ?? 0);
            })
            ->filter(fn ($id) => $id > 0)
            ->unique()
            ->values()
            ->all();

        $requiredMqttKeys = [];
        foreach ($stageTraceMaps as $traceMap) {
            if (strtolower((string) ($traceMap->stage_validation_type ?? '')) !== 'mqtt') {
                continue;
            }
            if (!in_array((string) $traceMap->check_type, ['mqtt', 'rule'], true)) {
                continue;
            }

            $decoded = $traceMap->rules_json;
            if (is_string($decoded)) {
                $decoded = json_decode($decoded, true);
            }
            $rules = is_array($decoded) ? ($decoded['rules'] ?? []) : [];

            foreach ($rules as $rule) {
                $ruleId = (int) ($rule['id'] ?? 0);
                $requiredMqttKeys[] = 'mqtt:' . ($ruleId > 0 ? $ruleId : (int) $traceMap->id);
            }
        }

        $requiresPrinting = $stageTraceMaps->contains(function ($traceMap) {
            return $this->isPrintingEnabled($traceMap->stage_label_option);
        });

        $hasAnyRequiredCheck =
            ($resolvedWipCheckType && $resolvedWipReferenceKey)
            || !empty($requiredPartKeys)
            || !empty($requiredMqttKeys)
            || $requiresPrinting;

        $pendingRequiredChecks = 0;
        if ($hasAnyRequiredCheck) {
            $pendingRequiredChecks = WipLabelStageCheck::query()
                ->where('wip_label_id', (int) $label->id)
                ->where('model_stage_id', $modelStageId)
                ->whereNotIn('status', [
                    WipLabelStageCheck::STATUS_PASSED,
                    WipLabelStageCheck::STATUS_BYPASS,
                ])
                ->where(function ($query) use (
                    $requiredPartKeys,
                    $requiredMqttKeys,
                    $requiresPrinting,
                    $modelStageId,
                    $resolvedWipCheckType,
                    $resolvedWipReferenceKey
                ) {
                    if ($resolvedWipCheckType && $resolvedWipReferenceKey) {
                        $query->where(function ($wipQuery) use ($resolvedWipCheckType, $resolvedWipReferenceKey) {
                            $wipQuery->where('check_type', $resolvedWipCheckType)
                                ->where('reference_key', $resolvedWipReferenceKey);
                        });
                    }

                    if (!empty($requiredPartKeys)) {
                        $query->orWhere(function ($partQuery) use ($requiredPartKeys) {
                            $partQuery->where('check_type', 'part')
                                ->whereIn('part_id', $requiredPartKeys);
                        });
                    }

                    if (!empty($requiredMqttKeys)) {
                        $query->orWhere(function ($mqttQuery) use ($requiredMqttKeys) {
                            $mqttQuery->where('check_type', 'mqtt')
                                ->whereIn('reference_key', $requiredMqttKeys);
                        });
                    }

                    if ($requiresPrinting) {
                        $printRefKeys = WipPrintStageCheckKeys::expectedPrintReferenceKeys(
                            $modelStageId,
                            $stageTraceMaps
                        );
                        $query->orWhere(function ($printQuery) use ($printRefKeys) {
                            $printQuery->where('check_type', 'print')
                                ->whereIn('reference_key', $printRefKeys);
                        });
                    }
                })
                ->count();
        }

        if ($pendingRequiredChecks > 0) {
            throw new \Exception(
                "Required stage checks are pending before QR pass. Pending checks: {$pendingRequiredChecks}",
                422
            );
        }

        if ((int) $currentHistory->status !== 2) {
            $currentHistory->update([
                'status' => 2,
                'entered_at' => $currentHistory->entered_at ?? now(),
                'passed_at' => now(),
                'exited_at' => now(),
                'attempt_count' => (int) $currentHistory->attempt_count + 1,
                'last_scanned_by' => auth()->id(),
            ]);
        }

        WipLabelScanLog::create([
            'company_id' => auth()->user()?->company_id,
            'production_planning_id' => $productionPlanningId,
            'wip_label_id' => (int) $label->id,
            'model_stage_id' => $modelStageId,
            'stage_id' => $stageId,
            'scan_type' => 'stage_pass',
            'result' => 'pass',
            'request_payload' => ['wip_code' => $wipCode],
            'response_payload' => ['message' => 'Stage passed'],
            'scanned_by' => auth()->id(),
            'scanned_at' => now(),
        ]);

        $isPlanningStageCompleted = $this->planningStageCompletionService->syncStageCompletionStatus(
            $productionPlanningId,
            $modelStageId,
            (int) $label->id
        );

        return [
            'wip_label_id' => (int) $label->id,
            'wip_code' => $label->wip_code,
            'model_stage_id' => $modelStageId,
            'stage_id' => $stageId,
            'status' => 2,
            'status_name' => 'Passed',
            'is_planning_stage_completed' => $isPlanningStageCompleted,
        ];
    }

    public function initializeRequiredChecksForLabel(int $productionPlanningId, int $wipLabelId): void
    {
        $traceMaps = ProductionPlanningTraceMap::query()
            ->where('production_planning_id', $productionPlanningId)
            ->orderBy('stage_sequence')
            ->orderBy('id')
            ->get();

        $traceMapsByStage = $traceMaps->groupBy(fn ($row) => (int) $row->model_stage_id);
        $activeModelStageIds = $this->activePlanningModelStageIdSet($productionPlanningId);

        foreach ($traceMapsByStage as $modelStageId => $stageRows) {
            $modelStageId = (int) $modelStageId;
            if (!isset($activeModelStageIds[$modelStageId])) {
                WipLabelStageCheck::query()
                    ->where('wip_label_id', $wipLabelId)
                    ->where('model_stage_id', $modelStageId)
                    ->delete();
                continue;
            }
            $stageId = (int) ($stageRows->first()->stage_id ?? 0);

            $requiresPrinting = $stageRows->contains(function ($traceMap) {
                return $this->isPrintingEnabled($traceMap->stage_label_option);
            });

            if ($requiresPrinting) {
                $printStations = WipPrintStageCheckKeys::expectedPrintStations($modelStageId, $stageRows);
                $printRefKeys = array_column($printStations, 'reference_key');
                $fallbackPrintingMasterId = (int) ($stageRows->pluck('printing_master_id')
                    ->map(fn ($id) => (int) $id)
                    ->first(fn ($id) => $id > 0) ?? 0);
                foreach ($printStations as $station) {
                    $printingMasterId = isset($station['printing_master_id'])
                        ? (int) $station['printing_master_id']
                        : 0;
                    if ($printingMasterId <= 0) {
                        $printingMasterId = $fallbackPrintingMasterId;
                    }
                    WipLabelStageCheck::updateOrCreate(
                        [
                            'wip_label_id' => $wipLabelId,
                            'model_stage_id' => $modelStageId,
                            'check_type' => 'print',
                            'reference_key' => $station['reference_key'],
                        ],
                        [
                            'production_planning_id' => $productionPlanningId,
                            'stage_id' => $stageId,
                            'trace_map_id' => null,
                            'printing_master_id' => $printingMasterId > 0 ? $printingMasterId : null,
                            'parameter_key' => null,
                            'status' => 0,
                        ]
                    );
                }
                WipLabelStageCheck::query()
                    ->where('wip_label_id', $wipLabelId)
                    ->where('model_stage_id', $modelStageId)
                    ->where('check_type', 'print')
                    ->whereNotIn('reference_key', $printRefKeys)
                    ->delete();
            } else {
                WipLabelStageCheck::query()
                    ->where('wip_label_id', $wipLabelId)
                    ->where('model_stage_id', $modelStageId)
                    ->where('check_type', 'print')
                    ->delete();
            }

            $partIds = [];
            foreach ($stageRows->where('check_type', 'part') as $traceMap) {
                $partId = (int) ($traceMap->part_id ?? 0);
                if ($partId <= 0) {
                    continue;
                }
                $partIds[] = $partId;
                WipLabelStageCheck::updateOrCreate(
                    [
                        'wip_label_id' => $wipLabelId,
                        'model_stage_id' => $modelStageId,
                        'check_type' => 'part',
                        'part_id' => $partId,
                    ],
                    [
                        'production_planning_id' => $productionPlanningId,
                        'stage_id' => (int) $traceMap->stage_id,
                        'trace_map_id' => (int) $traceMap->id,
                        'reference_key' => 'part:' . $partId,
                        'parameter_key' => null,
                        'status' => 0,
                        'expected_value' => (string) ($traceMap->part_nomenclature_value ?? ''),
                    ]
                );
            }
            $partDeleteQuery = WipLabelStageCheck::query()
                ->where('wip_label_id', $wipLabelId)
                ->where('model_stage_id', $modelStageId)
                ->where('check_type', 'part');
            if (!empty($partIds)) {
                $partDeleteQuery->whereNotIn('part_id', $partIds);
            }
            $partDeleteQuery->delete();

            $mqttReferenceKeys = [];
            foreach ($stageRows as $traceMap) {
                if (strtolower((string) ($traceMap->stage_validation_type ?? '')) !== 'mqtt') {
                    continue;
                }
                if (!in_array((string) $traceMap->check_type, ['mqtt', 'rule'], true)) {
                    continue;
                }

                $decoded = $traceMap->rules_json;
                if (is_string($decoded)) {
                    $decoded = json_decode($decoded, true);
                }
                $rules = is_array($decoded) ? ($decoded['rules'] ?? []) : [];
                if (empty($rules)) {
                    continue;
                }

                foreach ($rules as $rule) {
                    $ruleId = (int) ($rule['id'] ?? 0);
                    $referenceKey = 'mqtt:' . ($ruleId > 0 ? $ruleId : (int) $traceMap->id);
                    $mqttReferenceKeys[] = $referenceKey;
                    WipLabelStageCheck::updateOrCreate(
                        [
                            'wip_label_id' => $wipLabelId,
                            'model_stage_id' => $modelStageId,
                            'check_type' => 'mqtt',
                            'reference_key' => $referenceKey,
                        ],
                        [
                            'production_planning_id' => $productionPlanningId,
                            'stage_id' => (int) $traceMap->stage_id,
                            'trace_map_id' => (int) $traceMap->id,
                            'parameter_key' => (string) ($rule['parameter_key'] ?? ''),
                            'status' => 0,
                            'expected_value' => json_encode([
                                'operator' => $rule['rule_operator'] ?? null,
                                'value' => $rule['rule_value'] ?? null,
                                'min' => $rule['rule_min_value'] ?? null,
                                'max' => $rule['rule_max_value'] ?? null,
                            ]),
                        ]
                    );
                }
            }
            $mqttDeleteQuery = WipLabelStageCheck::query()
                ->where('wip_label_id', $wipLabelId)
                ->where('model_stage_id', $modelStageId)
                ->where('check_type', 'mqtt');
            if (!empty($mqttReferenceKeys)) {
                $mqttDeleteQuery->whereNotIn('reference_key', $mqttReferenceKeys);
            }
            $mqttDeleteQuery->delete();
        }
    }

    /**
     * Backward-compatible plural helper used by scan flow.
     *
     * @return list<int>
     */
    public function resolvePreviousModelStageIds(int $currentModelStageId): array
    {
        $previousId = $this->resolvePreviousModelStageId($currentModelStageId);

        return $previousId !== null ? [$previousId] : [];
    }

    /**
     * Resolve the nearest previous stage that is active in planning and has generated checks
     * for this label. Inactive stages and active stages with zero generated checks are skipped.
     */
    public function resolveNearestPreviousActiveModelStageIdForLabel(
        int $productionPlanningId,
        int $wipLabelId,
        int $currentModelStageId
    ): ?int {
        if ($productionPlanningId <= 0 || $wipLabelId <= 0 || $currentModelStageId <= 0) {
            return null;
        }

        $current = ModelStage::query()
            ->select(['id', 'production_model_id', 'stage_sequence'])
            ->find($currentModelStageId);
        if (! $current) {
            return null;
        }

        $activeStageIdSet = ProductionPlanningStage::query()
            ->where('production_planning_id', $productionPlanningId)
            ->where('status', 1)
            ->pluck('model_stage_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->mapWithKeys(fn ($id) => [$id => true])
            ->all();

        if ($activeStageIdSet === []) {
            return null;
        }

        $previousCandidates = ModelStage::query()
            ->where('production_model_id', (int) $current->production_model_id)
            ->where('stage_sequence', '<', (int) $current->stage_sequence)
            ->orderByDesc('stage_sequence')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        foreach ($previousCandidates as $candidateId) {
            if (! isset($activeStageIdSet[$candidateId])) {
                continue;
            }

            $hasGeneratedChecks = WipLabelStageCheck::query()
                ->where('wip_label_id', $wipLabelId)
                ->where('model_stage_id', $candidateId)
                ->exists();

            if ($hasGeneratedChecks) {
                return $candidateId;
            }
        }

        return null;
    }

    /**
     * Earliest prior active stage (lowest stage_sequence) where this label still has
     * incomplete required station checks. Inactive stages and stages with no
     * generated checks are skipped.
     *
     * @return array{model_stage_id: int, stage_name: string}|null
     */
    public function resolveEarliestIncompleteActiveModelStageForLabel(
        int $productionPlanningId,
        int $wipLabelId,
        int $currentModelStageId
    ): ?array {
        if ($productionPlanningId <= 0 || $wipLabelId <= 0 || $currentModelStageId <= 0) {
            return null;
        }

        $current = ModelStage::query()
            ->select(['id', 'production_model_id', 'stage_sequence'])
            ->find($currentModelStageId);
        if (! $current) {
            return null;
        }

        $activeStageIdSet = ProductionPlanningStage::query()
            ->where('production_planning_id', $productionPlanningId)
            ->where('status', 1)
            ->pluck('model_stage_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->mapWithKeys(fn ($id) => [$id => true])
            ->all();

        if ($activeStageIdSet === []) {
            return null;
        }

        $previousCandidates = ModelStage::query()
            ->with(['stage:id,name'])
            ->where('production_model_id', (int) $current->production_model_id)
            ->where('stage_sequence', '<', (int) $current->stage_sequence)
            ->orderBy('stage_sequence')
            ->get();

        foreach ($previousCandidates as $candidate) {
            $candidateId = (int) $candidate->id;
            if (! isset($activeStageIdSet[$candidateId])) {
                continue;
            }

            $hasGeneratedChecks = WipLabelStageCheck::query()
                ->where('wip_label_id', $wipLabelId)
                ->where('model_stage_id', $candidateId)
                ->exists();

            if (! $hasGeneratedChecks) {
                continue;
            }

            if ($this->areAllRequiredWipStageChecksPassedForLabel(
                $productionPlanningId,
                $wipLabelId,
                $candidateId
            )) {
                continue;
            }

            $stageName = trim((string) ($candidate->stage?->name ?? ''));
            if ($stageName === '') {
                $stageName = 'Stage ' . (int) $candidate->stage_sequence;
            }

            return [
                'model_stage_id' => $candidateId,
                'stage_name' => $stageName,
            ];
        }

        return null;
    }

    /**
     * Previous model_stage row for the same production model (by stage_sequence), or null if this is the first stage.
     */
    public function resolvePreviousModelStageId(int $currentModelStageId): ?int
    {
        if ($currentModelStageId <= 0) {
            return null;
        }

        $current = ModelStage::query()
            ->select(['id', 'production_model_id', 'stage_sequence'])
            ->find($currentModelStageId);

        if (! $current) {
            return null;
        }

        $previousId = ModelStage::query()
            ->where('production_model_id', $current->production_model_id)
            ->where('stage_sequence', '<', (int) $current->stage_sequence)
            ->orderByDesc('stage_sequence')
            ->value('id');

        return $previousId ? (int) $previousId : null;
    }

    /**
     * Check types created by {@see buildPrimaryScanRowsFromConfiguredScanTypes} and legacy WIP scan rows.
     *
     * @return list<string>
     */
    public static function primaryScanCheckTypes(): array
    {
        return [
            'wip_scan',
            'wip_generate',
            WipLabelStageCheck::CHECK_TYPE_PREVIOUS_LABEL_SCAN,
        ];
    }

    /**
     * True when every generated primary scan row (wip_scan, wip_generate, previous_label_scan) for this
     * label at the stage is pass-equivalent. Uses actual reference_key values (e.g. prev_label:…), not
     * the synthetic keys from {@see WipLabelStageCheckTypeResolver::referenceKeyForModelStageId}.
     */
    public function arePrimaryScanChecksPassedForLabel(int $wipLabelId, int $modelStageId): bool
    {
        $checks = WipLabelStageCheck::query()
            ->where('wip_label_id', $wipLabelId)
            ->where('model_stage_id', $modelStageId)
            ->whereIn('check_type', self::primaryScanCheckTypes())
            ->get();

        if ($checks->isNotEmpty()) {
            return $checks->every(
                fn (WipLabelStageCheck $row) => WipLabelStageCheck::isPassEquivalent((int) $row->status)
            );
        }

        return $this->wipLabelStageCheckTypeResolver->resolveForModelStageId($modelStageId) === null;
    }

    /**
     * True when every required station check for the planning stage exists and is in a pass-equivalent
     * state for the label (status 2 = passed, status 4 = bypass).
     */
    public function areAllRequiredWipStageChecksPassedForLabel(
        int $productionPlanningId,
        int $wipLabelId,
        int $modelStageId
    ): bool {
        $isActivePlanningStage = ProductionPlanningStage::query()
            ->where('production_planning_id', $productionPlanningId)
            ->where('model_stage_id', $modelStageId)
            ->where('status', 1)
            ->exists();

        // Skip previous-stage validation entirely for inactive/paused/completed stages.
        if (! $isActivePlanningStage) {
            return true;
        }

        $generatedChecks = WipLabelStageCheck::query()
            ->where('wip_label_id', $wipLabelId)
            ->where('model_stage_id', $modelStageId)
            ->get()
            ->keyBy(fn (WipLabelStageCheck $row) => $this->requiredCheckIdentifier(
                (string) $row->check_type,
                (string) ($row->reference_key ?? ''),
                $row->part_id !== null ? (int) $row->part_id : null,
                (int) ($row->wip_label_id ?? 0),
                (int) ($row->model_stage_id ?? 0)
            ));

        // If the stage has no generated station rows for this label, do not block.
        if ($generatedChecks->isEmpty()) {
            return true;
        }

        // Block immediately when any generated station is still pending.
        if ($generatedChecks->contains(fn (WipLabelStageCheck $row) => (int) $row->status === 0)) {
            return false;
        }

        // Previous stage can proceed only when generated stations are pass-equivalent.
        if ($generatedChecks->contains(fn (WipLabelStageCheck $row) => ! in_array((int) $row->status, [2, 4], true))) {
            return false;
        }

        $stageTraceMaps = ProductionPlanningTraceMap::query()
            ->where('production_planning_id', $productionPlanningId)
            ->where('model_stage_id', $modelStageId)
            ->orderBy('id')
            ->get();

        $resolvedWipCheckType = $this->wipLabelStageCheckTypeResolver->resolveForModelStageId($modelStageId);
        $resolvedWipReferenceKey = $this->wipLabelStageCheckTypeResolver->referenceKeyForModelStageId($modelStageId);

        $requiredKeys = [];

        if ($resolvedWipCheckType && $resolvedWipReferenceKey) {
            $requiredKeys[$resolvedWipCheckType . ':' . $resolvedWipReferenceKey] = [
                'check_type' => $resolvedWipCheckType,
                'reference_key' => $resolvedWipReferenceKey,
            ];
        }

        foreach ($stageTraceMaps->where('check_type', 'part') as $traceMap) {
            $partId = (int) ($traceMap->part_id ?? 0);
            if ($partId <= 0) {
                continue;
            }
            $requiredKeys['part:' . $partId] = [
                'check_type' => 'part',
                'reference_key' => null,
                'part_id' => $partId,
            ];
        }

        foreach ($stageTraceMaps as $traceMap) {
            if (strtolower((string) ($traceMap->stage_validation_type ?? '')) !== 'mqtt') {
                continue;
            }
            if (! in_array((string) $traceMap->check_type, ['mqtt', 'rule'], true)) {
                continue;
            }

            $decoded = $traceMap->rules_json;
            if (is_string($decoded)) {
                $decoded = json_decode($decoded, true);
            }
            $rules = is_array($decoded) ? ($decoded['rules'] ?? []) : [];

            foreach ($rules as $rule) {
                $ruleId = (int) ($rule['id'] ?? 0);
                $referenceKey = 'mqtt:' . ($ruleId > 0 ? $ruleId : (int) $traceMap->id);
                $requiredKeys['mqtt:' . $referenceKey] = [
                    'check_type' => 'mqtt',
                    'reference_key' => $referenceKey,
                ];
            }
        }

        if ($stageTraceMaps->contains(fn ($traceMap) => $this->isPrintingEnabled($traceMap->stage_label_option))) {
            foreach (WipPrintStageCheckKeys::expectedPrintReferenceKeys($modelStageId, $stageTraceMaps) as $printKey) {
                $requiredKeys['print:' . $printKey] = [
                    'check_type' => 'print',
                    'reference_key' => $printKey,
                ];
            }
        }

        if ($requiredKeys === []) {
            return true;
        }

        $validatedGeneratedCount = 0;
        foreach ($requiredKeys as $pair) {
            $key = $this->requiredCheckIdentifier(
                (string) $pair['check_type'],
                (string) ($pair['reference_key'] ?? ''),
                isset($pair['part_id']) ? (int) $pair['part_id'] : null,
                $wipLabelId,
                $modelStageId
            );

            // Validate only stations that were actually generated for this label.
            if (! $generatedChecks->has($key)) {
                continue;
            }

            $validatedGeneratedCount++;
            $row = $generatedChecks->get($key);
            $status = (int) ($row?->status ?? 0);

            if (! in_array($status, [2, 4], true)) {
                return false;
            }
        }

        // Active stage with generated stations but none matching required keys should not block.
        if ($validatedGeneratedCount === 0) {
            return true;
        }

        return true;
    }

    private function requiredCheckIdentifier(
        string $checkType,
        string $referenceKey,
        ?int $partId = null,
        int $wipLabelId = 0,
        int $modelStageId = 0
    ): string
    {
        if ($checkType === 'part') {
            return implode(':', [
                'part',
                $wipLabelId,
                $modelStageId,
                (int) ($partId ?? 0),
            ]);
        }

        return $checkType . ':' . $referenceKey;
    }

    private function hasSuccessfulStagePassScan(int $productionPlanningId, int $wipLabelId, int $modelStageId): bool
    {
        return WipLabelScanLog::query()
            ->where('wip_label_id', $wipLabelId)
            ->where('production_planning_id', $productionPlanningId)
            ->where('model_stage_id', $modelStageId)
            ->where('scan_type', 'stage_pass')
            ->where('result', 'pass')
            ->exists();
    }

    private function isPlanningStageMarkedCompleted(int $productionPlanningId, int $modelStageId): bool
    {
        $row = ProductionPlanningStage::query()
            ->where('production_planning_id', $productionPlanningId)
            ->where('model_stage_id', $modelStageId)
            ->first();

        return $row !== null && (int) $row->status === 2;
    }

    private function isPrintingEnabled(?string $labelOption): bool
    {
        $value = strtolower(trim((string) $labelOption));
        if ($value === '') {
            return false;
        }

        return !in_array($value, ['na', 'none', 'no', 'no_print', 'without_printing'], true);
    }

    private function definitionsForPrimaryScanChecks(
        object $stageMap,
        int $wipLabelId,
        string $wipCode,
        int $productionPlanningId,
        int $status,
        \Illuminate\Support\Carbon $now,
        ?int $userId,
        ?Collection $preloadedScanTypeConfigs = null,
        bool $preloadedHasWipStage = false,
        ?array $preloadedWipPrintingMasterIds = null
    ): array {
        $modelStageId = (int) $stageMap->model_stage_id;
        $stageId = (int) $stageMap->stage_id;
        $isWip = (bool) ($stageMap->is_wip_stage ?? false);

        $configs = $preloadedScanTypeConfigs
            ?? ModelStageScanType::query()
                ->where('model_stage_id', $modelStageId)
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get();

        if ($configs->isNotEmpty()) {
            $onlyNoScan = $configs->every(fn ($c) => $c->scan_kind === ModelStageScanType::KIND_NO_SCAN);
            if (! $onlyNoScan) {
                $stageMap = $this->ensureProductionModelIdOnStageMap($stageMap, $modelStageId);

                return $this->buildPrimaryScanRowsFromConfiguredScanTypes(
                    $configs,
                    $stageMap,
                    $wipLabelId,
                    $wipCode,
                    $productionPlanningId,
                    $status,
                    $now,
                    $userId,
                    $preloadedHasWipStage,
                    $preloadedWipPrintingMasterIds
                );
            }
            if ($onlyNoScan && ! $isWip) {
                return [];
            }
        }

        if ($isWip) {
            $resolved = $this->resolveCheckTypeFromSnapshot(
                (string) ($stageMap->scan_type ?? ''),
                true
            );
            if (! $resolved) {
                return [];
            }

            return [[
                'production_planning_id' => $productionPlanningId,
                'wip_label_id' => $wipLabelId,
                'model_stage_id' => $modelStageId,
                'stage_id' => $stageId,
                'trace_map_id' => null,
                'printing_master_id' => null,
                'source_model_stage_id' => null,
                'check_type' => $resolved,
                'reference_key' => $resolved . ':' . $modelStageId,
                'parameter_key' => null,
                'status' => $status,
                'actual_value' => $status === 2 ? $wipCode : null,
                'validated_by' => $status === 2 ? $userId : null,
                'validated_at' => $status === 2 ? $now : null,
                'created_at' => $now,
                'updated_at' => $now,
            ]];
        }

        if ($configs->isEmpty()) {
            $resolved = $this->resolveCheckTypeFromSnapshot(
                (string) ($stageMap->scan_type ?? ''),
                false
            );
            if (! $resolved) {
                return [];
            }

            return [[
                'production_planning_id' => $productionPlanningId,
                'wip_label_id' => $wipLabelId,
                'model_stage_id' => $modelStageId,
                'stage_id' => $stageId,
                'trace_map_id' => null,
                'printing_master_id' => null,
                'source_model_stage_id' => null,
                'check_type' => $resolved,
                'reference_key' => $resolved . ':' . $modelStageId,
                'parameter_key' => null,
                'status' => $status,
                'actual_value' => $status === 2 ? $wipCode : null,
                'validated_by' => $status === 2 ? $userId : null,
                'validated_at' => $status === 2 ? $now : null,
                'created_at' => $now,
                'updated_at' => $now,
            ]];
        }

        return [];
    }

    private function ensureProductionModelIdOnStageMap(object $stageMap, int $modelStageId): object
    {
        $pmId = (int) ($stageMap->production_model_id ?? 0);
        if ($pmId > 0) {
            return $stageMap;
        }

        $stage = ModelStage::withoutGlobalScopes()
            ->select(['production_model_id'])
            ->find($modelStageId);

        $merged = (array) $stageMap;
        $merged['production_model_id'] = (int) ($stage?->production_model_id ?? 0);

        return (object) $merged;
    }

    /**
     * Metadata for operator checklist before a WIP label is selected (station-checks API).
     *
     * @return Collection<int, object{check_type: string, reference_key: string, printing_master_id: ?int, source_model_stage_id: ?int}>
     */
    public function configuredPrimaryScanDescriptorsForStage(int $modelStageId, int $productionModelId): Collection
    {
        $configs = ModelStageScanType::query()
            ->where('model_stage_id', $modelStageId)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        if ($configs->isEmpty()) {
            return collect();
        }

        $onlyNoScan = $configs->isNotEmpty()
            && $configs->every(fn ($c) => $c->scan_kind === ModelStageScanType::KIND_NO_SCAN);
        if ($onlyNoScan) {
            return collect();
        }

        $fakeStageMap = (object) [
            'model_stage_id' => $modelStageId,
            'stage_id' => 0,
            'production_model_id' => $productionModelId,
        ];

        $rows = $this->buildPrimaryScanRowsFromConfiguredScanTypes(
            $configs,
            $fakeStageMap,
            0,
            '',
            0,
            0,
            now(),
            null
        );

        return collect($rows)->map(fn (array $r) => (object) [
            'check_type' => $r['check_type'],
            'reference_key' => $r['reference_key'],
            'printing_master_id' => $r['printing_master_id'] ?? null,
            'source_model_stage_id' => $r['source_model_stage_id'] ?? null,
        ]);
    }

    /**
     * @param  Collection<int, ModelStageScanType>  $configs
     * @return list<array<string, mixed>>
     */
    private function buildPrimaryScanRowsFromConfiguredScanTypes(
        Collection $configs,
        object $stageMap,
        int $wipLabelId,
        string $wipCode,
        int $productionPlanningId,
        int $status,
        \Illuminate\Support\Carbon $now,
        ?int $userId,
        bool $preloadedHasWipStage = false,
        ?array $preloadedWipPrintingMasterIds = null
    ): array {
        $modelStageId = (int) $stageMap->model_stage_id;
        $stageId = (int) $stageMap->stage_id;
        $productionModelId = (int) ($stageMap->production_model_id ?? 0);

        $hasWipStage = $preloadedHasWipStage;
        $wipPmIds = $preloadedWipPrintingMasterIds;
        if ($wipPmIds === null) {
            $wipStage = $this->resolveWipStageForProductionModel($productionModelId);
            $hasWipStage = $wipStage !== null;
            $wipPmIds = $this->resolveWipPrintingMasterIds($wipStage);
        } else {
            $wipPmIds = is_array($wipPmIds) ? $wipPmIds : [];
        }

        $priorRows = [];
        $includeWipScan = false;

        foreach ($configs as $c) {
            if ($c->scan_kind === ModelStageScanType::KIND_NO_SCAN) {
                continue;
            }
            if ($c->scan_kind !== ModelStageScanType::KIND_PREVIOUS_STAGE_LABEL) {
                continue;
            }
            $pm = (int) ($c->printing_master_id ?? 0);
            $src = (int) ($c->source_model_stage_id ?? 0);
            if ($pm <= 0 || $src <= 0) {
                continue;
            }
            $stationKind = $this->classifyConfiguredLabelScanStationKind($c, $hasWipStage, $wipPmIds);
            if ($stationKind === 'wip_scan') {
                $includeWipScan = true;

                continue;
            }
            $ref = 'prev_label:'.$modelStageId.':'.$src.':'.$pm.':'.(int) $c->sort_order;
            $priorRows[] = [
                'production_planning_id' => $productionPlanningId,
                'wip_label_id' => $wipLabelId,
                'model_stage_id' => $modelStageId,
                'stage_id' => $stageId,
                'trace_map_id' => null,
                'printing_master_id' => $pm,
                'source_model_stage_id' => $src,
                'check_type' => WipLabelStageCheck::CHECK_TYPE_PREVIOUS_LABEL_SCAN,
                'reference_key' => $ref,
                'parameter_key' => null,
                'status' => 0,
                'actual_value' => null,
                'validated_by' => null,
                'validated_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        $rows = [];
        if ($includeWipScan) {
            $rows[] = [
                'production_planning_id' => $productionPlanningId,
                'wip_label_id' => $wipLabelId,
                'model_stage_id' => $modelStageId,
                'stage_id' => $stageId,
                'trace_map_id' => null,
                'printing_master_id' => null,
                'source_model_stage_id' => null,
                'check_type' => 'wip_scan',
                'reference_key' => 'wip_scan:'.$modelStageId,
                'parameter_key' => null,
                'status' => $status,
                'actual_value' => $status === 2 ? $wipCode : null,
                'validated_by' => $status === 2 ? $userId : null,
                'validated_at' => $status === 2 ? $now : null,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        foreach ($priorRows as $pr) {
            $rows[] = $pr;
        }

        return $rows;
    }

    private function resolveWipStageForProductionModel(int $productionModelId): ?ModelStage
    {
        if ($productionModelId <= 0) {
            return null;
        }

        return ModelStage::withoutGlobalScopes()
            ->where('production_model_id', $productionModelId)
            ->where('is_wip_stage', true)
            ->whereNull('deleted_at')
            ->orderBy('stage_sequence')
            ->first();
    }

    /**
     * @return list<int>
     */
    private function resolveWipPrintingMasterIds(?ModelStage $wipStage): array
    {
        if (! $wipStage) {
            return [];
        }

        return ModelStagePrintConfig::query()
            ->where('model_stage_id', (int) $wipStage->id)
            ->pluck('printing_master_id')
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id > 0)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Configured scan row (model_stage_scan_types.scan_kind previous_stage_label) maps to either
     * a WIP station scan (printing master matches the WIP stage print config) or a prior non-WIP label scan.
     *
     * When the scan type's printing master is one of the WIP stage's printing masters, the default
     * WIP scan station already covers that label — do not emit a separate previous_label_scan row.
     * Source stage id is ignored for this decision so mis-pointed source_model_stage_id cannot duplicate work.
     *
     * @return 'wip_scan'|'previous_label_scan'
     */
    private function classifyConfiguredLabelScanStationKind(
        ModelStageScanType $c,
        bool $hasWipStage,
        array $wipPrintingMasterIds
    ): string {
        $pm = (int) ($c->printing_master_id ?? 0);
        if ($hasWipStage
            && $pm > 0
            && $wipPrintingMasterIds !== []
            && in_array($pm, $wipPrintingMasterIds, true)) {
            return 'wip_scan';
        }

        return WipLabelStageCheck::CHECK_TYPE_PREVIOUS_LABEL_SCAN;
    }

    private function resolveCheckTypeFromSnapshot(string $scanType, bool $isWipStage): ?string
    {
        $scanType = trim($scanType);

        if ($isWipStage && $scanType === 'no_scan') {
            return 'wip_generate';
        }

        if (! $isWipStage && $scanType === 'wip_scan') {
            return 'wip_scan';
        }

        if ($isWipStage && $scanType === 'previous_stage_label') {
            return 'wip_scan';
        }

        return null;
    }

    /**
     * Active stage model_stage_id lookup for a planning.
     *
     * @return array<int, true>
     */
    private function activePlanningModelStageIdSet(int $productionPlanningId): array
    {
        return ProductionPlanningStage::query()
            ->where('production_planning_id', $productionPlanningId)
            ->where('status', 1)
            ->pluck('model_stage_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->mapWithKeys(fn ($id) => [$id => true])
            ->all();
    }

}
