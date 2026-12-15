<?php

namespace App\Services;

use App\Models\ModelStage;
use App\Models\ModelStagePrintConfig;
use App\Models\ModelStageScanType;
use App\Models\WipLabelStageCheck;

class WipLabelStageCheckTypeResolver
{
    /**
     * @var array<int, array{scan_type: string, is_wip_stage: bool}|null>
     */
    private array $stageMetaCache = [];

    /**
     * @var array<int, string|null>
     */
    private array $checkTypeCache = [];

    public function resolveForModelStageId(int $modelStageId): ?string
    {
        if (array_key_exists($modelStageId, $this->checkTypeCache)) {
            return $this->checkTypeCache[$modelStageId];
        }

        $stageMeta = $this->getStageMeta($modelStageId);

        $scanType = (string) ($stageMeta['scan_type'] ?? ModelStage::SCAN_TYPE_NO_SCAN);
        $isWipStage = (bool) ($stageMeta['is_wip_stage'] ?? false);

        if ($isWipStage && $scanType === ModelStage::SCAN_TYPE_NO_SCAN) {
            return $this->checkTypeCache[$modelStageId] = 'wip_generate';
        }

        if (! $isWipStage && $scanType === ModelStage::SCAN_TYPE_WIP_SCAN) {
            return $this->checkTypeCache[$modelStageId] = 'wip_scan';
        }

        $fromScanTypes = $this->resolveCheckTypeFromModelStageScanTypes($modelStageId);
        if ($fromScanTypes !== null) {
            return $this->checkTypeCache[$modelStageId] = $fromScanTypes;
        }

        if ($isWipStage && $scanType === ModelStage::SCAN_TYPE_PREVIOUS_STAGE_LABEL) {
            return $this->checkTypeCache[$modelStageId] = 'wip_scan';
        }

        if (! $isWipStage && $scanType === ModelStage::SCAN_TYPE_NO_SCAN) {
            return $this->checkTypeCache[$modelStageId] = null;
        }

        return $this->checkTypeCache[$modelStageId] = null;
    }

    public function referenceKeyForModelStageId(int $modelStageId): ?string
    {
        $checkType = $this->resolveForModelStageId($modelStageId);
        if (! $checkType) {
            return null;
        }

        return $checkType . ':' . $modelStageId;
    }

    /**
     * @return array{scan_type: string, is_wip_stage: bool}|null
     */
    private function getStageMeta(int $modelStageId): ?array
    {
        if (array_key_exists($modelStageId, $this->stageMetaCache)) {
            return $this->stageMetaCache[$modelStageId];
        }

        $stage = ModelStage::withoutGlobalScopes()
            ->withTrashed()
            ->select(['id', 'scan_type', 'is_wip_stage'])
            ->find($modelStageId);

        if (! $stage) {
            return $this->stageMetaCache[$modelStageId] = null;
        }

        return $this->stageMetaCache[$modelStageId] = [
            'scan_type' => (string) ($stage->scan_type ?? ModelStage::SCAN_TYPE_NO_SCAN),
            'is_wip_stage' => (bool) ($stage->is_wip_stage ?? false),
        ];
    }

    /**
     * Derives whether primary station checks use {@see WipLabelStageCheck::CHECK_TYPE_PREVIOUS_LABEL_SCAN}
     * vs {@code wip_scan} from model_stage_scan_types and WIP stage printing masters.
     */
    private function resolveCheckTypeFromModelStageScanTypes(int $modelStageId): ?string
    {
        $configs = ModelStageScanType::query()
            ->where('model_stage_id', $modelStageId)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        if ($configs->isEmpty()) {
            return null;
        }

        if ($configs->every(fn ($c) => $c->scan_kind === ModelStageScanType::KIND_NO_SCAN)) {
            return null;
        }

        $prevLabelConfigs = $configs->filter(
            fn ($c) => $c->scan_kind === ModelStageScanType::KIND_PREVIOUS_STAGE_LABEL
        );

        if ($prevLabelConfigs->isEmpty()) {
            return null;
        }

        $productionModelId = (int) (ModelStage::withoutGlobalScopes()
            ->whereKey($modelStageId)
            ->value('production_model_id') ?? 0);

        if ($productionModelId <= 0) {
            return null;
        }

        $wipPrintingMasterIds = $this->wipPrintingMasterIdsForProductionModel($productionModelId);
        if ($wipPrintingMasterIds === []) {
            return null;
        }

        $hasWipPrintingMaster = false;
        $hasNonWipPrintingMaster = false;

        foreach ($prevLabelConfigs as $c) {
            $pm = (int) ($c->printing_master_id ?? 0);
            if ($pm <= 0) {
                continue;
            }
            if (in_array($pm, $wipPrintingMasterIds, true)) {
                $hasWipPrintingMaster = true;
            } else {
                $hasNonWipPrintingMaster = true;
            }
        }

        if ($hasNonWipPrintingMaster) {
            return WipLabelStageCheck::CHECK_TYPE_PREVIOUS_LABEL_SCAN;
        }

        if ($hasWipPrintingMaster) {
            return 'wip_scan';
        }

        return null;
    }

    /**
     * @return list<int>
     */
    private function wipPrintingMasterIdsForProductionModel(int $productionModelId): array
    {
        $wipStage = ModelStage::withoutGlobalScopes()
            ->where('production_model_id', $productionModelId)
            ->where('is_wip_stage', true)
            ->whereNull('deleted_at')
            ->orderBy('stage_sequence')
            ->first();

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
}
