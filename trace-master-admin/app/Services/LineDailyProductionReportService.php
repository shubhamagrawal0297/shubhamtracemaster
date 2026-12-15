<?php

namespace App\Services;

use App\Models\Line;
use App\Models\ModelStagePrintConfig;
use App\Models\ProductionModel;
use App\Models\PrintingMaster;
use App\Models\ProductionPlanning;
use App\Models\ProductionPlanningTraceMap;
use App\Models\WipLabel;
use App\Models\WipLabelScanLog;
use App\Models\WipLabelStageCheck;
use App\Models\WipLabelStageCheckAttempt;
use App\Support\PrintStageReuseSupport;
use App\Support\WipPrintStageCheckKeys;
use Illuminate\Support\Collection;

class LineDailyProductionReportService
{
    public function getLinesWithActivePlanning(): array
    {
        $lines = Line::query()
            ->where('status', 1)
            ->orderBy('name')
            ->get(['id', 'name']);

        $models = ProductionModel::query()
            ->where('status', 1)
            ->orderBy('name')
            ->get(['id', 'name']);

        $defaultPlanning = ProductionPlanning::query()
            ->where('status', 1)
            ->whereHas('production_model', function ($q) {
                $q->whereNull('deleted_at');
            })
            ->orderByDesc('id')
            ->first(['id', 'line_id', 'production_model_id']);

        $lineRows = $lines->map(fn (Line $line) => [
            'line_id'   => (int) $line->id,
            'line_name' => $line->name,
        ])->values();

        $modelRows = $models->map(fn (ProductionModel $model) => [
            'id'   => (int) $model->id,
            'name' => $model->name,
        ])->values();

        $defaultLineId = $defaultPlanning
            ? (int) $defaultPlanning->line_id
            : ($lineRows->first()['line_id'] ?? null);

        $defaultModelId = $defaultPlanning
            ? (int) $defaultPlanning->production_model_id
            : ($modelRows->first()['id'] ?? null);

        return [
            'lines'                                   => $lineRows,
            'models'                                  => $modelRows,
            'default_selected_line_id'                => $defaultLineId,
            'default_selected_production_model_id'    => $defaultModelId,
            'default_selected_production_planning_id' => $defaultPlanning ? (int) $defaultPlanning->id : null,
        ];
    }

    public function getWipLabelsReport(int $lineId, int $productionPlanningId, array $filters): array
    {
        $limit = max(1, min(100, (int) ($filters['limit'] ?? 10)));
        $offset = max(0, (int) ($filters['offset'] ?? 0));
        $search = trim((string) ($filters['search'] ?? ''));
        $statusFilter = trim((string) ($filters['status'] ?? ''));
        $dateFilter = trim((string) ($filters['date'] ?? ''));

        $planning = ProductionPlanning::query()
            ->with(['line:id,name', 'production_model:id,name'])
            ->where('id', $productionPlanningId)
            ->where('line_id', $lineId)
            ->first();

        if (! $planning) {
            throw new \RuntimeException('No planning found for the selected line', 404);
        }

        $query = WipLabel::query()
            ->where('production_planning_id', $productionPlanningId);

        $this->applyWipLabelSearchFilter($query, $search);
        $this->applyWipLabelStatusFilter($query, $statusFilter);

        if ($dateFilter !== '') {
            $query->whereDate('created_at', $dateFilter);
        }

        $total = (clone $query)->count();

        $labels = $query
            ->orderByDesc('id')
            ->offset($offset)
            ->limit($limit)
            ->get();

        $labelIds = $labels->pluck('id')->all();
        $lastScanAt = WipLabelScanLog::query()
            ->whereIn('wip_label_id', $labelIds)
            ->selectRaw('wip_label_id, MAX(scanned_at) as last_scanned_at')
            ->groupBy('wip_label_id')
            ->pluck('last_scanned_at', 'wip_label_id');

        $rows = $labels->map(function (WipLabel $label) use ($planning, $lastScanAt) {
            return [
                'id' => (int) $label->id,
                'wip_code' => $label->wip_code,
                'model' => $planning->production_model?->name,
                'line' => $planning->line?->name,
                'started_at' => optional($label->created_at)->toDateTimeString(),
                'last_update' => $lastScanAt[$label->id] ?? optional($label->updated_at)->toDateTimeString(),
                'status' => (int) $label->status,
                'status_name' => $label->status_name,
            ];
        })->values();

        return [
            'line_id' => $lineId,
            'production_planning_id' => $productionPlanningId,
            'planning_label' => trim(
                (string) ($planning->production_model?->name ?? '') . ' - ' . (string) ($planning->line?->name ?? ''),
                ' -'
            ),
            'total' => $total,
            'limit' => $limit,
            'offset' => $offset,
            'rows' => $rows,
        ];
    }

