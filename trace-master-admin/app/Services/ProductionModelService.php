<?php

namespace App\Services;

use App\Models\ModelStagePrintConfig;
use App\Repositories\ProductionModelRepository;
use Illuminate\Support\Facades\DB;
use App\Helpers\ApiResponse;
use Exception;
use Illuminate\Http\Request;

class ProductionModelService
{
    protected $repo;

    public function __construct(
        ProductionModelRepository $repo,
        protected ProductionModelCloneService $cloneService,
        protected LastGeneratedLabelSerialService $lastGeneratedLabelSerialService,
        protected ActivityLogService $activityLogService
    ) {
        $this->repo = $repo;
    }

    public function createModel($request)
    {
        try {

            $user   = $request->user();
            
            $stages = $request->input('stages', []);

            if (is_string($stages)) {
                $stages = json_decode($stages, true);
            }

            if (!is_array($stages)) {
                throw new \Exception("Invalid stages format");
            }

            $model = DB::transaction(function () use ($request, $user, $stages) {

                $model = $this->repo->createProductionModel($request, $user);

                foreach ($stages as $index => $stage) {
                    $this->repo->createStage($model->id, $stage, $user, $index);
                }

                return $model;

            });

            // [Kiran-Designx | 2026-08-11] Description-only activity log (no field diffs)
            $this->activityLogService->record(
                ActivityLogService::ACTION_CREATED,
                ActivityLogService::SUBJECT_PRODUCTION_MODEL,
                (int) $model->id,
                $model->name,
                'Production model created',
                $request
            );

            return $model;

        } catch (Exception $e) {
            return ApiResponse::error($e->getMessage(), 500);
        }
    }

    public function updateModel($request, $id)
    {
        try {
            $user   = $request->user();
            $stages = is_array($request->input('stages'))
                        ? $request->input('stages')
                        : json_decode($request->input('stages'), true) ?? [];

            $model = DB::transaction(function () use ($request, $id, $stages, $user) {

                $model = $this->repo->updateProductionModel($request, $id);

                if (!$model) {
                    return null;
                }

                if (empty($stages)) {
                    $this->repo->deleteAllStages($model->id, $user);
                } else {
                    $this->repo->syncStages($model->id, $stages, $user);
                }

                return $model->load([
                    'stages.stage',
                    'stages.parts.part',
                    'stages.rules',
                    'stages.stageScanTypes',
                ]);

            });

            if ($model) {
                // [Kiran-Designx | 2026-08-11] Description-only activity log (no field diffs)
                $this->activityLogService->record(
                    ActivityLogService::ACTION_UPDATED,
                    ActivityLogService::SUBJECT_PRODUCTION_MODEL,
                    (int) $model->id,
                    $model->name,
                    'Production model updated',
                    $request
                );
            }

            return $model;

        } catch (Exception $e) {
            return ApiResponse::error($e->getMessage(), 500);
        }
    }

