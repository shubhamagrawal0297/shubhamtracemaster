<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Http\Request;
use App\Models\Stage;
use App\Models\Part;
use App\Models\PartCategory;
use App\Models\Line;
use App\Models\ProductionModel;
use App\Models\ModelStage;
use App\Models\ProductionPlanning;
use App\Helpers\ApiResponse;
use App\Models\Brand;
use App\Models\StageValidationRule;
use App\Models\PrintingMaster;
use App\Models\PrintingCategory;
use App\Models\NomenclatureField;
use App\Models\ModelStageScanType;
use App\Models\ModelStagePrintConfig;
use App\Services\LastGeneratedLabelSerialService;

class ConfigController extends Controller
{

    public function stages()
    {
        try{
            $data = Stage::select('id','name', 'status', 'label_option', 'validation_type' , 'dependency_type','printing_category_id')
                            ->orderBy('name')
                            ->where('status',1)
                            ->get();
            if($data->isEmpty()){
                return ApiResponse::error("No stages found",404);
            }
            return ApiResponse::success($data,"Stages fetched");
        }
        catch(Exception $e){
            return ApiResponse::error($e->getMessage(),500);
        }
    }

    public function partCategories()
    {
        try{
            $data = PartCategory::select('id','name')
                            ->orderBy('name')
                            ->where('status',1)
                            ->get();
            if($data->isEmpty()){
                return ApiResponse::error("No part categories found",404);
            }
            return ApiResponse::success($data,"Part categories fetched");
        }
        catch(Exception $e){
            return ApiResponse::error($e->getMessage(),500);
        }
    }

    public function parts(Request $request)
    {
        try{
            $query = Part::select('id','name','erp_code')
                            ->orderBy('name')
                            ->where('status',1);

            if ($request->filled('part_category_id')) {
                $query->where('part_category_id', $request->part_category_id);
            }

            $data = $query->get();
            if($data->isEmpty()){
                return ApiResponse::error("No parts found",404);
            }
            return ApiResponse::success($data,"Parts fetched");
        }
        catch(Exception $e){
            return ApiResponse::error($e->getMessage(),500);
        }
    }


    public function lines()
    {
        try{
            $data = Line::select('id','name')
                            ->orderBy('name')
                            ->where('status',1)
                            ->get();
            if($data->isEmpty()){
                return ApiResponse::error("No lines found",404);
            }
            return ApiResponse::success($data,"Lines fetched");
        }
        catch(Exception $e){
            return ApiResponse::error($e->getMessage(),500);
        }
    }

    // [Kiran-Designx | 2026-08-05] Optional brand_id filter; include brand_id for dispatch multi-model UI
    public function models(Request $request)
    {
        try{
            $query = ProductionModel::select('id','name','brand_id')
                            ->orderBy('name')
                            ->where('status',1);

            if ($request->filled('brand_id')) {
                $query->where('brand_id', (int) $request->brand_id);
            }

            $data = $query->get();
            if($data->isEmpty()){
                return ApiResponse::error("No models found",404);
            }
            return ApiResponse::success($data,"Models fetched");
        }
        catch(Exception $e){
            return ApiResponse::error($e->getMessage(),500);
        }
    }

    public function dependencyTypes()
    {
        $data = Stage::dependencyTypes();
        return ApiResponse::success($data,"Dependency types fetched");
    }
    
    public function validationTypes()
    {
        $data = Stage::validationTypes();
        return ApiResponse::success($data,"Validation types fetched");
    }

    public function scanTypes()
    {
        return ApiResponse::success(ModelStage::scanTypes(), "Scan types fetched");
    }

    public function productionPlanningStatus()
    {
        $statuses = collect(ProductionPlanning::statuslist())->map(function ($label, $value) {
            return [
                'value' => $value,
                'label' => $label
            ];
        })->values();
        return ApiResponse::success($statuses,"Production planning status fetched");
    }

    public function productionPlannings()
    {
        try {
            $data = ProductionPlanning::with([
                    'line:id,name',
                    'production_model:id,name',
                    'production_model.stages.stage:id,name',
                ])
                ->withCount('wipLabels') // ✅ IMPORTANT
                ->where('status', 1)
                ->whereHas('production_model')
                ->orderBy('id', 'desc')
                ->get();

            if ($data->isEmpty()) {
                return ApiResponse::error("No production plannings found", 404);
            }

            $formatted = $data->map(function ($item) {

                $remaining = $item->quantity - $item->wip_labels_count;
                $model = $item->production_model;
                $stages = $model?->stages ?? collect();

                return [
                    'id' => (string) $item->id,
                    'name' => ($model->name ?? '') . ' - ' . ($item->line->name ?? ''),
                    'quantity' => $item->quantity,
                    'starting_sequence' => $item->starting_sequence,
                    'line_id' => $item->line_id,
                    'production_model_id' => $item->production_model_id,
                    'total_generated_wip' => $item->wip_labels_count,
                    'remaining_quantity' => $remaining,
                    'stages' => $stages->map(function ($stage) {
                        return [
                            'id' => $stage->stage?->id,
                            'name' => $stage->stage?->name,
                        ];
                    })->filter(fn ($stage) => !is_null($stage['id']))->values(),
                ];
            });

            return ApiResponse::success($formatted, "Production plannings fetched");

        } catch (\Exception $e) {
            return ApiResponse::error($e->getMessage(), 500);
        }
    }

