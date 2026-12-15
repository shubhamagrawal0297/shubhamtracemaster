<?php

namespace App\Services;

use App\Models\CustomerLabel;
use App\Models\Line;
use App\Models\ModelStage;
use App\Models\ProductionModel;
use App\Models\ProductionPlanning;
use App\Models\ProductionPlanningStage;
use App\Models\ProductionPlanningTraceMap;
use App\Models\WipLabel;
use App\Models\WipLabelStageCheck;
use App\Models\WipLabelStageHistory;
use App\Models\WipLabelScanLog;
use App\Models\WipLabelUnload;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class WipLabelUnloadReportService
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
            'line_id' => (int) $line->id,
            'line_name' => $line->name,
        ])->values();

        $modelRows = $models->map(fn (ProductionModel $model) => [
            'id' => (int) $model->id,
            'name' => $model->name,
        ])->values();

        $defaultLineId = $defaultPlanning
            ? (int) $defaultPlanning->line_id
            : ($lineRows->first()['line_id'] ?? null);

        $defaultModelId = $defaultPlanning
            ? (int) $defaultPlanning->production_model_id
            : ($modelRows->first()['id'] ?? null);

        return [
            'lines' => $lineRows,
            'models' => $modelRows,
            'default_selected_line_id' => $defaultLineId,
            'default_selected_production_model_id' => $defaultModelId,
            'default_selected_production_planning_id' => $defaultPlanning ? (int) $defaultPlanning->id : null,
        ];
    }

    public function getUnloadReport(int $lineId, int $productionPlanningId, array $filters): array
    {
        $planning = ProductionPlanning::query()
            ->with(['line:id,name', 'production_model:id,name'])
            ->where('id', $productionPlanningId)
            ->where('line_id', $lineId)
            ->first();

        if (! $planning) {
            throw new \RuntimeException('No planning found for the selected line', 404);
        }

        $limit = max(1, min(100, (int) ($filters['limit'] ?? 10)));
        $offset = max(0, (int) ($filters['offset'] ?? 0));

        $query = $this->buildUnloadQuery($lineId, $productionPlanningId, null, $filters);
        $total = (clone $query)->count();

        $rows = $this->mapUnloadRows(
            $query->orderByDesc('u.id')->offset($offset)->limit($limit)->get(),
            (string) ($planning->production_model?->name ?? ''),
            (string) ($planning->line?->name ?? '')
        );

        return [
            'line_id' => $lineId,
            'production_planning_id' => $productionPlanningId,
            'production_model_id' => (int) $planning->production_model_id,
            'report_label' => trim(
                (string) ($planning->production_model?->name ?? '').' - '.(string) ($planning->line?->name ?? ''),
                ' -'
            ),
            'planning_label' => trim(
                (string) ($planning->production_model?->name ?? '').' - '.(string) ($planning->line?->name ?? ''),
                ' -'
            ),
            'total' => $total,
            'limit' => $limit,
            'offset' => $offset,
            'rows' => $rows,
        ];
    }

    public function getUnloadReportByModel(int $lineId, int $modelId, array $filters): array
    {
        $line = Line::query()->where('id', $lineId)->first(['id', 'name']);
        $model = ProductionModel::query()->where('id', $modelId)->first(['id', 'name']);

        if (! $line || ! $model) {
            throw new \RuntimeException('Line or model not found', 404);
        }

        $limit = max(1, min(100, (int) ($filters['limit'] ?? 10)));
        $offset = max(0, (int) ($filters['offset'] ?? 0));

        $query = $this->buildUnloadQuery($lineId, null, $modelId, $filters);
        $total = (clone $query)->count();

        $rows = $this->mapUnloadRows(
            $query->orderByDesc('u.id')->offset($offset)->limit($limit)->get(),
            (string) $model->name,
            (string) $line->name
        );

        return [
            'line_id' => $lineId,
            'production_model_id' => $modelId,
            'report_label' => trim($model->name.' - '.$line->name, ' -'),
            'total' => $total,
            'limit' => $limit,
            'offset' => $offset,
            'rows' => $rows,
        ];
    }

    /**
     * @return array{
     *   unload_id: int,
     *   wip_code: string,
     *   unloaded_stage_name: string,
     *   selected_reload_model_stage_ids: list<int>,
     *   stages: list<array{
     *     model_stage_id: int,
     *     stage_name: string,
     *     stage_sequence: int,
     *     relation: string,
     *     label: string
     *   }>
     * }
     */
    public function getRepairReworkStageOptions(int $unloadId): array
    {
        $unload = WipLabelUnload::query()->find($unloadId);
        if (! $unload) {
            throw new \RuntimeException('Unload record not found.', 404);
        }

        $modelStageId = (int) ($unload->model_stage_id ?? 0);
        if ($modelStageId <= 0) {
            throw new \RuntimeException('Unload stage context is missing for this record.', 422);
        }

        $currentModelStage = ModelStage::query()
            ->with('stage:id,name')
            ->find($modelStageId);

        if (! $currentModelStage) {
            throw new \RuntimeException('No model stage context found for this unload.', 422);
        }

        $currentSequence = (int) $currentModelStage->stage_sequence;
        $planningStageIds = ProductionPlanningStage::query()
            ->where('production_planning_id', (int) $unload->production_planning_id)
            ->where('status', '!=', 0)
            ->pluck('model_stage_id')
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id > 0)
            ->unique()
            ->values()
            ->all();

        if ($planningStageIds === []) {
            throw new \RuntimeException('No active planning stages found for this unload.', 422);
        }

        $stageNameByModelStageId = ProductionPlanningTraceMap::query()
            ->where('production_planning_id', (int) $unload->production_planning_id)
            ->whereIn('model_stage_id', $planningStageIds)
            ->orderByDesc('stage_sequence')
            ->get(['model_stage_id', 'stage_name'])
            ->unique('model_stage_id')
            ->mapWithKeys(fn (ProductionPlanningTraceMap $map) => [
                (int) $map->model_stage_id => (string) ($map->stage_name ?? ''),
            ]);

        $modelStages = ModelStage::query()
            ->with('stage:id,name')
            ->where('production_model_id', (int) $unload->model_id)
            ->whereIn('id', $planningStageIds)
            ->where('stage_sequence', '<=', $currentSequence)
            ->orderBy('stage_sequence')
            ->get();

        $stages = [];
        foreach ($modelStages as $modelStage) {
            $stageId = (int) $modelStage->id;
            $stageName = $stageNameByModelStageId->get($stageId)
                ?: (string) ($modelStage->stage?->name ?? '');
            $sequence = (int) $modelStage->stage_sequence;
            $relation = $stageId === $modelStageId ? 'current' : 'previous';

            $stages[] = [
                'model_stage_id' => $stageId,
                'stage_name' => $stageName,
                'stage_sequence' => $sequence,
                'relation' => $relation,
                'label' => $relation === 'current'
                    ? 'Current: '.$stageName
                    : 'Stage '.$sequence.': '.$stageName,
            ];
        }

        $unloadedStageName = $stageNameByModelStageId->get($modelStageId)
            ?: (string) ($currentModelStage->stage?->name ?? '');

        return [
            'unload_id' => (int) $unload->id,
            'wip_code' => (string) $unload->scanned_number,
            'unloaded_stage_name' => $unloadedStageName,
            'selected_reload_model_stage_ids' => $this->resolveStoredReloadModelStageIds($unload),
            'stages' => $stages,
        ];
    }

    /**
     * @param  array{reload_model_stage_ids?: list<int>, remark?: string|null}  $payload
     * @return array{
     *   id: int,
     *   reload_model_stage_ids: list<int>,
     *   reload_stage_name: string|null,
     *   remark: string|null,
     *   status: int,
     *   status_name: string
     * }
     */
    public function submitRepairRework(int $unloadId, array $payload): array
    {
        $unload = WipLabelUnload::query()->find($unloadId);
        if (! $unload) {
            throw new \RuntimeException('Unload record not found.', 404);
        }

        $remark = trim((string) ($payload['remark'] ?? ''));
        $reloadModelStageIds = $this->normalizeReloadModelStageIds($payload);

        if ($reloadModelStageIds === []) {
            throw new \InvalidArgumentException('At least one re-scan stage is required.', 422);
        }

        $allowedIds = collect($this->getRepairReworkStageOptions($unloadId)['stages'])
            ->pluck('model_stage_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        foreach ($reloadModelStageIds as $reloadModelStageId) {
            if (! in_array($reloadModelStageId, $allowedIds, true)) {
                throw new \InvalidArgumentException('One or more selected re-scan stages are not allowed for this unload.', 422);
            }
        }

        DB::transaction(function () use ($unload, $reloadModelStageIds, $remark) {
            $unload->reload_model_stage_ids = $reloadModelStageIds;
            $unload->remark = $remark !== '' ? $remark : null;
            $unload->status = WipLabelUnload::STATUS_REPAIRED;
            $unload->save();

            $this->applyWipLabelRescanForStages($unload, $reloadModelStageIds);
        });

        $unload->refresh();

        $reloadStageNames = $this->resolveReloadStageNames(
            (int) $unload->production_planning_id,
            $reloadModelStageIds
        );

        return [
            'id' => (int) $unload->id,
            'reload_model_stage_ids' => $reloadModelStageIds,
            'reload_stage_name' => $reloadStageNames !== [] ? implode(', ', $reloadStageNames) : null,
            'remark' => $unload->remark,
            'status' => (int) $unload->status,
            'status_name' => 'Repaired',
        ];
    }

    /**
     * Resets station checks for only the selected stages so the operator can
     * re-scan the WIP label at those specific points.
     * Print stations keep their generated customer label (actual_value). Completed print
     * stations (status passed) are left unchanged; other stations are marked pending.
     * Stage histories and scan logs for affected stages are reset.
     */
    private function applyWipLabelRescanForStages(WipLabelUnload $unload, array $reloadModelStageIds): void
    {
        $wipLabelId = $this->resolveWipLabelIdForUnload($unload);
        $modelStageIds = collect($reloadModelStageIds)
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id > 0)
            ->unique()
            ->values()
            ->all();

        if ($modelStageIds === []) {
            throw new \RuntimeException('No planning stages found for the selected re-scan points.', 422);
        }

        $checks = WipLabelStageCheck::withTrashed()
            ->where('wip_label_id', $wipLabelId)
            ->whereIn('model_stage_id', $modelStageIds)
            ->get();

        foreach ($checks as $check) {
            if ($check->trashed()) {
                $check->restore();
            }

            $isPrintStation = (string) $check->check_type === 'print';
            if ($isPrintStation && (int) $check->status === WipLabelStageCheck::STATUS_PASSED) {
                continue;
            }

            $updates = [
                'status' => WipLabelStageCheck::STATUS_PENDING,
                'reason' => null,
                'validated_by' => null,
                'validated_at' => null,
            ];

            if (! $isPrintStation) {
                $updates['actual_value'] = null;
                $updates['expected_value'] = null;
                $updates['mqtt_print_sent'] = false;
                $updates['mqtt_print_sent_at'] = null;
            }

            $check->update($updates);
        }

        WipLabelStageHistory::withTrashed()
            ->where('wip_label_id', $wipLabelId)
            ->whereIn('model_stage_id', $modelStageIds)
            ->get()
            ->each(function (WipLabelStageHistory $history) {
                if ($history->trashed()) {
                    $history->restore();
                }

                $history->update([
                    'status' => 0,
                    'entered_at' => null,
                    'exited_at' => null,
                    'passed_at' => null,
                    'failed_at' => null,
                    'attempt_count' => 0,
                    'failure_reason' => null,
                ]);
            });

        WipLabelScanLog::query()
            ->where('wip_label_id', $wipLabelId)
            ->whereIn('model_stage_id', $modelStageIds)
            ->delete();

        CustomerLabel::query()
            ->where('wip_label_id', $wipLabelId)
            ->whereIn('model_stage_id', $modelStageIds)
            ->update([
                'status' => CustomerLabel::STATUS_GENERATED,
                'scanned_at' => null,
                'scanned_at_model_stage_id' => null,
                'scanned_by' => null,
            ]);

        WipLabel::query()
            ->where('id', $wipLabelId)
            ->update([
                'is_unloaded' => false,
                'unloaded_at' => null,
            ]);
    }

    /**
     * @return list<int>
     */
    private function normalizeReloadModelStageIds(array $payload): array
    {
        if (! array_key_exists('reload_model_stage_ids', $payload) || ! is_array($payload['reload_model_stage_ids'])) {
            return [];
        }

        return collect($payload['reload_model_stage_ids'])
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id > 0)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @return list<int>
     */
    private function resolveStoredReloadModelStageIds(WipLabelUnload $unload): array
    {
        return collect($unload->reload_model_stage_ids ?? [])
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id > 0)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @param  list<int>  $reloadModelStageIds
     * @return list<string>
     */
    private function resolveReloadStageNames(int $productionPlanningId, array $reloadModelStageIds): array
    {
        if ($reloadModelStageIds === []) {
            return [];
        }

        $namesByModelStageId = ProductionPlanningTraceMap::query()
            ->where('production_planning_id', $productionPlanningId)
            ->whereIn('model_stage_id', $reloadModelStageIds)
            ->orderBy('stage_sequence')
            ->get(['model_stage_id', 'stage_name'])
            ->unique('model_stage_id')
            ->mapWithKeys(fn (ProductionPlanningTraceMap $map) => [
                (int) $map->model_stage_id => (string) ($map->stage_name ?? ''),
            ]);

        $fallbackNamesByModelStageId = ModelStage::query()
            ->with('stage:id,name')
            ->whereIn('id', $reloadModelStageIds)
            ->get()
            ->mapWithKeys(fn (ModelStage $modelStage) => [
                (int) $modelStage->id => (string) ($modelStage->stage?->name ?? ''),
            ]);

        return collect($reloadModelStageIds)
            ->map(function (int $modelStageId) use ($namesByModelStageId, $fallbackNamesByModelStageId) {
                $name = trim((string) ($namesByModelStageId->get($modelStageId) ?: $fallbackNamesByModelStageId->get($modelStageId) ?: ''));

                return $name !== '' ? $name : 'Stage #'.$modelStageId;
            })
            ->values()
            ->all();
    }

    private function resolveWipLabelIdForUnload(WipLabelUnload $unload): int
    {
        $wipLabelId = (int) ($unload->wip_label_id ?? 0);
        if ($wipLabelId > 0) {
            return $wipLabelId;
        }

        $wipLabelId = (int) WipLabel::query()
            ->where('wip_code', (string) $unload->scanned_number)
            ->where('production_planning_id', (int) $unload->production_planning_id)
            ->value('id');

        if ($wipLabelId <= 0) {
            throw new \RuntimeException('WIP label not found for this unload record.', 422);
        }

        return $wipLabelId;
    }

    private function buildUnloadQuery(
        int $lineId,
        ?int $productionPlanningId,
        ?int $modelId,
        array $filters
    ): Builder {
        $search = trim((string) ($filters['search'] ?? ''));
        $statusFilter = trim((string) ($filters['status'] ?? ''));
        $dateFilter = trim((string) ($filters['date'] ?? ''));
        $fromDate = trim((string) ($filters['from_date'] ?? ''));
        $toDate = trim((string) ($filters['to_date'] ?? ''));

        $query = WipLabelUnload::query()
            ->from('wip_label_unloads as u')
            ->leftJoin('issue_types as it', 'it.id', '=', 'u.issue_type_id')
            ->leftJoin('model_stages as ms', 'ms.id', '=', 'u.model_stage_id')
            ->leftJoin('stages as s', 's.id', '=', 'ms.stage_id')
            ->where('u.line_id', $lineId);

        if ($productionPlanningId !== null) {
            $query->where('u.production_planning_id', $productionPlanningId);
        }

        if ($modelId !== null) {
            $query->where('u.model_id', $modelId);
        }

        if ($search !== '') {
            $query->where(function ($sub) use ($search) {
                $sub->where('u.scanned_number', 'like', '%'.$search.'%')
                    ->orWhere('u.id', (int) $search);
            });
        }

        if ($fromDate !== '') {
            $query->whereDate('u.unloaded_at', '>=', $fromDate);
        }

        if ($toDate !== '') {
            $query->whereDate('u.unloaded_at', '<=', $toDate);
        }

        if ($fromDate === '' && $toDate === '' && $dateFilter !== '') {
            $query->whereDate('u.unloaded_at', $dateFilter);
        }

        if ($statusFilter !== '' && strtolower($statusFilter) !== 'all') {
            if (is_numeric($statusFilter)) {
                $query->where('u.status', (int) $statusFilter);
            } else {
                $normalized = strtolower($statusFilter);
                $statusMap = [
                    'pending' => 0,
                    'repaired' => 1,
                ];
                if (isset($statusMap[$normalized])) {
                    $query->where('u.status', $statusMap[$normalized]);
                }
            }
        }

        return $query->select([
            'u.id',
            'u.scanned_number',
            'u.unloaded_at',
            'u.status',
            'u.production_planning_id',
            'u.model_stage_id',
            'u.reload_model_stage_ids',
            'u.remark',
            'it.name as issue_type_name',
            's.name as stage_name',
        ]);
    }

    private function mapUnloadRows($rows, string $modelName, string $lineName): array
    {
        return $rows
            ->map(function ($row) use ($modelName, $lineName) {
                $status = (int) ($row->status ?? 0);
                $reloadModelStageIds = $this->decodeReloadModelStageIds($row->reload_model_stage_ids ?? null);
                $reloadStageNames = $reloadModelStageIds !== []
                    ? $this->resolveReloadStageNames((int) $row->production_planning_id, $reloadModelStageIds)
                    : [];

                return [
                    'id' => (int) $row->id,
                    'wip_code' => (string) ($row->scanned_number ?? ''),
                    'model' => $modelName,
                    'line' => $lineName,
                    'unloaded_at' => $this->formatDateTime($row->unloaded_at ?? null),
                    'issue_type' => (string) ($row->issue_type_name ?? ''),
                    'stage_name' => (string) ($row->stage_name ?? ''),
                    'reload_model_stage_ids' => $reloadModelStageIds,
                    'reload_stage_name' => $reloadStageNames !== [] ? implode(', ', $reloadStageNames) : '',
                    'remark' => (string) ($row->remark ?? ''),
                    'status' => $status,
                    'status_name' => $status === 1 ? 'Repaired' : 'Pending',
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @return list<int>
     */
    private function decodeReloadModelStageIds(mixed $storedIds): array
    {
        if (is_string($storedIds) && $storedIds !== '') {
            $decoded = json_decode($storedIds, true);
            $storedIds = is_array($decoded) ? $decoded : [];
        }

        return collect(is_array($storedIds) ? $storedIds : [])
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id > 0)
            ->unique()
            ->values()
            ->all();
    }

    private function formatDateTime($value): ?string
    {
        if (empty($value)) {
            return null;
        }

        try {
            return Carbon::parse($value)->toDateTimeString();
        } catch (\Throwable $e) {
            return (string) $value;
        }
    }
}