    public function getProductionModels($request)
    {
        $data = $this->repo->getProductionModels($request);

        $records = $data['models']->map(function ($model) {

            return [
                'id'           => $model->id,
                'company_id'   => $model->company_id,
                'name'         => $model->name,
                'base_code'    => $model->base_code,
                'erp_code'     => $model->erp_code,
                'kit_number'   => $model->kit_number,
                'inverter_code'=> $model->inverter_code,
                'ac_type_code' => $model->ac_type_code,
                'model_code_rating' => $model->model_code_rating,
                'item_no' => $model->item_no,
                'model_code' => $model->model_code,
                'wip_prefix' => $model->wip_prefix,
                'excel_serial_number_cell' => $model->excel_serial_number_cell,
                'excel_defect_rate_cell' => $model->excel_defect_rate_cell,
                'elt_excel_serial_number_cell' => $model->elt_excel_serial_number_cell,
                'elt_excel_defect_rate_cell' => $model->elt_excel_defect_rate_cell,
                // [Kiran-Designx | 2026-07-01] Expose generation type so frontend can show correct serial flow
                'customer_serial_generation_type' => $model->customer_serial_generation_type ?? 'standard',
                'material_type'=> $model->material_type,
                'status'       => $model->status,
                'created_at'   => $model->created_at,
                'updated_at'   => $model->updated_at,
                'brand'        => $model->brand,
                'stages'       => $model->stages->map(function ($stage) use ($model) {
                    $firstPrint = $stage->printConfigs->first();

                    return [
                        'id'              => $stage->id,
                        'stage_id'        => $stage->stage_id,
                        'stage_sequence'  => $stage->stage_sequence,
                        'is_final_stage'  => $stage->is_final_stage,
                        'is_wip_stage'    => $stage->is_wip_stage,
                        'allow_manual_unload' => (bool) ($stage->allow_manual_unload ?? false),
                        'scan_type'       => $stage->scan_type,
                        'scan_types'      => $stage->stageScanTypes->map(function ($st) {
                            return [
                                'id' => $st->id,
                                'scan_kind' => $st->scan_kind,
                                'printing_master_id' => $st->printing_master_id,
                                'printing_master_name' => optional($st->printingMaster)->name,
                                'source_model_stage_id' => $st->source_model_stage_id,
                                'sort_order' => $st->sort_order,
                            ];
                        })->values(),
                        'printing_master_id' => $firstPrint?->printing_master_id,
                        'printing_master_name' => optional($firstPrint?->printingMaster)->name,
                        'name'            => optional($stage->stage)->name,
                        'btw_file_name' => $stage->btw_file_name,
                        'btw_file_path' => $stage->btw_file_path,
                        'label_option'    => optional($stage->stage)->label_option,
                        'stage_code'      => optional($stage->stage)->stage_code,
                        'description'     => optional($stage->stage)->description,
                        'status'          => optional($stage->stage)->status,
                        'status_name'     => optional($stage->stage)->status_name,
                        'dependency_type' => optional($stage->stage)->dependency_type,
                        'dependency_type_name' => optional($stage->stage)->dependency_type_name,
                        'validation_type' => optional($stage->stage)->validation_type,
                        'validation_type_name' => optional($stage->stage)->validation_type_name,
                        'print_configs' => $stage->printConfigs->map(function ($pc) use ($model, $stage) {
                            return $this->mapPrintConfigForResponse($pc, (int) $model->id, $stage);
                        })->values(),
                        'rules'           => $stage->rules->map(function ($rule) {
                            return [
                                'id'             => $rule->id,
                                'parameter_key'  => $rule->parameter_key,
                                'rule_operator'  => $rule->rule_operator,
                                'rule_value'     => $rule->rule_value,
                                'rule_min_value' => $rule->rule_min_value,
                                'rule_max_value' => $rule->rule_max_value,
                            ];
                        })->values(),
                        'parts'           => $stage->parts->map(function ($part) {
                            return [
                                'id'                  => $part->id,
                                'part_id'             => $part->part_id,
                                'name'                => optional($part->part)->name,
                                'status'              => optional($part->part)->status,
                                'validation_pattern'  => $part->validation_pattern,
                            ];
                        })->values()
                    ];

                })->values()
            ];

        });

        return [
            'total'   => $data['total'],
            'offset'  => $data['offset'],
            'limit'   => $data['limit'],
            'records' => $records
        ];
    }

    public function getModel($id)
    {
        return $this->repo->getProductionModel($id);
    }

    public function deleteModel($id, ?Request $request = null)
    {
        $model = $this->repo->getProductionModel($id);
        $subjectLabel = $model?->name;

        $deleted = $this->repo->deleteProductionModel($id);

        if ($deleted) {
            // [Kiran-Designx | 2026-08-11] Description-only activity log (no field diffs)
            $this->activityLogService->record(
                ActivityLogService::ACTION_DELETED,
                ActivityLogService::SUBJECT_PRODUCTION_MODEL,
                (int) $id,
                $subjectLabel,
                'Production model deleted',
                $request
            );
        }

        return $deleted;
    }

    public function cloneModel($request, int $sourceId)
    {
        $user = $request->user();
        $name = trim((string) $request->input('name'));

        return $this->cloneService->clone($sourceId, $name, $user);
    }

    /**
     * @return array<string, mixed>
     */
    private function mapPrintConfigForResponse($pc, int $productionModelId, $stage): array
    {
        $printKind = $pc->print_kind ?? ModelStagePrintConfig::PRINT_KIND_NEW_LABEL;
        $item = [
            'id' => $pc->id,
            'print_kind' => $printKind,
            'serial_start_number' => $pc->serial_start_number,
            'printing_master_id' => $pc->printing_master_id,
            'printing_master_name' => optional($pc->printingMaster)->name,
            'source_model_stage_id' => $pc->source_model_stage_id,
            'source_printing_master_id' => $pc->source_printing_master_id,
            'source_printing_master_name' => optional($pc->sourcePrintingMaster)->name,
            'last_generated_serial_number' => null,
        ];

        if (
            $printKind !== ModelStagePrintConfig::PRINT_KIND_PREVIOUS_STAGE_LABEL
            && (int) ($pc->printing_master_id ?? 0) > 0
        ) {
            $serial = $this->lastGeneratedLabelSerialService->resolve(
                $productionModelId,
                (int) $pc->printing_master_id,
                (bool) $stage->is_wip_stage,
                (int) $stage->id
            );
            $item['last_generated_serial_number'] = $serial['last_sequence_serial_number'];
        }

        return $item;
    }
}