    public function getWipLabelsReportByModel(int $lineId, int $modelId, array $filters): array
    {
        $limit = max(1, min(100, (int) ($filters['limit'] ?? 10)));
        $offset = max(0, (int) ($filters['offset'] ?? 0));
        $search = trim((string) ($filters['search'] ?? ''));
        $statusFilter = trim((string) ($filters['status'] ?? ''));
        $fromDate = trim((string) ($filters['from_date'] ?? ''));
        $toDate = trim((string) ($filters['to_date'] ?? ''));

        $plannings = ProductionPlanning::query()
            ->with(['line:id,name', 'production_model:id,name'])
            ->where('line_id', $lineId)
            ->where('production_model_id', $modelId)
            ->where(function ($q) {
                $this->applyReportablePlanningFilter($q);
            })
            ->orderByDesc('id')
            ->get();

        if ($plannings->isEmpty()) {
            throw new \RuntimeException('No planning found for the selected line and model', 404);
        }

        $latestPlanning = $plannings->first();
        $planningIds = $plannings->pluck('id')->all();
        $planningById = $plannings->keyBy('id');

        $modelName = $latestPlanning->production_model?->name ?? '-';
        $lineName = $latestPlanning->line?->name ?? '-';

        $query = WipLabel::query()->whereIn('production_planning_id', $planningIds);

        $this->applyWipLabelSearchFilter($query, $search);
        $this->applyWipLabelStatusFilter($query, $statusFilter);

        if ($fromDate !== '') {
            $query->whereDate('created_at', '>=', $fromDate);
        }

        if ($toDate !== '') {
            $query->whereDate('created_at', '<=', $toDate);
        }

        $total = (clone $query)->count();

        $labels = $query
            ->orderByDesc('id')
            ->offset($offset)
            ->limit($limit)
            ->get();

        $labelIds = $labels->pluck('id')->all();
        $lastScanAt = WipLabelScanLog::query()
            ->whereIn('wip_label_id', $labelIds)
            ->selectRaw('wip_label_id, MAX(scanned_at) as last_scanned_at')
            ->groupBy('wip_label_id')
            ->pluck('last_scanned_at', 'wip_label_id');

        $rows = $labels->map(function (WipLabel $label) use ($planningById, $lastScanAt) {
            $planning = $planningById->get($label->production_planning_id);

            return [
                'id' => (int) $label->id,
                'wip_code' => $label->wip_code,
                'model' => $planning?->production_model?->name,
                'line' => $planning?->line?->name,
                'started_at' => optional($label->created_at)->toDateTimeString(),
                'last_update' => $lastScanAt[$label->id] ?? optional($label->updated_at)->toDateTimeString(),
                'status' => (int) $label->status,
                'status_name' => $label->status_name,
            ];
        })->values();

        return [
            'line_id' => $lineId,
            'production_model_id' => $modelId,
            'planning_label' => trim($modelName . ' - ' . $lineName, ' -'),
            'total' => $total,
            'limit' => $limit,
            'offset' => $offset,
            'rows' => $rows,
        ];
    }

    private function applyReportablePlanningFilter($query): void
    {
        $query->where(function ($q) {
            $q->whereIn('status', [1, 2])
                ->orWhere(function ($sub) {
                    $sub->whereIn('status', [0, 3])
                        ->whereHas('wipLabels');
                });
        });
    }

