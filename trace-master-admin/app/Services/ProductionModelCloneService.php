<?php

namespace App\Services;

use App\Models\ModelStage;
use App\Models\ModelStagePart;
use App\Models\ModelStagePrintConfig;
use App\Models\ModelStageScanType;
use App\Models\ProductionModel;
use App\Models\StageValidationRule;
use App\Models\User;
use App\Repositories\ProductionModelRepository;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class ProductionModelCloneService
{
    public function __construct(
        protected ProductionModelRepository $repo
    ) {
    }

    public function clone(int $sourceId, string $name, User $user): ProductionModel
    {
        $source = ProductionModel::with([
            'stages.parts',
            'stages.rules',
            'stages.printConfigs',
            'stages.stageScanTypes',
        ])->find($sourceId);

        if (! $source) {
            throw new InvalidArgumentException('Model not found');
        }

        StageConfigSyncService::suppressSync();

        try {
            return DB::transaction(function () use ($source, $name, $user) {
                $newModel = ProductionModel::create([
                    'company_id'                      => $user->company_id,
                    'name'                            => $name,
                    'brand_id'                        => $source->brand_id,
                    'status'                          => 0,
                    'material_type'                   => $source->material_type,
                    'base_code'                       => $source->base_code,
                    'erp_code'                        => $source->erp_code,
                    'kit_number'                      => $source->kit_number,
                    'inverter_code'                   => $source->inverter_code,
                    'ac_type_code'                    => $source->ac_type_code,
                    'model_code_rating'               => $source->model_code_rating,
                    'item_no'                         => $source->item_no,
                    'model_code'                      => $source->model_code,
                    'wip_prefix'                      => $source->wip_prefix,
                    'excel_serial_number_cell'        => $source->excel_serial_number_cell,
                    'excel_defect_rate_cell'          => $source->excel_defect_rate_cell,
                    'elt_excel_serial_number_cell'    => $source->elt_excel_serial_number_cell,
                    'elt_excel_defect_rate_cell'      => $source->elt_excel_defect_rate_cell,
                    'cloned_from_production_model_id' => $source->id,
                    'cloned_at'                       => now(),
                ]);

                $stageMap = [];
                $orderedStages = $source->stages->sortBy('stage_sequence')->values();

                foreach ($orderedStages as $sourceStage) {
                    $newStage = ModelStage::create([
                        'company_id'          => $user->company_id,
                        'production_model_id' => $newModel->id,
                        'stage_id'            => $sourceStage->stage_id,
                        'stage_sequence'      => $sourceStage->stage_sequence,
                        'is_final_stage'      => $sourceStage->is_final_stage,
                        'is_wip_stage'        => $sourceStage->is_wip_stage,
                        'allow_manual_unload' => $sourceStage->allow_manual_unload,
                        // [Kiran-Designx | 2026-07-14] Copy MQTT Validation Type when cloning a model
                        'mqtt_validation_type' => $sourceStage->mqtt_validation_type
                            ?: ModelStage::MQTT_VALIDATION_TYPE_MANUAL,
                        'scan_type'           => $sourceStage->scan_type,
                    ]);

                    $stageMap[(int) $sourceStage->id] = (int) $newStage->id;
                }

                foreach ($orderedStages as $sourceStage) {
                    $newStageId = $stageMap[(int) $sourceStage->id];

                    foreach ($sourceStage->parts as $part) {
                        ModelStagePart::create([
                            'company_id'     => $user->company_id,
                            'model_stage_id' => $newStageId,
                            'part_id'        => $part->part_id,
                            'alternate_part_id' => $part->alternate_part_id,
                        ]);
                    }

                    foreach ($sourceStage->rules as $rule) {
                        StageValidationRule::create([
                            'model_stage_id' => $newStageId,
                            'parameter_key'  => $rule->parameter_key,
                            'rule_operator'  => $rule->rule_operator,
                            'rule_value'     => $rule->rule_value,
                            'rule_min_value' => $rule->rule_min_value,
                            'rule_max_value' => $rule->rule_max_value,
                        ]);
                    }

                    foreach ($sourceStage->stageScanTypes as $scanType) {
                        ModelStageScanType::create([
                            'model_stage_id'        => $newStageId,
                            'printing_master_id'    => $scanType->printing_master_id,
                            'source_model_stage_id' => $this->remapStageId($scanType->source_model_stage_id, $stageMap),
                            'scan_kind'             => $scanType->scan_kind,
                            'sort_order'            => $scanType->sort_order,
                        ]);
                    }

                    foreach ($sourceStage->printConfigs as $printConfig) {
                        ModelStagePrintConfig::create([
                            'model_stage_id'            => $newStageId,
                            'print_kind'                => $printConfig->print_kind,
                            'serial_start_number'       => $printConfig->serial_start_number,
                            'printing_master_id'        => $printConfig->printing_master_id,
                            'source_model_stage_id'     => $this->remapStageId($printConfig->source_model_stage_id, $stageMap),
                            'source_printing_master_id' => $printConfig->source_printing_master_id,
                        ]);
                    }
                }

                return $this->repo->getProductionModel($newModel->id);
            });
        } finally {
            StageConfigSyncService::resumeSync();
        }
    }

    /**
     * @param  array<int, int>  $stageMap
     */
    private function remapStageId(?int $sourceStageId, array $stageMap): ?int
    {
        if ($sourceStageId === null || $sourceStageId <= 0) {
            return null;
        }

        return $stageMap[$sourceStageId] ?? null;
    }
}
