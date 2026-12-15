<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Services\ProductionModelService;
use App\Helpers\ApiResponse;
use Illuminate\Validation\Rule;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Log;
use App\Models\ProductionModel;
use App\Models\ModelStage;
use App\Models\ModelStagePart;
use App\Models\ModelStagePrintConfig;
use App\Models\ModelStageScanType;
use App\Models\StageValidationRule;
use App\Services\StageConfigSyncService;
use App\Services\ActivityLogService;
use Illuminate\Support\Facades\DB;

class ProductionModelController extends Controller
{
    protected $modelService;

    public function __construct(
        ProductionModelService $modelService,
        protected StageConfigSyncService $stageConfigSyncService,
        protected ActivityLogService $activityLogService
    ) {
        $this->modelService = $modelService;
    }

    public function store(Request $request)
    {
        if ($error = $this->validateModel($request)) {
            return $error;
        }

        $result = $this->modelService->createModel($request);

        return ApiResponse::success($result,"Model created successfully");
    }
    public function update(Request $request,$id)
    {
        if ($error = $this->validateModel($request, $id)) {
            return $error;
        }

        $model = $this->modelService->updateModel($request,$id);

        if(!$model){
            return ApiResponse::error("Model not found",404);
        }

        return ApiResponse::success($model,"Model updated successfully");
    }
    private function modelValidationRules(Request $request,?int $ignoreId = null): array
    {
        return [
            'name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('production_models')
                    ->where(function ($query) use ($request) {
                        return $query->where('company_id', $request->company_id)
                                    ->whereNull('deleted_at');
                    })
                    ->ignore($ignoreId),
            ],
            'brand_id'     => 'required|exists:brands,id',
            // [Kiran-Designx | 2026-07-01] model_code is now required — used for Excel upload MaterialCode validation
            'model_code'   => 'required|string|max:255',
            'wip_prefix'   => 'nullable|string|max:255',
            'excel_serial_number_cell' => 'nullable|string|max:20',
            'excel_defect_rate_cell' => 'nullable|string|max:20',
            'elt_excel_serial_number_cell' => 'nullable|string|max:20',
            'elt_excel_defect_rate_cell' => 'nullable|string|max:20',
            // [Kiran-Designx | 2026-07-01] customer_serial_generation_type controls standard vs excel-upload serial flow
            'customer_serial_generation_type' => 'nullable|in:standard,excel_upload',
            'stages'       => 'nullable|array',
            'stages.*.stage_id'       => 'required|exists:stages,id',
            'stages.*.stage_sequence' => 'nullable|integer|min:1',
            'stages.*.is_final_stage' => 'nullable|boolean',
            'stages.*.is_last_stage'  => 'nullable|boolean',
            'stages.*.is_wip_stage'   => 'nullable|boolean',
        ];
    }

    private function validateModel(Request $request, ?int $ignoreId = null)
    {
        // Step 1: Validate top-level fields + stages as JSON string
        $validator = Validator::make($request->all(), $this->modelValidationRules($request,$ignoreId));

        if ($validator->fails()) {
            return ApiResponse::error(
                $validator->errors()->first(),
                422,
                $validator->errors()
            );
        }
        
        if (empty($request->stages)) {
            $stages = null;
        } elseif (is_array($request->stages)) {
            $stages = empty($request->stages) ? null : $request->stages;
        } else {
            $stages = json_decode($request->stages, true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                return ApiResponse::error("Invalid stages JSON format", 422);
            }
        }

        if($stages)
        {
            // Step 3: Only one stage can be marked as final
            $finalStages = collect($stages)->where('is_final_stage', true)->count();
            if ($finalStages > 1) {
                return ApiResponse::error("Only one stage can be marked as final.", 422);
            }
            $wipStages = collect($stages)->where('is_wip_stage', true)->count();
            if ($wipStages > 1) {
                return ApiResponse::error("Only one stage can be marked as WIP stage.", 422);
            }

            // Merge decoded stages back into request
            $request->merge(['stages' => $stages]);
        }

        return null;
    }

    public function getStageConfiguration($model_stage_id)
    {
        try {
            $stage = ModelStage::with([
                'stage:id,name',
                // [Kiran-Designx | 2026-07-01] Load customer_serial_generation_type so frontend can toggle Excel upload UI
                'productionModel:id,name,customer_serial_generation_type',
                'stageScanTypes',
                'parts.part:id,name',
                'parts.alternatePart:id,name',
                'rules',
                'printConfigs.printingMaster',
                'printConfigs.sourcePrintingMaster',
            ])->find($model_stage_id);

            if (!$stage) {
                return ApiResponse::error("Stage configuration not found", 404);
            }

            $data = [
                'model_stage_id' => $stage->id,
                'stage_sequence' => $stage->stage_sequence,
                'is_final_stage' => $stage->is_final_stage,
                'is_last_stage' => $stage->is_final_stage,
                'is_wip_stage' => $stage->is_wip_stage,
                'allow_manual_unload' => (bool) ($stage->allow_manual_unload ?? false),
                // [Kiran-Designx | 2026-07-14] MQTT Validation Type — manual (default) or automatic
                'mqtt_validation_type' => in_array(
                    strtolower((string) ($stage->mqtt_validation_type ?? ModelStage::MQTT_VALIDATION_TYPE_MANUAL)),
                    [ModelStage::MQTT_VALIDATION_TYPE_MANUAL, ModelStage::MQTT_VALIDATION_TYPE_AUTOMATIC],
                    true
                )
                    ? strtolower((string) $stage->mqtt_validation_type)
                    : ModelStage::MQTT_VALIDATION_TYPE_MANUAL,
                'stage_name' => $stage->stage?->name,
                'model_name' => $stage->productionModel?->name,
                // [Kiran-Designx | 2026-07-01] Exposed so frontend shows Excel upload UI vs serial start input
                'production_model_id' => $stage->production_model_id,
                'customer_serial_generation_type' => $stage->productionModel?->customer_serial_generation_type ?? 'standard',
                'scan_types' => $stage->stageScanTypes->map(function ($scanType) {
                    return [
                        'scan_type_id'       => $scanType->id,
                        'printing_master_id' => $scanType->printing_master_id,
                        'source_stage_id'    => $scanType->source_model_stage_id,
                        'scan_type'          => $scanType->scan_kind,
                    ];
                })->values(),
                'parts' => $stage->parts->map(function ($part) {
                    return [
                        'part_row_id' => $part->id,
                        'part_id'     => $part->part_id,
                        'alternate_part_id' => $part->alternate_part_id,
                        'is_required' => true,
                    ];
                })->values(),
                'mqtt_rules' => $stage->rules->map(function ($rule) {
                    return [
                        'rule_name'      => $rule->id,
                        'rule_parameter' => $rule->parameter_key,
                        'rule_operator'  => $rule->rule_operator ?? '==',
                        'rule_value'     => $rule->rule_value,
                        'rule_min_value' => $rule->rule_min_value,
                        'rule_max_value' => $rule->rule_max_value,
                    ];
                })->values(),
                'printing_configs' => $stage->printConfigs->map(function ($printConfig) {
                    return [
                        'id' => $printConfig->id,
                        'print_kind' => $printConfig->print_kind ?? ModelStagePrintConfig::PRINT_KIND_NEW_LABEL,
                        'printing_master_id' => $printConfig->printing_master_id,
                        'serial_start_number' => $printConfig->serial_start_number,
                        'source_model_stage_id' => $printConfig->source_model_stage_id,
                        'source_printing_master_id' => $printConfig->source_printing_master_id,
                        'printing_master_name' => optional($printConfig->printingMaster)->name,
                        'source_printing_master_name' => optional($printConfig->sourcePrintingMaster)->name,
                    ];
                })->values(),
            ];

            return ApiResponse::success($data, "Stage configuration fetched");
        } catch (\Exception $e) {
            return ApiResponse::error($e->getMessage(), 500);
        }
    }

    public function saveStageConfiguration(Request $request, $model_stage_id)
    {
        $stage = ModelStage::find($model_stage_id);
        if (!$stage) {
            return ApiResponse::error("Stage configuration not found", 404);
        }

        if (filter_var($request->input('settings_only'), FILTER_VALIDATE_BOOLEAN)) {
            $settingsValidator = Validator::make($request->all(), [
                'allow_manual_unload' => 'required|boolean',
            ]);

            if ($settingsValidator->fails()) {
                return ApiResponse::error(
                    $settingsValidator->errors()->first(),
                    422,
                    $settingsValidator->errors()
                );
            }

            $stage->update([
                'allow_manual_unload' => $request->boolean('allow_manual_unload'),
            ]);

            // [Kiran-Designx | 2026-08-11] Description-only activity log (no field diffs)
            $this->activityLogService->record(
                ActivityLogService::ACTION_UPDATED,
                ActivityLogService::SUBJECT_MODEL_STAGE_CONFIG,
                (int) $stage->id,
                $stage->stage?->name,
                'Stage settings updated',
                $request,
                ['production_model_id' => (int) $stage->production_model_id]
            );

            return ApiResponse::success(null, "Stage settings saved");
        }

        $validator = Validator::make($request->all(), [
            'scan_types' => 'nullable|array',
            'scan_types.*.scan_id' => 'nullable|integer',
            'scan_types.*.printing_master_id' => 'nullable|integer|exists:printing_masters,id',
            'scan_types.*.source_stage_id' => 'nullable|integer|exists:model_stages,id',
            'scan_types.*.scan_type' => 'nullable|string|in:no_scan,previous_stage_label,wip_scan',

            'parts' => 'nullable|array',
            'parts.*.part_row_id' => 'nullable|integer',
            'parts.*.part_id' => 'required_with:parts|integer|exists:parts,id',
            'parts.*.alternate_part_id' => 'nullable|integer|exists:parts,id',
            'parts.*.is_required' => 'nullable|boolean',

            'mqtt_rules' => 'nullable|array',
            'mqtt_rules.*.rule_id' => 'nullable|integer',
            'mqtt_rules.*.rule_name' => 'nullable|string',
            'mqtt_rules.*.rule_parameter' => 'required_with:mqtt_rules|string',
            'mqtt_rules.*.rule_operator' => 'nullable|string|in:==,!=,>,>=,<,<=,between',
            'mqtt_rules.*.rule_value' => 'nullable|string',
            'mqtt_rules.*.rule_min_value' => 'nullable|string',
            'mqtt_rules.*.rule_max_value' => 'nullable|string',

            // [Kiran-Designx | 2026-07-14] Persist MQTT Validation Type with stage configuration
            'mqtt_validation_type' => 'nullable|string|in:manual,automatic',

            'printing_configs' => 'nullable|array',
            'printing_configs.*.print_config_id' => 'nullable|integer',
            'printing_configs.*.print_kind' => 'nullable|string|in:new_label,previous_stage_label',
            'printing_configs.*.printing_master_id' => 'nullable|integer|exists:printing_masters,id',
            'printing_configs.*.source_stage_id' => 'nullable|integer|exists:model_stages,id',
            'printing_configs.*.source_printing_master_id' => 'nullable|integer|exists:printing_masters,id',
            'printing_configs.*.serial_start_number' => ['nullable', 'string', 'max:64', 'regex:/^\d+$/'],
        ]);

        if ($validator->fails()) {
            return ApiResponse::error(
                $validator->errors()->first(),
                422,
                $validator->errors()
            );
        }

        $payload = $validator->validated();

        foreach ($payload['printing_configs'] ?? [] as $index => $printConfig) {
            $printKind = strtolower(trim((string) ($printConfig['print_kind'] ?? ModelStagePrintConfig::PRINT_KIND_NEW_LABEL)));
            if ($printKind === ModelStagePrintConfig::PRINT_KIND_PREVIOUS_STAGE_LABEL) {
                if (empty($printConfig['source_stage_id']) || empty($printConfig['source_printing_master_id'])) {
                    return ApiResponse::error(
                        'Prior stage and printing type are required when reusing a label.',
                        422
                    );
                }
            } elseif (empty($printConfig['printing_master_id'])) {
                return ApiResponse::error(
                    'Printing type is required for new label nomenclature.',
                    422
                );
            }
        }

        // Suppress the per-row observer syncs that fire for every delete/create inside
        // the transaction. Without this, each individual model event would trigger a full
        // syncWipLabelStageChecksForStage (× 4 methods in the observer = dozens of redundant
        // syncs on partial/uncommitted data). The single syncAll() call after commit handles
        // everything correctly in one pass.
        StageConfigSyncService::suppressSync();
        DB::beginTransaction();
        try {
            // [Kiran-Designx | 2026-07-14] Save MQTT Validation Type on the model stage row
            if (array_key_exists('mqtt_validation_type', $payload)) {
                $mqttValidationType = strtolower(trim((string) ($payload['mqtt_validation_type'] ?? ModelStage::MQTT_VALIDATION_TYPE_MANUAL)));
                if (! in_array($mqttValidationType, [ModelStage::MQTT_VALIDATION_TYPE_MANUAL, ModelStage::MQTT_VALIDATION_TYPE_AUTOMATIC], true)) {
                    $mqttValidationType = ModelStage::MQTT_VALIDATION_TYPE_MANUAL;
                }
                $stage->update([
                    'mqtt_validation_type' => $mqttValidationType,
                ]);
            }

            // Upsert ModelStageScanType: update existing rows (by id), insert new ones,
            // and delete any that were removed — preserving IDs so downstream references stay valid.
            $incomingScanTypes = $payload['scan_types'] ?? [];
            $keptScanIds = collect($incomingScanTypes)
                ->map(fn ($r) => isset($r['scan_id']) && (int) $r['scan_id'] > 0 ? (int) $r['scan_id'] : null)
                ->filter()
                ->values()
                ->all();

            $deleteScanQuery = ModelStageScanType::where('model_stage_id', $stage->id);
            if (!empty($keptScanIds)) {
                $deleteScanQuery->whereNotIn('id', $keptScanIds);
            }
            $deleteScanQuery->delete();

            $sortOrder = 0;
            foreach ($incomingScanTypes as $row) {
                $scanType = strtolower(trim((string) ($row['scan_type'] ?? '')));
                if ($scanType === 'wip_scan') {
                    $scanType = ModelStageScanType::KIND_PREVIOUS_STAGE_LABEL;
                }
                if (!in_array($scanType, [ModelStageScanType::KIND_NO_SCAN, ModelStageScanType::KIND_PREVIOUS_STAGE_LABEL], true)) {
                    $scanType = ModelStageScanType::KIND_NO_SCAN;
                }

                $scanData = [
                    'model_stage_id'       => $stage->id,
                    'printing_master_id'   => $row['printing_master_id'] ?? null,
                    'source_model_stage_id' => $row['source_stage_id'] ?? null,
                    'scan_kind'            => $scanType,
                    'sort_order'           => $sortOrder++,
                ];

                $scanId = isset($row['scan_id']) ? (int) $row['scan_id'] : 0;
                if ($scanId > 0) {
                    ModelStageScanType::where('id', $scanId)
                        ->where('model_stage_id', $stage->id)
                        ->update(array_diff_key($scanData, ['model_stage_id' => true]));
                } else {
                    ModelStageScanType::create($scanData);
                }
            }

            // Upsert ModelStagePart: update existing rows (by id), insert new ones,
            // and soft-delete any that were removed — preserving IDs for downstream references.
            $incomingParts = $payload['parts'] ?? [];
            $keptPartIds = collect($incomingParts)
                ->map(fn ($r) => isset($r['part_row_id']) && (int) $r['part_row_id'] > 0 ? (int) $r['part_row_id'] : null)
                ->filter()
                ->values()
                ->all();

            $deletePartQuery = ModelStagePart::where('model_stage_id', $stage->id);
            if (!empty($keptPartIds)) {
                $deletePartQuery->whereNotIn('id', $keptPartIds);
            }
            $deletePartQuery->forceDelete();

            foreach ($incomingParts as $part) {
                $partRowId = isset($part['part_row_id']) ? (int) $part['part_row_id'] : 0;
                $alternatePartId = ! empty($part['alternate_part_id'])
                    ? (int) $part['alternate_part_id']
                    : null;

                if ($partRowId > 0) {
                    ModelStagePart::where('id', $partRowId)
                        ->where('model_stage_id', $stage->id)
                        ->update([
                            'part_id' => $part['part_id'],
                            'alternate_part_id' => $alternatePartId,
                        ]);
                } else {
                    ModelStagePart::create([
                        'company_id'     => $stage->company_id,
                        'model_stage_id' => $stage->id,
                        'part_id'        => $part['part_id'],
                        'alternate_part_id' => $alternatePartId,
                    ]);
                }
            }

            // Upsert StageValidationRules: update existing rows (by id), insert new ones,
            // and delete any that were removed — without changing IDs of surviving rules so
            // that wip_label_stage_checks reference_keys (mqtt:<id>) stay valid.
            $incomingMqttRules = $payload['mqtt_rules'] ?? [];
            $keptRuleIds = collect($incomingMqttRules)
                ->map(fn ($r) => isset($r['rule_id']) && (int) $r['rule_id'] > 0 ? (int) $r['rule_id'] : null)
                ->filter()
                ->values()
                ->all();

            // Delete rules that are no longer in the submitted list.
            $deleteQuery = StageValidationRule::where('model_stage_id', $stage->id);
            if (!empty($keptRuleIds)) {
                $deleteQuery->whereNotIn('id', $keptRuleIds);
            }
            $deleteQuery->delete();

            foreach ($incomingMqttRules as $rule) {
                $operator = $rule['rule_operator'] ?? '==';
                $ruleData = [
                    'model_stage_id' => $stage->id,
                    'parameter_key'  => $rule['rule_parameter'],
                    'rule_operator'  => $operator,
                    'rule_value'     => $operator === 'between' ? null : ($rule['rule_value'] ?? null),
                    'rule_min_value' => $operator === 'between' ? ($rule['rule_min_value'] ?? ($rule['rule_value'] ?? null)) : null,
                    'rule_max_value' => $operator === 'between' ? ($rule['rule_max_value'] ?? null) : null,
                ];

                $ruleId = isset($rule['rule_id']) ? (int) $rule['rule_id'] : 0;
                if ($ruleId > 0) {
                    // Update the existing row — model_stage_id is intentionally excluded from
                    // the update set since it cannot change and is only used for the WHERE guard.
                    StageValidationRule::where('id', $ruleId)
                        ->where('model_stage_id', $stage->id)
                        ->update(array_diff_key($ruleData, ['model_stage_id' => true]));
                } else {
                    StageValidationRule::create($ruleData);
                }
            }

            // Upsert ModelStagePrintConfig: update existing rows (by id), insert new ones,
            // and delete any that were removed — preserving IDs for downstream references.
            $incomingPrintConfigs = $payload['printing_configs'] ?? [];
            $keptPrintConfigIds = collect($incomingPrintConfigs)
                ->map(fn ($r) => isset($r['print_config_id']) && (int) $r['print_config_id'] > 0 ? (int) $r['print_config_id'] : null)
                ->filter()
                ->values()
                ->all();

            $deletePrintQuery = ModelStagePrintConfig::where('model_stage_id', $stage->id);
            if (!empty($keptPrintConfigIds)) {
                $deletePrintQuery->whereNotIn('id', $keptPrintConfigIds);
            }
            $deletePrintQuery->delete();

            foreach ($incomingPrintConfigs as $printConfig) {
                $printKind = strtolower(trim((string) ($printConfig['print_kind'] ?? ModelStagePrintConfig::PRINT_KIND_NEW_LABEL)));
                if (!in_array($printKind, [ModelStagePrintConfig::PRINT_KIND_NEW_LABEL, ModelStagePrintConfig::PRINT_KIND_PREVIOUS_STAGE_LABEL], true)) {
                    $printKind = ModelStagePrintConfig::PRINT_KIND_NEW_LABEL;
                }

                $printData = $printKind === ModelStagePrintConfig::PRINT_KIND_PREVIOUS_STAGE_LABEL
                    ? [
                        'model_stage_id'           => $stage->id,
                        'print_kind'               => $printKind,
                        'printing_master_id'       => null,
                        'serial_start_number'      => null,
                        'source_model_stage_id'    => $printConfig['source_stage_id'] ?? null,
                        'source_printing_master_id' => $printConfig['source_printing_master_id'] ?? null,
                    ]
                    : [
                        'model_stage_id'           => $stage->id,
                        'print_kind'               => $printKind,
                        'printing_master_id'       => $printConfig['printing_master_id'],
                        'serial_start_number'      => $printConfig['serial_start_number'] ?? '1',
                        'source_model_stage_id'    => null,
                        'source_printing_master_id' => null,
                    ];

                $printConfigId = isset($printConfig['print_config_id']) ? (int) $printConfig['print_config_id'] : 0;
                if ($printConfigId > 0) {
                    ModelStagePrintConfig::where('id', $printConfigId)
                        ->where('model_stage_id', $stage->id)
                        ->update(array_diff_key($printData, ['model_stage_id' => true]));
                } else {
                    ModelStagePrintConfig::create($printData);
                }
            }

            DB::commit();
            StageConfigSyncService::resumeSync();
            $this->stageConfigSyncService->syncAll((int) $stage->id);

            // [Kiran-Designx | 2026-08-11] Description-only activity log (no field diffs)
            $this->activityLogService->record(
                ActivityLogService::ACTION_UPDATED,
                ActivityLogService::SUBJECT_MODEL_STAGE_CONFIG,
                (int) $stage->id,
                $stage->stage?->name,
                'Stage configuration updated',
                $request,
                ['production_model_id' => (int) $stage->production_model_id]
            );

            return ApiResponse::success(null, "Stage configuration saved");
        } catch (\Exception $e) {
            DB::rollBack();
            StageConfigSyncService::resumeSync();
            return ApiResponse::error($e->getMessage(), 500);
        }
    }

    public function index(Request $request)
    {
        try{
            $models = $this->modelService->getProductionModels($request);
            return ApiResponse::success($models,"Model list fetched");
        }catch(\Exception $e){
            return ApiResponse::error($e->getMessage(),500);
        }
    }

    public function details($id)
    {
        $model = $this->modelService->getModel($id);

        if(!$model){
            return ApiResponse::error("Model not found",404);
        }

        return ApiResponse::success($model,"Model fetched");
    }

    public function delete(Request $request, $id)
    {
        $deleted = $this->modelService->deleteModel($id, $request);
        if(!$deleted){
            return ApiResponse::error("Model not found",404);
        }
        return ApiResponse::success(null,"Model deleted successfully");
    }

    public function changeStatus(Request $request, $id)
    {
        try {
            $model = ProductionModel::find($id);
            if (! $model) {
                return ApiResponse::error('Model not found', 404);
            }

            $validator = Validator::make($request->all(), [
                'status' => 'required|in:1,0',
            ]);

            if ($validator->fails()) {
                return ApiResponse::error(
                    $validator->errors()->first(),
                    422,
                    $validator->errors()
                );
            }

            $model->update(['status' => (int) $request->status]);

            return ApiResponse::success(
                ['id' => $model->id, 'status' => $model->status],
                'Model status changed successfully'
            );
        } catch (\Exception $e) {
            return ApiResponse::error($e->getMessage(), 500);
        }
    }

    public function clone(Request $request, $id)
    {
        $user = $request->user();
        $validator = Validator::make($request->all(), [
            'name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('production_models')
                    ->where(function ($query) use ($user) {
                        return $query->where('company_id', $user->company_id)
                            ->whereNull('deleted_at');
                    }),
            ],
        ]);

        if ($validator->fails()) {
            return ApiResponse::error(
                $validator->errors()->first(),
                422,
                $validator->errors()
            );
        }

        try {
            $model = $this->modelService->cloneModel($request, (int) $id);

            return ApiResponse::success($model, 'Model cloned successfully');
        } catch (\InvalidArgumentException $e) {
            return ApiResponse::error('Model not found', 404);
        } catch (\Exception $e) {
            return ApiResponse::error($e->getMessage(), 500);
        }
    }

    public function uploadBtwFile(Request $request)
    {
        try{
            $validator = Validator::make($request->all(), [
                'btw_file' => 'required|file|max:20480',//20mb
            ]);

            if ($validator->fails()) {
                return ApiResponse::error(
                    $validator->errors()->first(),
                    422,
                    $validator->errors()
                );
            }

            $file = $request->file('btw_file');
            $filename = uniqid() . '.' . $file->getClientOriginalExtension();
            $btwPath = $file->storeAs('btw_files', $filename, 'public');

            $data = [
                'btw_file_name' => $filename,
                'btw_file_path' => $btwPath,
                'btw_file_url' => url('storage/' . $btwPath) //url showing 403 Forbidden
            ];

            return ApiResponse::success($data,"BTW file uploaded successfully");

        }catch(\Exception $e){
            return ApiResponse::error($e->getMessage(),500);
        }
    }
}