    public function brands()
    {
        try{
            $data = Brand::select('id','name')
                            ->orderBy('name')
                            ->where('status',1)
                            ->get();
            if($data->isEmpty()){
                return ApiResponse::error("No brands found",404);
            }
            return ApiResponse::success($data,"Brands fetched");
        }
        catch(Exception $e){
            return ApiResponse::error($e->getMessage(),500);
        }
    }

    public function printingCategories()
    {
        try {
            $data = PrintingCategory::select('id','name')->where('status', 1)->get();

            return ApiResponse::success($data, "Priting category fetched successfully");

        } catch (\Exception $e) {
            return ApiResponse::error($e->getMessage(), 500);
        }
    }

    public function planningStages(Request $request, $id)
    {
        try {
            $data = ProductionPlanningStage::select('id','name')->where('status', 1)->where('production_planning_id', $id)->get();
            return ApiResponse::success($data, "Planning stages fetched successfully");

        } catch (\Exception $e) {
            return ApiResponse::error($e->getMessage(), 500);
        }
    }

    public function nomenclatureFields(Request $request)
    {
        try {

            $selectedCodes = [];
            $nomenclature = null;

            // ✅ If printing_master_id is passed
            if ($request->printing_master_id) {

                $printingMaster = PrintingMaster::select('nomenclature')
                    ->find($request->printing_master_id);

                if ($printingMaster && $printingMaster->nomenclature) {
                    $nomenclature = $printingMaster->nomenclature;
                    $selectedCodes = explode('-', $printingMaster->nomenclature);
                }
            }

            // ✅ Fetch fields
            $fields = NomenclatureField::select('id','name','code','column_key')
                ->where('status', 1)
                ->get()
                ->map(function ($item) use ($selectedCodes) {
                    $item->is_selected = in_array($item->code, $selectedCodes);
                    return $item;
                })
                // Keep default field order, but always place SSNO at the end.
                ->sortBy(static fn ($item) => strtoupper((string) $item->code) === 'SSNO' ? 1 : 0)
                ->values();

            // ✅ Final response structure
            $response = [
                'fields' => $fields,
                'other_data' => [
                    'nomenclature' => $nomenclature
                ]
            ];

            return ApiResponse::success($response, "Nomenclature fields fetched successfully");

        } catch (\Exception $e) {
            return ApiResponse::error($e->getMessage(), 500);
        }
    }

    /**
     * Bundled config for production model forms: material types, stages (with printing category and
     * printing_types per stage), parts, brands, validation operators.
     */
    public function productionModelConfigs(Request $request, LastGeneratedLabelSerialService $lastGeneratedLabelSerialService)
    {
        try {

            $materialType = [
                ['id' => 'matter', 'name' => 'Matter'],
                ['id' => 'non_matter', 'name' => 'Non Matter'],
                ['id' => 'regular', 'name' => 'Regular'],
            ];

            $stages = Stage::query()
                ->select([
                    'id',
                    'name',
                    'status',
                    'label_option',
                    'validation_type',
                    'dependency_type',
                    'printing_category_id',
                ])
                ->where('status', 1)
                ->orderBy('name')
                ->with([
                    'printingCategory' => static function ($query) {
                        $query->select(['id', 'name'])->where('status', 1);
                    },
                    'printingTypes' => static function ($query) {
                        $query->select(['id', 'name', 'printing_category_id', 'nomenclature'])
                            ->where('status', 1)
                            ->orderBy('name');
                    },
                ])
                ->get();

            $modelStageId = $request->filled('model_stage_id') ? (int) $request->input('model_stage_id') : null;
            $modelStageContext = null;
            if ($modelStageId > 0) {
                $modelStageContext = ModelStage::query()
                    ->select(['id', 'production_model_id', 'stage_id', 'is_wip_stage'])
                    ->find($modelStageId);
            }

            $stagesFormatted = $stages->map(function (Stage $stage) use ($modelStageContext, $lastGeneratedLabelSerialService) {
                $enrichPrintingTypes = $modelStageContext
                    && (int) $stage->id === (int) $modelStageContext->stage_id;

                return [
                    'id' => $stage->id,
                    'name' => $stage->name,
                    'status' => $stage->status,
                    'label_option' => $stage->label_option,
                    'validation_type' => $stage->validation_type,
                    'dependency_type' => $stage->dependency_type,
                    'printing_category_id' => $stage->printing_category_id,
                    'printing_category' => $stage->printingCategory
                        ? $stage->printingCategory->only(['id', 'name'])
                        : null,
                    'printing_types' => $stage->printingTypes
                        ->map(function (PrintingMaster $pt) use ($enrichPrintingTypes, $modelStageContext, $lastGeneratedLabelSerialService) {
                            $item = $pt->only([
                                'id',
                                'name',
                                'printing_category_id',
                                'nomenclature',
                            ]);

                            if ($enrichPrintingTypes) {
                                $serial = $lastGeneratedLabelSerialService->resolve(
                                    (int) $modelStageContext->production_model_id,
                                    (int) $pt->id,
                                    (bool) $modelStageContext->is_wip_stage,
                                    (int) $modelStageContext->id
                                );
                                $item['last_generated_serial_number'] = $serial['last_sequence_serial_number'];
                            }

                            return $item;
                        })
                        ->values()
                        ->all(),
                ];
            })->values()->all();

            $parts = Part::query()
                ->select(['id', 'name'])
                ->where('status', 1)
                ->orderBy('name')
                ->get();

            $brands = Brand::query()
                ->select(['id', 'name'])
                ->where('status', 1)
                ->orderBy('name')
                ->get();

            $operators = StageValidationRule::validationOperators();
            $availableScanTypes = $this->resolveAvailableScanTypesForModelStage($modelStageId);
            $availablePrintReuseOptions = $this->resolveAvailablePrintReuseOptionsForModelStage($modelStageId);

            $data = [
                'material_types' => $materialType,
                'scan_types' => ModelStage::scanTypes(),
                'available_scan_types' => $availableScanTypes,
                'available_print_reuse_options' => $availablePrintReuseOptions,
                'stages' => $stagesFormatted,
                'parts' => $parts,
                'brands' => $brands,
                'operators' => $operators,
            ];

            return ApiResponse::success($data, 'Production model configs fetched');
        } catch (\Exception $e) {
            return ApiResponse::error($e->getMessage(), 500);
        }
    }

