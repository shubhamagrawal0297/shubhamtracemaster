<?php

namespace App\Services;

use App\Models\Brand;
use App\Models\ExternalMachineData;
use App\Models\Line;
use App\Models\PrintingMaster;
use App\Models\ProductionModel;
use App\Models\ProductionPlanning;
use App\Models\ProductionPlanningTraceMap;
use App\Models\WipLabel;
use App\Models\WipLabelStageCheck;
use App\Support\WipPrintStageCheckKeys;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class SerialNoReportService
{
    private const EXCLUDED_CHECK_TYPES = ['wip_scan', 'wip_generate', 'previous_label_scan'];

    public function getLinesWithActivePlanning(): array
    {
        $lines = Line::query()
            ->where('status', 1)
            ->orderBy('name')
            ->get(['id', 'name']);

        $brands = Brand::query()
            ->where('status', 1)
            ->orderBy('name')
            ->get(['id', 'name']);

        $models = ProductionModel::query()
            ->where('status', 1)
            ->orderBy('name')
            ->get(['id', 'name', 'brand_id']);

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

        $brandRows = $brands->map(fn (Brand $brand) => [
            'id'   => (int) $brand->id,
            'name' => $brand->name,
        ])->values();

        $modelRows = $models->map(fn (ProductionModel $model) => [
            'id'       => (int) $model->id,
            'name'     => $model->name,
            'brand_id' => (int) $model->brand_id,
        ])->values();

        $defaultLineId = $defaultPlanning
            ? (int) $defaultPlanning->line_id
            : ($lineRows->first()['line_id'] ?? null);

        $defaultModelId = $defaultPlanning
            ? (int) $defaultPlanning->production_model_id
            : ($modelRows->first()['id'] ?? null);

        return [
            'brands'                                  => $brandRows,
            'lines'                                   => $lineRows,
            'models'                                  => $modelRows,
            'default_selected_line_id'                => $defaultLineId,
            'default_selected_production_model_id'    => $defaultModelId,
            'default_selected_production_planning_id' => $defaultPlanning ? (int) $defaultPlanning->id : null,
        ];
    }

    // [Kiran-Designx | 2026-09-09] Multi-filter report: brand + multiple models + multiple lines
    public function getReportByFilters(array $filters): array
    {
        $brandId  = (int) ($filters['brand_id'] ?? 0);
        $lineIds  = array_values(array_unique(array_map('intval', $filters['line_ids'] ?? [])));
        $modelIds = array_values(array_unique(array_map('intval', $filters['production_model_ids'] ?? [])));
        $limit    = max(1, min(100, (int) ($filters['limit'] ?? 100)));
        $offset   = max(0, (int) ($filters['offset'] ?? 0));
        $search   = trim((string) ($filters['search'] ?? ''));
        $fromDate = trim((string) ($filters['from_date'] ?? ''));
        $toDate   = trim((string) ($filters['to_date'] ?? ''));

        $plannings = ProductionPlanning::query()
            ->with([
                'line:id,name',
                'production_model:id,name,brand_id',
                'production_model.brand:id,name',
            ])
            ->whereIn('line_id', $lineIds)
            ->whereIn('production_model_id', $modelIds)
            ->whereHas('production_model', function ($q) use ($brandId) {
                $q->where('brand_id', $brandId);
            })
            ->where(function ($q) {
                $this->applyReportablePlanningFilter($q);
            })
            ->orderByDesc('id')
            ->get();

        if ($plannings->isEmpty()) {
            throw new \RuntimeException('No planning found for the selected filters', 404);
        }

        $planningById = $plannings->keyBy('id');
        $planningIds  = $plannings->pluck('id')->all();
        $stages       = $this->buildStageSchema((int) $plannings->first()->id);

        $query = WipLabel::query()->whereIn('production_planning_id', $planningIds);

        $this->applySearchFilter($query, $search);

        if ($fromDate !== '') {
            $query->whereDate('created_at', '>=', $fromDate);
        }

        if ($toDate !== '') {
            $query->whereDate('created_at', '<=', $toDate);
        }

        $total  = (clone $query)->count();
        $labels = $query->orderByDesc('id')->offset($offset)->limit($limit)->get();

        if ($labels->isEmpty()) {
            return [
                'stages' => $stages,
                'total'  => $total,
                'limit'  => $limit,
                'offset' => $offset,
                'rows'   => [],
            ];
        }

        $labelIds      = $labels->pluck('id')->all();
        $stageModelIds = collect($stages)
            ->pluck('model_stage_id')
            ->filter(static fn ($id) => (int) $id > 0)
            ->all();

        $checks = WipLabelStageCheck::query()
            ->whereIn('wip_label_id', $labelIds)
            ->whereIn('model_stage_id', $stageModelIds)
            ->whereNotIn('check_type', self::EXCLUDED_CHECK_TYPES)
            ->get(['id', 'wip_label_id', 'model_stage_id', 'check_type', 'reference_key', 'actual_value', 'status']);

        $checkLookup = [];
        foreach ($checks as $check) {
            $wipId   = (int) $check->wip_label_id;
            $stageId = (int) $check->model_stage_id;
            $colKey  = $this->makeColumnKey($check->check_type, $check->reference_key);

            if (
                ! isset($checkLookup[$wipId][$stageId][$colKey])
                || WipLabelStageCheck::isPassEquivalent((int) $check->status)
            ) {
                $checkLookup[$wipId][$stageId][$colKey] = $check->actual_value;
            }
        }

        $planningStageCodes = collect($stages)
            ->pluck('stage_code')
            ->map(static fn ($code) => trim((string) $code))
            ->filter()
            ->unique()
            ->values()
            ->all();

        $externalLookup = $this->loadExternalMachineDataLookup(
            $labels->pluck('wip_code')->filter()->all(),
            $planningStageCodes
        );

        $rows = $labels->map(function (WipLabel $label) use ($planningById, $stages, $checkLookup, $externalLookup) {
            $planning   = $planningById->get((int) $label->production_planning_id);
            $wipId      = (int) $label->id;
            $planningId = (int) $label->production_planning_id;
            $stageData  = $this->buildRowStageData(
                $wipId,
                (string) $label->wip_code,
                $stages,
                $checkLookup,
                $externalLookup
            );

            return [
                'wip_label_id'           => $wipId,
                'wip_code'               => $label->wip_code,
                'sequence_no'            => (int) ($label->sequence_no ?? 0),
                'line_name'              => $planning?->line?->name ?? '-',
                'production_planning_id' => $planningId,
                'wip_generated_date'     => optional($label->created_at)->format('n/j/Y H:i:s'),
                'brand'                  => $planning?->production_model?->brand?->name ?? '-',
                'model'                  => $planning?->production_model?->name ?? '-',
                'stage_data'             => $stageData,
            ];
        })->values();

        return [
            'stages' => $stages,
            'total'  => $total,
            'limit'  => $limit,
            'offset' => $offset,
            'rows'   => $rows,
        ];
    }

    public function getReport(int $lineId, int $planningId, array $filters): array
    {
        $limit    = max(1, min(100, (int) ($filters['limit']  ?? 100)));
        $offset   = max(0, (int) ($filters['offset'] ?? 0));
        $search   = trim((string) ($filters['search']    ?? ''));
        $fromDate = trim((string) ($filters['from_date'] ?? ''));
        $toDate   = trim((string) ($filters['to_date']   ?? ''));

        $planning = ProductionPlanning::query()
            ->with([
                'line:id,name',
                'production_model:id,name,brand_id',
                'production_model.brand:id,name',
            ])
            ->where('id', $planningId)
            ->where('line_id', $lineId)
            ->where(function ($q) {
                $this->applyReportablePlanningFilter($q);
            })
            ->first();

        if (! $planning) {
            throw new \RuntimeException('No planning found for the selected line', 404);
        }

        $stages = $this->buildStageSchema($planningId);

        $query = WipLabel::query()->where('production_planning_id', $planningId);

        $this->applySearchFilter($query, $search);

        if ($fromDate !== '') {
            $query->whereDate('created_at', '>=', $fromDate);
        }

        if ($toDate !== '') {
            $query->whereDate('created_at', '<=', $toDate);
        }

        $total  = (clone $query)->count();
        $labels = $query->orderByDesc('id')->offset($offset)->limit($limit)->get();

        $brandName = $planning->production_model?->brand?->name ?? '-';
        $modelName = $planning->production_model?->name ?? '-';
        $lineName  = $planning->line?->name ?? '-';

        if ($labels->isEmpty()) {
            return [
                'planning_label' => $this->planningLabel($planning),
                'stages'         => $stages,
                'total'          => $total,
                'limit'          => $limit,
                'offset'         => $offset,
                'rows'           => [],
            ];
        }

        $labelIds     = $labels->pluck('id')->all();
        $stageModelIds = collect($stages)
            ->pluck('model_stage_id')
            ->filter(static fn ($id) => (int) $id > 0)
            ->all();

        $checks = WipLabelStageCheck::query()
            ->whereIn('wip_label_id', $labelIds)
            ->whereIn('model_stage_id', $stageModelIds)
            ->whereNotIn('check_type', self::EXCLUDED_CHECK_TYPES)
            ->get(['id', 'wip_label_id', 'model_stage_id', 'check_type', 'reference_key', 'actual_value', 'status']);

        // Build lookup: wip_label_id → model_stage_id → column_key → actual_value
        $checkLookup = [];
        foreach ($checks as $check) {
            $wipId   = (int) $check->wip_label_id;
            $stageId = (int) $check->model_stage_id;
            $colKey  = $this->makeColumnKey($check->check_type, $check->reference_key);

            // Prefer pass-equivalent status when duplicates exist
            if (
                ! isset($checkLookup[$wipId][$stageId][$colKey])
                || WipLabelStageCheck::isPassEquivalent((int) $check->status)
            ) {
                $checkLookup[$wipId][$stageId][$colKey] = $check->actual_value;
            }
        }

        $planningStageCodes = collect($stages)
            ->pluck('stage_code')
            ->map(static fn ($code) => trim((string) $code))
            ->filter()
            ->unique()
            ->values()
            ->all();

        $externalLookup = $this->loadExternalMachineDataLookup(
            $labels->pluck('wip_code')->filter()->all(),
            $planningStageCodes
        );

        $rows = $labels->map(function (WipLabel $label) use ($brandName, $modelName, $lineName, $planningId, $stages, $checkLookup, $externalLookup) {
            $wipId     = (int) $label->id;
            $stageData = $this->buildRowStageData(
                $wipId,
                (string) $label->wip_code,
                $stages,
                $checkLookup,
                $externalLookup
            );

            return [
                'wip_label_id'          => $wipId,
                'wip_code'              => $label->wip_code,
                'sequence_no'           => (int) ($label->sequence_no ?? 0),
                'line_name'             => $lineName,
                'production_planning_id' => $planningId,
                'wip_generated_date'    => optional($label->created_at)->format('n/j/Y H:i:s'),//include seconds
                'brand'                 => $brandName,
                'model'                 => $modelName,
                'stage_data'            => $stageData,
            ];
        })->values();

        return [
            'planning_label' => $this->planningLabel($planning),
            'stages'         => $stages,
            'total'          => $total,
            'limit'          => $limit,
            'offset'         => $offset,
            'rows'           => $rows,
        ];
    }

    public function getReportByModel(int $lineId, int $modelId, array $filters): array
    {
        $limit    = max(1, min(100, (int) ($filters['limit']  ?? 100)));
        $offset   = max(0, (int) ($filters['offset'] ?? 0));
        $search   = trim((string) ($filters['search']    ?? ''));
        $fromDate = trim((string) ($filters['from_date'] ?? ''));
        $toDate   = trim((string) ($filters['to_date']   ?? ''));

        // Active/completed plannings, plus inactive/paused plannings that have WIP labels
        $plannings = ProductionPlanning::query()
            ->with([
                'line:id,name',
                'production_model:id,name,brand_id',
                'production_model.brand:id,name',
            ])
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
        $planningIds    = $plannings->pluck('id')->all();

        // Build stage schema from the most recent planning's trace maps
        $stages = $this->buildStageSchema((int) $latestPlanning->id);

        $brandName = $latestPlanning->production_model?->brand?->name ?? '-';
        $modelName = $latestPlanning->production_model?->name ?? '-';
        $lineName  = $latestPlanning->line?->name ?? '-';

        // WIP labels across all matched plannings
        $query = WipLabel::query()->whereIn('production_planning_id', $planningIds);

        $this->applySearchFilter($query, $search);

        if ($fromDate !== '') {
            $query->whereDate('created_at', '>=', $fromDate);
        }

        if ($toDate !== '') {
            $query->whereDate('created_at', '<=', $toDate);
        }

        $total  = (clone $query)->count();
        $labels = $query->orderByDesc('id')->offset($offset)->limit($limit)->get();

        if ($labels->isEmpty()) {
            return [
                'report_label' => $modelName . ' — ' . $lineName,
                'stages'       => $stages,
                'total'        => $total,
                'limit'        => $limit,
                'offset'       => $offset,
                'rows'         => [],
            ];
        }

        $labelIds      = $labels->pluck('id')->all();
        $stageModelIds = collect($stages)
            ->pluck('model_stage_id')
            ->filter(static fn ($id) => (int) $id > 0)
            ->all();

        $checks = WipLabelStageCheck::query()
            ->whereIn('wip_label_id', $labelIds)
            ->whereIn('model_stage_id', $stageModelIds)
            ->whereNotIn('check_type', self::EXCLUDED_CHECK_TYPES)
            ->get(['id', 'wip_label_id', 'model_stage_id', 'check_type', 'reference_key', 'actual_value', 'status']);

        $checkLookup = [];
        foreach ($checks as $check) {
            $wipId   = (int) $check->wip_label_id;
            $stageId = (int) $check->model_stage_id;
            $colKey  = $this->makeColumnKey($check->check_type, $check->reference_key);

            if (
                ! isset($checkLookup[$wipId][$stageId][$colKey])
                || WipLabelStageCheck::isPassEquivalent((int) $check->status)
            ) {
                $checkLookup[$wipId][$stageId][$colKey] = $check->actual_value;
            }
        }

        $planningStageCodes = collect($stages)
            ->pluck('stage_code')
            ->map(static fn ($code) => trim((string) $code))
            ->filter()
            ->unique()
            ->values()
            ->all();

        $externalLookup = $this->loadExternalMachineDataLookup(
            $labels->pluck('wip_code')->filter()->all(),
            $planningStageCodes
        );

        $rows = $labels->map(function (WipLabel $label) use ($brandName, $modelName, $lineName, $stages, $checkLookup, $externalLookup) {
            $wipId      = (int) $label->id;
            $planningId = (int) $label->production_planning_id;
            $stageData  = $this->buildRowStageData(
                $wipId,
                (string) $label->wip_code,
                $stages,
                $checkLookup,
                $externalLookup
            );

            return [
                'wip_label_id'           => $wipId,
                'wip_code'               => $label->wip_code,
                'sequence_no'            => (int) ($label->sequence_no ?? 0),
                'line_name'              => $lineName,
                'production_planning_id' => $planningId,
                'wip_generated_date'     => optional($label->created_at)->format('n/j/Y H:i:s'),
                'brand'                  => $brandName,
                'model'                  => $modelName,
                'stage_data'             => $stageData,
            ];
        })->values();

        return [
            'report_label' => $modelName . ' — ' . $lineName,
            'stages'       => $stages,
            'total'        => $total,
            'limit'        => $limit,
            'offset'       => $offset,
            'rows'         => $rows,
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

    private function buildStageSchema(int $planningId): array
    {
        $traceMaps = ProductionPlanningTraceMap::query()
            ->where('production_planning_id', $planningId)
            ->orderBy('stage_sequence')
            ->orderBy('id')
            ->get();

        $pmIds = $traceMaps->pluck('printing_master_id')->filter()->unique();

        $pmNames = PrintingMaster::query()
            ->whereIn('id', $pmIds)
            ->get(['id', 'name'])
            ->pluck('name', 'id');

        $mqttColumns = $this->discoverMqttColumns($planningId, $traceMaps);

        $planningStageCodes = $traceMaps
            ->where('is_wip_stage', false)
            ->pluck('stage_code')
            ->map(static fn ($code) => trim((string) $code))
            ->filter()
            ->unique()
            ->values()
            ->all();

        $externalColumnsByStageCode = $this->discoverExternalMachineColumnsByStageCode($planningStageCodes);

        $stageGroups = $traceMaps
            ->where('is_wip_stage', false)
            ->groupBy('model_stage_id');

        $stages = [];

        foreach ($stageGroups as $modelStageId => $stageRows) {
            $firstRow  = $stageRows->first();
            $stageName = trim((string) ($firstRow->stage_name ?? ''));
            if ($stageName === '') {
                $stageName = 'Stage ' . $modelStageId;
            }
            $sequence  = (int) ($firstRow->stage_sequence ?? 999);
            $stageCode = trim((string) ($firstRow->stage_code ?? ''));

            $columns  = [];
            $seenKeys = [];

            // Part columns
            foreach ($stageRows->where('check_type', 'part') as $row) {
                $partId = (int) ($row->part_id ?? 0);
                if ($partId <= 0) {
                    continue;
                }

                $refKey = 'part:' . $partId;
                $colKey = $this->makeColumnKey('part', $refKey);
                if (isset($seenKeys[$colKey])) {
                    continue;
                }
                $seenKeys[$colKey] = true;

                $label = trim((string) ($row->part_name ?? ''));
                if ($label === '') {
                    $label = trim((string) ($row->part_category_name ?? ''));
                }
                if ($label === '') {
                    $label = 'Part ' . $partId;
                }

                $columns[] = [
                    'key'           => $colKey,
                    'label'         => $label,
                    'check_type'    => 'part',
                    'reference_key' => $refKey,
                ];
            }

            // Print columns via WipPrintStageCheckKeys
            $printStations = WipPrintStageCheckKeys::expectedPrintStations((int) $modelStageId, $stageRows);
            foreach ($printStations as $station) {
                $refKey = (string) $station['reference_key'];
                $colKey = $this->makeColumnKey('print', $refKey);
                if (isset($seenKeys[$colKey])) {
                    continue;
                }
                $seenKeys[$colKey] = true;

                $pmId  = $station['printing_master_id'];
                $label = $pmId ? ($pmNames[$pmId] ?? ('Label ' . $pmId)) : 'Print Label';

                $columns[] = [
                    'key'           => $colKey,
                    'label'         => $label,
                    'check_type'    => 'print',
                    'reference_key' => $refKey,
                ];
            }

            // MQTT columns discovered from actual check records
            foreach ($mqttColumns[(int) $modelStageId] ?? [] as $mqttCol) {
                $refKey = (string) $mqttCol['reference_key'];
                $colKey = $this->makeColumnKey('mqtt', $refKey);
                if (isset($seenKeys[$colKey])) {
                    continue;
                }
                $seenKeys[$colKey] = true;

                $columns[] = [
                    'key'           => $colKey,
                    'label'         => $mqttCol['label'],
                    'check_type'    => 'mqtt',
                    'reference_key' => $refKey,
                ];
            }

            // External machine data merged by stage_code when external_stage_name is absent
            foreach ($externalColumnsByStageCode[$stageCode] ?? [] as $externalCol) {
                $fieldKey = (string) $externalCol['field_key'];
                $colKey   = $this->makeColumnKey('external', 'code:' . $stageCode . ':' . $fieldKey);
                if (isset($seenKeys[$colKey])) {
                    continue;
                }
                $seenKeys[$colKey] = true;

                $columns[] = [
                    'key'              => $colKey,
                    'label'            => $externalCol['label'],
                    'check_type'       => 'external',
                    'reference_key'    => $fieldKey,
                    'external_by_code' => true,
                ];
            }

            if (! empty($columns)) {
                $stages[] = [
                    'model_stage_id' => (int) $modelStageId,
                    'stage_name'     => $stageName,
                    'stage_code'     => $stageCode,
                    'sequence'       => $sequence,
                    'columns'        => $columns,
                ];
            }
        }

        $stages = array_merge($stages, $this->buildExternalStageGroups($traceMaps));

        usort($stages, static fn ($a, $b) => $a['sequence'] <=> $b['sequence']);

        return $stages;
    }

    private function discoverMqttColumns(int $planningId, Collection $traceMaps): array
    {
        $nonWipStageIds = $traceMaps
            ->where('is_wip_stage', false)
            ->pluck('model_stage_id')
            ->unique()
            ->all();

        if (empty($nonWipStageIds)) {
            return [];
        }

        $mqttChecks = WipLabelStageCheck::query()
            ->where('production_planning_id', $planningId)
            ->whereIn('model_stage_id', $nonWipStageIds)
            ->where('check_type', 'mqtt')
            ->whereNotNull('reference_key')
            ->select(['model_stage_id', 'reference_key', 'parameter_key'])
            ->get();

        $result = [];
        $seen   = [];

        foreach ($mqttChecks as $check) {
            $stageId   = (int) $check->model_stage_id;
            $refKey    = (string) $check->reference_key;
            $uniqueKey = $stageId . '|' . $refKey;

            if (isset($seen[$uniqueKey])) {
                continue;
            }
            $seen[$uniqueKey] = true;

            $label = trim((string) ($check->parameter_key ?? ''));
            if ($label === '') {
                $label = ucwords(str_replace(['_', '-', ':'], ' ', $refKey));
            }

            $result[$stageId][] = [
                'reference_key' => $refKey,
                'label'         => $label,
            ];
        }

        return $result;
    }

    /**
     * Each unique external_stage_name becomes its own stage header (e.g. LQC Stage)
     * with machine_data JSON keys as sub-columns.
     *
     * @return list<array<string, mixed>>
     */
    private function buildExternalStageGroups(Collection $traceMaps): array
    {
        $externalStageNames = ExternalMachineData::query()
            ->whereNotNull('external_stage_name')
            ->where('external_stage_name', '!=', '')
            ->distinct()
            ->orderBy('external_stage_name')
            ->pluck('external_stage_name')
            ->map(static fn ($name) => trim((string) $name))
            ->filter()
            ->values()
            ->all();

        if ($externalStageNames === []) {
            return [];
        }

        $maxSequence = (int) ($traceMaps
            ->where('is_wip_stage', false)
            ->max('stage_sequence') ?? 0);

        $stages      = [];
        $syntheticId = -1;

        foreach ($externalStageNames as $externalStageName) {
            $sample = ExternalMachineData::query()
                ->where('external_stage_name', $externalStageName)
                ->whereNotNull('machine_data')
                ->orderByDesc('id')
                ->first(['machine_data']);

            if (! $sample || ! is_array($sample->machine_data) || $sample->machine_data === []) {
                continue;
            }

            $columns = $this->buildExternalMachineFieldColumns($externalStageName, $sample->machine_data);
            if ($columns === []) {
                continue;
            }

            $stages[] = [
                'model_stage_id'       => $syntheticId--,
                'stage_name'           => $externalStageName,
                'external_stage_name'  => $externalStageName,
                'sequence'             => ++$maxSequence,
                'is_external_stage'    => true,
                'columns'              => $columns,
            ];
        }

        return $stages;
    }

    /**
     * machine_data columns for rows that only send stage_code (external_stage_name is null).
     *
     * @return array<string, list<array{field_key: string, label: string}>>
     */
    private function discoverExternalMachineColumnsByStageCode(array $planningStageCodes): array
    {
        if ($planningStageCodes === []) {
            return [];
        }

        $result = [];

        foreach ($planningStageCodes as $stageCode) {
            // [Kiran-Designx | 2026-07-22] stage_code may store comma-separated values (e.g. "9,10")
            // shared across stages, so match it as a token inside the list, not just an exact value
            $sample = ExternalMachineData::query()
                ->whereRaw('FIND_IN_SET(?, REPLACE(stage_code, " ", "")) > 0', [$stageCode])
                ->where(function ($query) {
                    $query->whereNull('external_stage_name')
                        ->orWhere('external_stage_name', '');
                })
                ->whereNotNull('machine_data')
                ->orderByDesc('id')
                ->first(['machine_data']);

            if (! $sample || ! is_array($sample->machine_data) || $sample->machine_data === []) {
                continue;
            }

            $columns = [];
            foreach (array_keys($sample->machine_data) as $fieldKey) {
                $fieldKey = trim((string) $fieldKey);
                if ($fieldKey === '') {
                    continue;
                }

                $columns[] = [
                    'field_key' => $fieldKey,
                    'label'     => $this->formatExternalFieldLabel($fieldKey),
                ];
            }

            if ($columns !== []) {
                $result[$stageCode] = $columns;
            }
        }

        return $result;
    }

    /**
     * @return list<array<string, string>>
     */
    private function buildExternalMachineFieldColumns(string $groupKey, array $machineData): array
    {
        $columns  = [];
        $seenKeys = [];

        foreach (array_keys($machineData) as $fieldKey) {
            $fieldKey = trim((string) $fieldKey);
            if ($fieldKey === '') {
                continue;
            }

            $colKey = $this->makeColumnKey('external', $groupKey . ':' . $fieldKey);
            if (isset($seenKeys[$colKey])) {
                continue;
            }
            $seenKeys[$colKey] = true;

            $columns[] = [
                'key'           => $colKey,
                'label'         => $this->formatExternalFieldLabel($fieldKey),
                'check_type'    => 'external',
                'reference_key' => $fieldKey,
            ];
        }

        return $columns;
    }

    /**
     * @return array{by_name: array<string, array<string, mixed>>, by_code: array<string, array<string, mixed>>}
     */
    private function loadExternalMachineDataLookup(array $wipCodes, array $planningStageCodes): array
    {
        $wipCodes = array_values(array_unique(array_filter(array_map('strval', $wipCodes))));
        $planningStageCodes = array_values(array_unique(array_filter(array_map(
            static fn ($code) => trim((string) $code),
            $planningStageCodes
        ))));

        $lookup = [
            'by_name' => [],
            'by_code' => [],
        ];

        if ($wipCodes === []) {
            return $lookup;
        }

        $latestByNameIds = ExternalMachineData::query()
            ->whereIn('wip_code', $wipCodes)
            ->whereNotNull('external_stage_name')
            ->where('external_stage_name', '!=', '')
            ->groupBy('wip_code', 'external_stage_name')
            ->selectRaw('MAX(id) as latest_id')
            ->pluck('latest_id');

        if ($latestByNameIds->isNotEmpty()) {
            $records = ExternalMachineData::query()
                ->whereIn('id', $latestByNameIds)
                ->get(['wip_code', 'external_stage_name', 'machine_data']);

            foreach ($records as $record) {
                if (! is_array($record->machine_data)) {
                    continue;
                }

                $externalStageName = trim((string) $record->external_stage_name);
                if ($externalStageName === '') {
                    continue;
                }

                $lookup['by_name'][(string) $record->wip_code . '|' . $externalStageName] = $record->machine_data;
            }
        }

        if ($planningStageCodes !== []) {
            // [Kiran-Designx | 2026-07-22] stage_code may store comma-separated values (e.g. "9,10")
            // shared across stages. whereIn()/groupBy() on the raw column would miss combined rows and
            // key the lookup by the whole combined string, so fetch by FIND_IN_SET token match instead
            // and explode each row's stage_code in PHP to key the lookup per individual planning code.
            $codeRecords = ExternalMachineData::query()
                ->whereIn('wip_code', $wipCodes)
                ->where(function ($query) use ($planningStageCodes) {
                    foreach ($planningStageCodes as $code) {
                        $query->orWhereRaw('FIND_IN_SET(?, REPLACE(stage_code, " ", "")) > 0', [$code]);
                    }
                })
                ->where(function ($query) {
                    $query->whereNull('external_stage_name')
                        ->orWhere('external_stage_name', '');
                })
                ->orderBy('id')
                ->get(['id', 'wip_code', 'stage_code', 'machine_data']);

            $planningStageCodeSet = array_flip($planningStageCodes);

            foreach ($codeRecords as $record) {
                if (! is_array($record->machine_data)) {
                    continue;
                }

                $tokens = array_filter(array_map(
                    static fn ($token) => trim($token),
                    explode(',', (string) $record->stage_code)
                ));

                foreach ($tokens as $token) {
                    if (! isset($planningStageCodeSet[$token])) {
                        continue;
                    }

                    // Ascending id order means the last write per code wins, i.e. the latest record.
                    $lookup['by_code'][(string) $record->wip_code . '|' . $token] = $record->machine_data;
                }
            }
        }

        return $lookup;
    }

    private function buildRowStageData(
        int $wipId,
        string $wipCode,
        array $stages,
        array $checkLookup,
        array $externalLookup
    ): array {
        $stageData = [];

        foreach ($stages as $stage) {
            $stageId    = $stage['model_stage_id'];
            $columnData = [];
            $stageCode  = trim((string) ($stage['stage_code'] ?? ''));
            $isExternal = ! empty($stage['is_external_stage']);

            foreach ($stage['columns'] as $col) {
                $checkType = (string) ($col['check_type'] ?? '');

                if ($checkType === 'external') {
                    if ($isExternal) {
                        $externalStageName = trim((string) ($stage['external_stage_name'] ?? $stage['stage_name'] ?? ''));
                        $machineData       = $externalLookup['by_name'][$wipCode . '|' . $externalStageName] ?? [];
                    } else {
                        $machineData = $externalLookup['by_code'][$wipCode . '|' . $stageCode] ?? [];
                    }

                    $fieldKey = (string) ($col['reference_key'] ?? '');
                    $columnData[$col['key']] = $this->formatExternalFieldValue(
                        $machineData[$fieldKey] ?? null
                    );

                    continue;
                }

                $columnData[$col['key']] = $checkLookup[$wipId][$stageId][$col['key']] ?? null;
            }

            $stageData[$stageId] = $columnData;
        }

        return $stageData;
    }

    private function formatExternalFieldLabel(string $fieldKey): string
    {
        return ucwords(str_replace(['_', '-'], ' ', $fieldKey));
    }

    private function formatExternalFieldValue(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        if (is_scalar($value)) {
            return (string) $value;
        }

        return json_encode($value);
    }

    private function applySearchFilter($query, string $search): void
    {
        if ($search === '') {
            return;
        }

        $like = '%' . $search . '%';

        $query->where(function ($sub) use ($search, $like) {
            $sub->where('wip_code', 'like', $like)
                ->orWhere('id', (int) $search)
                ->orWhereHas('stageChecks', function ($checkQuery) use ($like) {
                    $checkQuery->where('actual_value', 'like', $like);
                })
                ->orWhere(function ($dateSub) use ($like) {
                    $dateSub
                        ->whereRaw("DATE_FORMAT(created_at, '%c/%e/%Y %H:%i:%s') LIKE ?", [$like])
                        ->orWhereRaw("DATE_FORMAT(created_at, '%Y-%m-%d') LIKE ?", [$like]);
                });

            $parsedDate = $this->parseSearchAsDate($search);
            if ($parsedDate !== null) {
                $sub->orWhereDate('created_at', $parsedDate);
            }
        });
    }

    private function parseSearchAsDate(string $search): ?string
    {
        $search = trim($search);

        $patterns = [
            '/^\d{4}-\d{2}-\d{2}$/',
            '/^\d{1,2}\/\d{1,2}\/\d{4}$/',
            '/^\d{1,2}\/\d{1,2}\/\d{2}$/',
        ];

        foreach ($patterns as $pattern) {
            if (! preg_match($pattern, $search)) {
                continue;
            }

            try {
                return Carbon::parse($search)->toDateString();
            } catch (\Throwable) {
                return null;
            }
        }

        return null;
    }

    private function makeColumnKey(string $checkType, ?string $referenceKey): string
    {
        return $checkType . '|' . ($referenceKey ?? '');
    }

    private function planningLabel(ProductionPlanning $planning): string
    {
        return trim(
            (string) ($planning->production_model?->name ?? '') . ' - ' . (string) ($planning->line?->name ?? ''),
            ' -'
        );
    }
}
