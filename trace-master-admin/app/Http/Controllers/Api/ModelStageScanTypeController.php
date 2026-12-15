<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Helpers\ApiResponse;
use App\Models\ModelStage;
use App\Models\ModelStageScanType;

class ModelStageScanTypeController extends Controller
{
    /**
     * Available label-scan options for configuring a non-WIP model stage.
     * Includes "No Scan" and each printing type from prior model stages (with source_model_stage_id).
     * Marks the WIP stage's first printing_master as default.
     */
    public function availableScanTypes(int $modelStageId)
    {
        $stage = ModelStage::query()->with(['productionModel'])->find($modelStageId);

        if (! $stage) {
            return ApiResponse::error('Model stage not found', 404);
        }

        if ($stage->is_wip_stage) {
            return ApiResponse::error('Available scan types apply to non-WIP stages only.', 422);
        }

        $productionModelId = (int) $stage->production_model_id;
        $currentSequence = (int) $stage->stage_sequence;

        $allStages = ModelStage::withoutGlobalScopes()
            ->where('production_model_id', $productionModelId)
            ->whereNull('deleted_at')
            ->with([
                'stage:id,name',
                'printConfigs' => fn ($q) => $q->orderBy('id')->with(['printingMaster' => fn ($pm) => $pm->withoutGlobalScopes()->withTrashed()]),
            ])
            ->orderBy('stage_sequence')
            ->get();

        $wipStage = $allStages->firstWhere('is_wip_stage', true);
        $defaultPmId = null;
        $defaultSourceId = null;
        if ($wipStage) {
            $firstPc = $wipStage->printConfigs->first();
            if ($firstPc && (int) ($firstPc->printing_master_id ?? 0) > 0) {
                $defaultPmId = (int) $firstPc->printing_master_id;
                $defaultSourceId = (int) $wipStage->id;
            }
        }

        $options = [
            [
                'scan_kind' => ModelStageScanType::KIND_NO_SCAN,
                'label' => 'No Scan',
                'printing_master_id' => null,
                'source_model_stage_id' => null,
                'default' => false,
            ],
        ];

        foreach ($allStages as $src) {
            if ((int) $src->stage_sequence >= $currentSequence) {
                continue;
            }
            $stageLabel = (string) ($src->stage?->name ?? 'Stage');
            foreach ($src->printConfigs as $pc) {
                $pmId = (int) ($pc->printing_master_id ?? 0);
                if ($pmId <= 0) {
                    continue;
                }
                $pmName = (string) ($pc->printingMaster?->name ?? 'Printing type');
                $isDefault = $defaultPmId !== null
                    && $defaultSourceId !== null
                    && $pmId === $defaultPmId
                    && (int) $src->id === $defaultSourceId;

                $options[] = [
                    'scan_kind' => ModelStageScanType::KIND_PREVIOUS_STAGE_LABEL,
                    'label' => $pmName.' — '.$stageLabel,
                    'printing_master_id' => $pmId,
                    'source_model_stage_id' => (int) $src->id,
                    'default' => $isDefault,
                ];
            }
        }

        if ($defaultPmId && $defaultSourceId) {
            $hasDefault = collect($options)->contains(fn ($o) => ! empty($o['default']));
            if (! $hasDefault) {
                foreach ($options as $i => $opt) {
                    if (($opt['scan_kind'] ?? '') === ModelStageScanType::KIND_PREVIOUS_STAGE_LABEL
                        && (int) ($opt['printing_master_id'] ?? 0) === $defaultPmId
                        && (int) ($opt['source_model_stage_id'] ?? 0) === $defaultSourceId) {
                        $options[$i]['default'] = true;
                        break;
                    }
                }
            }
        }

        return ApiResponse::success([
            'options' => $options,
            'wip_default' => $defaultPmId && $defaultSourceId
                ? ['printing_master_id' => $defaultPmId, 'source_model_stage_id' => $defaultSourceId]
                : null,
        ], 'Available scan types');
    }
}