    private function applyWipLabelSearchFilter($query, string $search): void
    {
        if ($search === '') {
            return;
        }

        $query->where(function ($sub) use ($search) {
            $sub->where('wip_code', 'like', '%' . $search . '%')
                ->orWhere('id', (int) $search);
        });
    }

    private function applyWipLabelStatusFilter($query, string $statusFilter): void
    {
        if ($statusFilter === '' || strtolower($statusFilter) === 'all') {
            return;
        }

        if (is_numeric($statusFilter)) {
            $query->where('status', (int) $statusFilter);

            return;
        }

        $statusMap = [
            'active' => 1,
            'used' => 2,
            'cancelled' => 3,
        ];
        $normalized = strtolower($statusFilter);
        if (isset($statusMap[$normalized])) {
            $query->where('status', $statusMap[$normalized]);
        }
    }

    /**
     * Stage-wise scanning history for a single WIP label.
     *
     * Source of the per-stage rows is the append-only `wip_label_stage_check_attempts` table —
     * each row in `stations` is one **attempt** (passed/failed/skipped), ordered chronologically
     * within the stage so retries and failures stay visible.
     *
     * Stage-level (`stage_status`) and label-level (`overall_status`) state still come from
     * `wip_label_stage_checks`, the canonical "current state" table — attempts include
     * intermediate failures that were later retried, which would otherwise pollute the rollup.
     */
    public function getWipLabelHistory(int $wipLabelId): array
    {
        $wipLabel = WipLabel::query()
            ->with(['production_planning.line:id,name', 'production_planning.production_model:id,name'])
            ->find($wipLabelId);
        if (! $wipLabel) {
            throw new \RuntimeException('WIP label not found', 404);
        }

        $checks = WipLabelStageCheck::query()
            ->where('wip_label_id', $wipLabelId)
            ->get();

        $attempts = WipLabelStageCheckAttempt::query()
            ->where('wip_label_id', $wipLabelId)
            ->orderBy('model_stage_id')
            ->orderBy('attempted_at')
            ->orderBy('id')
            ->get();

        $modelStageIds = $checks->pluck('model_stage_id')
            ->merge($attempts->pluck('model_stage_id'))
            ->filter()
            ->unique()
            ->values();

        $stageMeta = $this->resolveStageMeta(
            (int) $wipLabel->production_planning_id,
            $modelStageIds
        );

        $checksByStage = $checks->groupBy(fn (WipLabelStageCheck $c) => (int) $c->model_stage_id);
        $attemptsByStage = $attempts->groupBy(fn (WipLabelStageCheckAttempt $a) => (int) $a->model_stage_id);

        $attemptLabelContext = $this->buildAttemptLabelContext(
            (int) $wipLabel->production_planning_id,
            $modelStageIds,
            $attempts
        );

        $stages = $modelStageIds
            ->map(function (int $modelStageId) use ($checksByStage, $attemptsByStage, $stageMeta, $attemptLabelContext) {
                $stageAttempts = $attemptsByStage->get($modelStageId, collect());
                $stageChecks = $checksByStage->get($modelStageId, collect());

                $stations = $stageAttempts
                    ->sortBy(function (WipLabelStageCheckAttempt $attempt) {
                        return [
                            optional($attempt->attempted_at)->timestamp ?? 0,
                            (int) $attempt->id,
                        ];
                    })
                    ->values()
                    ->map(function (WipLabelStageCheckAttempt $attempt, int $index) use ($attemptLabelContext) {
                        $resultBadge = $this->attemptResultBadge((string) $attempt->result);
                        return [
                            'id' => (int) $attempt->id,
                            'attempt_no' => (int) $attempt->attempt_no,
                            'station_name' => $this->stationNameForAttempt($attempt, $attemptLabelContext),
                            'check_type' => (string) $attempt->check_type,
                            'reference_key' => (string) ($attempt->reference_key ?? ''),
                            'sequence' => $index + 1,
                            'status' => $this->attemptStatusName((string) $attempt->result),
                            'result' => $resultBadge,
                            'scanned_value' => $attempt->actual_value,
                            'actual_value' => $attempt->actual_value,
                            'remarks' => $attempt->failure_reason,
                            // [Kiran-Designx | 2026-07-23] Explicit alias for WIP Label Scanning History Reason column
                            'failure_reason' => $attempt->failure_reason,
                            'completed_at' => optional($attempt->attempted_at)->toDateTimeString(),
                            'attempted_by' => $attempt->attempted_by !== null ? (int) $attempt->attempted_by : null,
                        ];
                    });

                $stageStatus = $this->deriveStageStatusFromCheckRows($stageChecks);
                $meta = $stageMeta[$modelStageId] ?? [];

                return [
                    'model_stage_id' => $modelStageId,
                    'stage_name' => $meta['stage_name'] ?? ('Stage ' . $modelStageId),
                    'sequence' => $meta['stage_sequence'] ?? 999999,
                    'stage_status' => $stageStatus,
                    'stations' => $stations,
                ];
            })
            ->sortBy('sequence')
            ->values();

        $overallStatus = $this->deriveOverallStatusFromStages($stages);

        return [
            'wip_label_id' => (int) $wipLabel->id,
            'wip_code' => $wipLabel->wip_code,
            'model_name' => $wipLabel->production_planning?->production_model?->name,
            'line_name' => $wipLabel->production_planning?->line?->name,
            'overall_status' => $overallStatus,
            'stages' => $stages,
        ];
    }