    /**
     * Returns available scan types based on prior stage printing types
     * for the given model_stage_id. If missing/invalid, returns [].
     *
     * @return array<int, array<string, mixed>>
     */
    private function resolveAvailableScanTypesForModelStage(?int $modelStageId): array
    {
        if (! $modelStageId || $modelStageId <= 0) {
            return [];
        }

        $stage = ModelStage::query()->find($modelStageId);
        if (! $stage) {
            return [];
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

        $options = [];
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
                $options[] = [
                    'scan_kind' => ModelStageScanType::KIND_PREVIOUS_STAGE_LABEL,
                    'label' => $pmName.' — '.$stageLabel,
                    'printing_master_id' => $pmId,
                    'source_model_stage_id' => (int) $src->id,
                    'default' => false,
                ];
            }
        }

        // Ensure "No Scan" is always selectable when options are consumed by UI.
        array_unshift($options, [
            'scan_kind' => ModelStageScanType::KIND_NO_SCAN,
            'label' => 'No Scan',
            'printing_master_id' => null,
            'source_model_stage_id' => null,
            'default' => false,
        ]);

        return $options;
    }

    /**
     * Prior-stage print rows that can be reused on a later printing stage.
     *
     * @return array<int, array<string, mixed>>
     */
    private function resolveAvailablePrintReuseOptionsForModelStage(?int $modelStageId): array
    {
        if (! $modelStageId || $modelStageId <= 0) {
            return [];
        }

        $stage = ModelStage::query()->find($modelStageId);
        if (! $stage || $stage->is_wip_stage) {
            return [];
        }

        $productionModelId = (int) $stage->production_model_id;
        $currentSequence = (int) $stage->stage_sequence;

        $allStages = ModelStage::withoutGlobalScopes()
            ->where('production_model_id', $productionModelId)
            ->whereNull('deleted_at')
            ->with([
                'stage:id,name',
                'printConfigs' => fn ($q) => $q->orderBy('id')->with([
                    'printingMaster' => fn ($pm) => $pm->withoutGlobalScopes()->withTrashed(),
                    'sourcePrintingMaster' => fn ($pm) => $pm->withoutGlobalScopes()->withTrashed(),
                ]),
            ])
            ->orderBy('stage_sequence')
            ->get();

        $options = [];
        foreach ($allStages as $src) {
            if ((int) $src->stage_sequence >= $currentSequence) {
                continue;
            }
            $stageLabel = (string) ($src->stage?->name ?? 'Stage');
            foreach ($src->printConfigs as $pc) {
                $pmId = $this->resolvePrintConfigPrintingMasterIdForReuseListing($pc);
                if ($pmId <= 0) {
                    continue;
                }
                $pmName = (string) (
                    $pc->isReusePreviousStageLabel()
                        ? ($pc->sourcePrintingMaster?->name ?? 'Printing type')
                        : ($pc->printingMaster?->name ?? 'Printing type')
                );
                $options[] = [
                    'print_kind' => ModelStagePrintConfig::PRINT_KIND_PREVIOUS_STAGE_LABEL,
                    'label' => $pmName.' — '.$stageLabel,
                    'source_printing_master_id' => $pmId,
                    'source_model_stage_id' => (int) $src->id,
                    'printing_master_id' => $pmId,
                ];
            }
        }

        return $options;
    }

    private function resolvePrintConfigPrintingMasterIdForReuseListing(ModelStagePrintConfig $pc): int
    {
        if ($pc->isReusePreviousStageLabel()) {
            return (int) ($pc->source_printing_master_id ?? 0);
        }

        return (int) ($pc->printing_master_id ?? 0);
    }
}