    private function resolveStageMeta(int $productionPlanningId, Collection $modelStageIds): array
    {
        if ($modelStageIds->isEmpty()) {
            return [];
        }

        return ProductionPlanningTraceMap::query()
            ->where('production_planning_id', $productionPlanningId)
            ->whereIn('model_stage_id', $modelStageIds->all())
            ->orderBy('id')
            ->get()
            ->groupBy('model_stage_id')
            ->mapWithKeys(function (Collection $rows, $modelStageId) {
                $first = $rows->first();
                $stageName = trim((string) ($first?->stage_name ?? ''));
                return [
                    (int) $modelStageId => [
                        'stage_name' => $stageName !== '' ? $stageName : ('Stage ' . (int) $modelStageId),
                        'stage_sequence' => (int) ($first?->stage_sequence ?? 999999),
                    ],
                ];
            })
            ->all();
    }

    private function stationNameFromCheckType(string $checkType): string
    {
        return match (strtolower($checkType)) {
            'wip_generate' => 'WIP GENERATE',
            'wip_scan' => 'WIP SCAN',
            WipLabelStageCheck::CHECK_TYPE_PREVIOUS_LABEL_SCAN => 'LABEL SCAN',
            'part' => 'PART SCAN',
            'mqtt' => 'MACHINE INPUT',
            'print' => 'PRINT LABEL',
            default => strtoupper(str_replace('_', ' ', $checkType)),
        };
    }

    /**
     * Trace-map + printing-master context for human-readable attempt station names.
     *
     * @return array{
     *     stage_names: array<int, string>,
     *     part_by_ref: array<string, string>,
     *     print_by_ref: array<string, array<string, mixed>>,
     *     pm_names: Collection<int, string|null>
     * }
     */
    private function buildAttemptLabelContext(
        int $productionPlanningId,
        Collection $modelStageIds,
        Collection $attempts
    ): array {
        if ($modelStageIds->isEmpty()) {
            return [
                'stage_names' => [],
                'part_by_ref' => [],
                'print_by_ref' => [],
                'pm_names' => collect(),
            ];
        }

        $traceMaps = ProductionPlanningTraceMap::query()
            ->where('production_planning_id', $productionPlanningId)
            ->whereIn('model_stage_id', $modelStageIds->all())
            ->orderBy('id')
            ->get();

        $stageNames = [];
        foreach ($traceMaps as $traceMap) {
            $id = (int) $traceMap->model_stage_id;
            $name = trim((string) ($traceMap->stage_name ?? ''));
            if ($name !== '') {
                $stageNames[$id] = $name;
            }
        }

        $partByRef = [];
        foreach ($traceMaps->where('check_type', 'part') as $partTraceMap) {
            $partId = (int) ($partTraceMap->part_id ?? 0);
            if ($partId <= 0) {
                continue;
            }
            $ref = 'part:' . $partId;
            $label = trim((string) ($partTraceMap->part_category_name ?? ''));
            if ($label === '') {
                $label = trim((string) ($partTraceMap->part_name ?? ''));
            }
            if ($label !== '') {
                $partByRef[$ref] = $label;
            }
        }

        $printByRef = [];
        foreach ($modelStageIds as $modelStageId) {
            $stageMaps = $traceMaps->where('model_stage_id', (int) $modelStageId);
            foreach (WipPrintStageCheckKeys::expectedPrintStations((int) $modelStageId, $stageMaps) as $station) {
                $ref = (string) ($station['reference_key'] ?? '');
                if ($ref === '') {
                    continue;
                }
                $printByRef[(int) $modelStageId . '|' . $ref] = $station;
            }
        }

        $pmIds = $attempts->pluck('printing_master_id')
            ->merge(collect($printByRef)->pluck('printing_master_id'))
            ->merge(collect($printByRef)->pluck('source_printing_master_id'));

        return [
            'stage_names' => $stageNames,
            'part_by_ref' => $partByRef,
            'print_by_ref' => $printByRef,
            'pm_names' => PrintingMaster::namesKeyedById($pmIds),
        ];
    }

    /**
     * @param  array{
     *     stage_names: array<int, string>,
     *     part_by_ref: array<string, string>,
     *     print_by_ref: array<string, array<string, mixed>>,
     *     pm_names: Collection<int, string|null>
     * }  $context
     */
    private function stationNameForAttempt(WipLabelStageCheckAttempt $attempt, array $context): string
    {
        $checkType = strtolower((string) $attempt->check_type);
        $ref = trim((string) ($attempt->reference_key ?? ''));

        if ($checkType === WipLabelStageCheck::CHECK_TYPE_PREVIOUS_LABEL_SCAN) {
            $pmName = $this->printingMasterNameFromContext(
                $context,
                $attempt->printing_master_id !== null ? (int) $attempt->printing_master_id : null
            );
            $srcId = 0;
            if ($ref !== '' && preg_match('/^prev_label:\d+:(\d+):/', $ref, $m)) {
                $srcId = (int) ($m[1] ?? 0);
            }
            $stageName = $srcId > 0
                ? ($context['stage_names'][$srcId] ?? ('Stage ' . $srcId))
                : null;

            return $this->stationLabelWithBracket(
                'LABEL SCAN',
                null,
                $this->joinBracketParts($pmName, $stageName)
            );
        }

        if ($checkType === 'part') {
            $partName = $ref !== '' ? ($context['part_by_ref'][$ref] ?? null) : null;

            return $this->stationLabelWithBracket('PART SCAN', $partName, null);
        }

        if ($checkType !== 'print') {
            return $this->stationNameFromCheckType((string) $attempt->check_type);
        }

        $payload = $attempt->payload_json;
        $isPrintComplete = is_array($payload)
            && (string) ($payload['action'] ?? '') === 'print_complete'
            && ($payload['is_reprint'] ?? null) === false;

        $modelStageId = (int) $attempt->model_stage_id;
        $printKey = $modelStageId . '|' . $ref;
        $station = $context['print_by_ref'][$printKey] ?? null;

        $printKind = $station !== null
            ? (string) ($station['print_kind'] ?? ModelStagePrintConfig::PRINT_KIND_NEW_LABEL)
            : ModelStagePrintConfig::PRINT_KIND_NEW_LABEL;

        $pmId = $station !== null && isset($station['printing_master_id'])
            ? (int) $station['printing_master_id']
            : ($attempt->printing_master_id !== null ? (int) $attempt->printing_master_id : 0);
        $pmName = $this->printingMasterNameFromContext($context, $pmId > 0 ? $pmId : null);

        if ($isPrintComplete) {
            return $this->stationLabelWithBracket('PRINT COMPLETE', null, $pmName);
        }

        if (PrintStageReuseSupport::isReusePrintKind($printKind)) {
            $sourceStageId = isset($station['source_model_stage_id'])
                ? (int) $station['source_model_stage_id']
                : 0;
            $sourceStageName = $sourceStageId > 0
                ? ($context['stage_names'][$sourceStageId] ?? ('Stage ' . $sourceStageId))
                : null;
            $base = $sourceStageName !== null && $sourceStageName !== ''
                ? 'REUSE FROM ' . strtoupper($sourceStageName)
                : 'REUSE PRIOR LABEL';

            return $this->stationLabelWithBracket($base, null, $pmName);
        }

        return $this->stationLabelWithBracket('NEW LABEL', null, $pmName);
    }

    /**
     * @param  Collection<int, string|null>  $pmNames
     */
    private function printingMasterNameFromContext(array $context, ?int $printingMasterId): ?string
    {
        if ($printingMasterId === null || $printingMasterId <= 0) {
            return null;
        }
        /** @var Collection<int, string|null> $pmNames */
        $pmNames = $context['pm_names'];
        $raw = $pmNames->get($printingMasterId);
        $name = is_string($raw) ? trim($raw) : '';

        return $name !== '' ? $name : null;
    }

    private function stationLabelWithBracket(string $base, ?string $partName, ?string $printingMasterName): string
    {
        $suffix = $this->formatStationBracketSuffix($partName, $printingMasterName);

        return $suffix !== '' ? $base . ' ' . $suffix : $base;
    }

    private function formatStationBracketSuffix(?string $partName, ?string $printingMasterName): string
    {
        $inner = $this->joinBracketParts($partName, $printingMasterName);
        if ($inner === null) {
            return '';
        }

        return '(' . $inner . ')';
    }

    private function joinBracketParts(?string $partName, ?string $printingMasterName): ?string
    {
        $part = trim((string) ($partName ?? ''));
        $pm = trim((string) ($printingMasterName ?? ''));
        if ($part === '' && $pm === '') {
            return null;
        }
        if ($part !== '' && $pm !== '') {
            return $part . ' - ' . $pm;
        }

        return $part !== '' ? $part : $pm;
    }

    /**
     * Status name shown on each attempt row in the modal:
     *   passed → 'completed', failed → 'failed', skipped → 'skipped', else 'pending'.
     */
    private function attemptStatusName(string $result): string
    {
        return match (strtolower($result)) {
            WipLabelStageCheckAttempt::RESULT_PASSED => 'completed',
            WipLabelStageCheckAttempt::RESULT_FAILED => 'failed',
            WipLabelStageCheckAttempt::RESULT_SKIPPED => 'skipped',
            default => 'pending',
        };
    }

    /**
     * Frontend badge value: passed → 'success', failed → 'failed', skipped → 'skipped'.
     * Kept as string for `historyBadgeClass()` on the report page.
     */
    private function attemptResultBadge(string $result): ?string
    {
        return match (strtolower($result)) {
            WipLabelStageCheckAttempt::RESULT_PASSED => 'success',
            WipLabelStageCheckAttempt::RESULT_FAILED => 'failed',
            WipLabelStageCheckAttempt::RESULT_SKIPPED => 'skipped',
            default => null,
        };
    }

    /**
     * Stage rollup from the canonical `wip_label_stage_checks` rows (final state per station).
     * Mirrors the previous string-based logic but consumes raw check rows directly.
     */
    private function deriveStageStatusFromCheckRows(Collection $checks): string
    {
        if ($checks->isEmpty()) {
            return 'pending';
        }

        $statuses = $checks->map(fn (WipLabelStageCheck $c) => (int) $c->status);
        if ($statuses->contains(3)) {
            return 'failed';
        }
        if ($statuses->every(fn (int $s) => $s === 2)) {
            return 'completed';
        }
        if ($statuses->contains(1) || $statuses->contains(2)) {
            return 'in_progress';
        }
        return 'pending';
    }

    private function deriveOverallStatusFromStages(Collection $stages): string
    {
        $statuses = $stages->pluck('stage_status');
        if ($statuses->contains('failed')) {
            return 'failed';
        }
        if ($statuses->isNotEmpty() && $statuses->every(fn ($s) => $s === 'completed')) {
            return 'completed';
        }
        if ($statuses->contains('in_progress')) {
            return 'in_progress';
        }
        return 'pending';
    }
}
