<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\ProductionPlanning;
use App\Helpers\ApiResponse;
use Illuminate\Support\Facades\Validator;
use App\Models\ProductionModel;
use App\Models\Line;
use App\Models\ProductionPlanningStage;
use App\Models\ModelStage;
use App\Models\ProductionPlanningValidationMap;
use App\Services\ActivityLogService;
use App\Services\ProductionPlanningTraceMapService;
use App\Models\ProductionPlanningTraceMap;
use App\Models\WipLabel;
use App\Models\WipLabelStageCheck;
use App\Models\WipLabelStageCheckAttempt;
use App\Models\WipLabelStageHistory;
use App\Models\WipLabelScanLog;
use Illuminate\Support\Facades\DB;
use App\Models\CustomerLabel;
use App\Models\CustomerLabelExcelSerial;

class ProductionPlanningController extends Controller
{
    public function __construct(protected ActivityLogService $activityLogService)
    {
    }

    public function index(Request $request)
    {
        try {
            
            $search = $request->search;
            $limit = $request->limit ?? 10;
            $offset = $request->offset ?? 0;
            $statusFilter = $request->status_filter;
            $loggedInUser = auth()->user();

            $query = ProductionPlanning::select(
                    'id',
                    'production_model_id',
                    'line_id',
                    'quantity',
                    'pallet_size',
                    'starting_sequence',
                    'status',
                    'created_at'
                )
                ->whereHas('production_model', function ($q) {
                    $q->whereNull('deleted_at');
                })
                ->when($loggedInUser && (int) $loggedInUser->role_id === 3, function ($q) use ($loggedInUser) {
                    // Role 3 users can access only records from their assigned line.
                    $q->where('line_id', $loggedInUser->line_id);
                })
                ->when($statusFilter === 'active', function ($q) {
                    $q->where('status', 1);
                })
                ->when($statusFilter === 'inactive', function ($q) {
                    $q->where('status', '!=', 1);
                })
                ->with(['line:id,name', 'production_model:id,name'])
                ->when($search, function ($q) use ($search) {
                    $q->where(function ($sub) use ($search) {
                        $sub->where('quantity', 'like', "%{$search}%")
                            ->orWhere('starting_sequence', 'like', "%{$search}%")
                            ->orWhere('status', 'like', "%{$search}%")
                            ->orWhere('created_at', 'like', "%{$search}%")
                            ->orWhere('id', 'like', "{$search}");
                    })
                    ->orWhereHas('line', function ($l) use ($search) {
                        $l->where('name', 'like', "%{$search}%");
                    })
                    ->orWhereHas('production_model', function ($pm) use ($search) {
                        $pm->where('name', 'like', "%{$search}%");
                    });
                });

            $total = $query->count();

            $productionPlannings = $query->orderBy('id', 'desc')
                ->offset($offset)
                ->limit($limit)
                ->get();

            if ($loggedInUser && (int) $loggedInUser->role_id === 3) {
                $assignedStageId = $loggedInUser->stage_id !== null ? (int) $loggedInUser->stage_id : null;
                if ($assignedStageId !== null) {
                    $planningIds = $productionPlannings->pluck('id')->map(fn ($id) => (int) $id)->values()->all();

                    $assignedStageRows = ProductionPlanningTraceMap::query()
                        ->whereIn('production_planning_id', $planningIds)
                        ->where('stage_id', $assignedStageId)
                        ->orderBy('stage_sequence')
                        ->get(['production_planning_id', 'model_stage_id', 'stage_id', 'stage_name', 'is_wip_stage']);

                    $assignedStageByPlanning = [];
                    foreach ($assignedStageRows as $row) {
                        $pid = (int) $row->production_planning_id;
                        if (! isset($assignedStageByPlanning[$pid])) {
                            $assignedStageByPlanning[$pid] = [
                                'model_stage_id' => (int) $row->model_stage_id,
                                'stage_id' => (int) $row->stage_id,
                                'stage_name' => $row->stage_name,
                                'is_wip_stage' => (bool) $row->is_wip_stage,
                            ];
                        }
                    }

                    $generatedByPlanning = WipLabel::query()
                        ->whereIn('production_planning_id', $planningIds)
                        ->whereNull('deleted_at')
                        ->select('production_planning_id', DB::raw('COUNT(*) as total_generated'))
                        ->groupBy('production_planning_id')
                        ->pluck('total_generated', 'production_planning_id');

                    $assignedModelStageIds = collect($assignedStageByPlanning)
                        ->pluck('model_stage_id')
                        ->filter(fn ($id) => $id !== null)
                        ->unique()
                        ->values()
                        ->all();

                    $scannedRows = collect();
                    if (! empty($assignedModelStageIds)) {
                        $scannedRows = WipLabelStageCheck::query()
                            ->whereIn('production_planning_id', $planningIds)
                            ->whereIn('model_stage_id', $assignedModelStageIds)
                            ->whereNull('deleted_at')
                            ->select('production_planning_id', 'model_stage_id', 'wip_label_id')
                            ->groupBy('production_planning_id', 'model_stage_id', 'wip_label_id')
                            ->havingRaw('SUM(CASE WHEN status != 2 THEN 1 ELSE 0 END) = 0')
                            ->get();
                    }

                    $scannedByPlanAndStage = [];
                    foreach ($scannedRows as $row) {
                        $key = ((int) $row->production_planning_id) . ':' . ((int) $row->model_stage_id);
                        $scannedByPlanAndStage[$key] = ($scannedByPlanAndStage[$key] ?? 0) + 1;
                    }

                    $productionPlannings->transform(function ($plan) use (
                        $assignedStageByPlanning,
                        $generatedByPlanning,
                        $scannedByPlanAndStage
                    ) {
                        $pid = (int) $plan->id;
                        $stageMeta = $assignedStageByPlanning[$pid] ?? null;
                        if ($stageMeta === null) {
                            $plan->setAttribute('assigned_stage_metrics', null);
                            return $plan;
                        }

                        $plannedQty = (int) ($plan->quantity ?? 0);
                        $generated = (int) ($generatedByPlanning[$pid] ?? 0);
                        $modelStageId = (int) ($stageMeta['model_stage_id'] ?? 0);
                        $scannedKey = $pid . ':' . $modelStageId;
                        $scanned = (int) ($scannedByPlanAndStage[$scannedKey] ?? 0);
                        $actual = ! empty($stageMeta['is_wip_stage']) ? $generated : $scanned;

                        $plan->setAttribute('assigned_stage_metrics', [
                            'stage_id' => (int) ($stageMeta['stage_id'] ?? 0),
                            'stage_name' => $stageMeta['stage_name'] ?? null,
                            'model_stage_id' => $modelStageId,
                            'is_wip_stage' => (bool) ($stageMeta['is_wip_stage'] ?? false),
                            'planned_quantity' => $plannedQty,
                            'actual_quantity' => $actual,
                        ]);

                        return $plan;
                    });
                } else {
                    $productionPlannings->transform(function ($plan) {
                        $plan->setAttribute('assigned_stage_metrics', null);
                        return $plan;
                    });
                }
            }

            return ApiResponse::success([
                'total' => $total,
                'offset' => (int)$offset,
                'limit' => (int)$limit,
                'records' => $productionPlannings,
            ], $productionPlannings->isEmpty()
                ? 'No production plannings found'
                : 'Production plannings fetched successfully');
        } catch (\Exception $e) {
            return ApiResponse::error($e->getMessage(),500);
        }
    }

    public function store(Request $request)
    {
        try {

            $validator = Validator::make($request->all(),[
                'production_model_id' => 'required|exists:production_models,id',
                'line_id' => 'required|exists:lines,id',
                'quantity' => 'required|numeric|min:1',
                'pallet_size' => 'nullable|integer|min:0',
                'starting_sequence' => 'nullable|numeric|min:1'
            ]);

            if ($validator->fails()) {
                return ApiResponse::error(
                    $validator->errors()->first(),
                    422,
                    $validator->errors()
                );
            }

            $productionPlanning = ProductionPlanning::create([
                'production_model_id' => $request->production_model_id,
                'line_id' => $request->line_id,
                'quantity' => $request->quantity,
                'pallet_size' => $request->pallet_size ?? 0,
                'starting_sequence' => $request->starting_sequence,
                'company_id' => auth()->user()->company_id,
                'status' => 0, //In-active(Pending),1-Active(Approved),2-Completed , 3 : Pause , 4 : Stop
            ]);

            // Create production planning stages
            $model = ProductionModel::with('stages')->find($request->production_model_id);
            if ($model && $model->stages) {
                foreach ($model->stages as $stage) {
                    ProductionPlanningStage::create([
                        'production_planning_id' => $productionPlanning->id,
                        'model_stage_id' => $stage->id,
                        'status' => 1 //1: Active, 0: Inactive , 2 : Paused , 3 : Completed
                    ]);
                }
            }

            // [Kiran-Designx | 2026-09-16] Audit log for new production planning
            $this->activityLogService->record(
                ActivityLogService::ACTION_CREATED,
                ActivityLogService::SUBJECT_PRODUCTION_PLANNING,
                (int) $productionPlanning->id,
                $this->planningSubjectLabel($productionPlanning),
                'Production planning created',
                $request,
                [
                    'production_planning_id' => (int) $productionPlanning->id,
                    'production_model_id' => (int) $productionPlanning->production_model_id,
                    'line_id' => (int) $productionPlanning->line_id,
                    'quantity' => (int) $productionPlanning->quantity,
                    'status' => (int) $productionPlanning->status,
                ]
            );

            return ApiResponse::success($productionPlanning,"Production planning created successfully");
        } catch (\Exception $e) {
            return ApiResponse::error($e->getMessage(),500);
        }
    }

    public function details($id)
    {
        try {
            $productionPlanning = ProductionPlanning::with('production_model','line')->find($id);
            return ApiResponse::success($productionPlanning,"Production planning details fetched successfully");
        } catch (\Exception $e) {
            return ApiResponse::error($e->getMessage(),500);
        }
    }

    // [Kiran-Designx | 2026-09-08] Allow quantity extension (increase-only) on non-completed plannings; sync trace map for MQTT stations
    public function update(Request $request, $id)
    {
        try {
            
            $validator = Validator::make($request->all(),[
                'production_model_id' => 'required|exists:production_models,id',
                'line_id' => 'required|exists:lines,id',
                'quantity' => 'required|numeric|min:1',
                'pallet_size' => 'nullable|integer|min:0',
                'starting_sequence' => 'nullable|numeric|min:1'
            ]);
            if ($validator->fails()) {
                return ApiResponse::error(
                    $validator->errors()->first(),
                    422,
                    $validator->errors()
                );
            }

            $productionPlanning = ProductionPlanning::find($id);
            if(!$productionPlanning){
                return ApiResponse::error("Production planning not found",404);
            }

            $newQuantity = (int) $request->quantity;
            $currentQuantity = (int) $productionPlanning->quantity;
            $planningStatus = (int) $productionPlanning->status;

            if ($planningStatus === 2) {
                return ApiResponse::error(
                    'Quantity cannot be changed on a completed production planning.',
                    422
                );
            }

            if ($newQuantity < $currentQuantity) {
                return ApiResponse::error(
                    'Quantity can only be increased. Current planned quantity is '.$currentQuantity.'.',
                    422
                );
            }

            $productionPlanning->update([
                'production_model_id' => $request->production_model_id,
                'line_id' => $request->line_id,
                'quantity' => $newQuantity,
                'pallet_size' => $request->pallet_size ?? $productionPlanning->pallet_size ?? 0,
                'starting_sequence' => $request->starting_sequence ?? $productionPlanning->starting_sequence,
            ]);

            if ($newQuantity > $currentQuantity) {
                ProductionPlanningTraceMap::where('production_planning_id', $productionPlanning->id)
                    ->update(['planning_quantity' => $newQuantity]);
            }

            // [Kiran-Designx | 2026-09-16] Audit log for production planning field updates
            $this->activityLogService->record(
                ActivityLogService::ACTION_UPDATED,
                ActivityLogService::SUBJECT_PRODUCTION_PLANNING,
                (int) $productionPlanning->id,
                $this->planningSubjectLabel($productionPlanning),
                $newQuantity > $currentQuantity
                    ? sprintf('Production planning updated (quantity %d → %d)', $currentQuantity, $newQuantity)
                    : 'Production planning updated',
                $request,
                [
                    'production_planning_id' => (int) $productionPlanning->id,
                    'quantity_before' => $currentQuantity,
                    'quantity_after' => $newQuantity,
                ]
            );

            return ApiResponse::success($productionPlanning,"Production planning updated successfully");
        } catch (\Exception $e) {
            return ApiResponse::error($e->getMessage(),500);
        }
    }

    public function delete(Request $request, $id)
    {
        try {
            $productionPlanning = ProductionPlanning::find($id);
            if (! $productionPlanning) {
                return ApiResponse::error("Production planning not found", 404);
            }
            $subjectLabel = $this->planningSubjectLabel($productionPlanning);
            $productionPlanning->delete();
            ProductionPlanningStage::where('production_planning_id', $id)->delete();
            ProductionPlanningTraceMap::where('production_planning_id', $id)->delete();
            WipLabel::where('production_planning_id', $id)->delete();
            WipLabelStageHistory::where('production_planning_id', $id)->delete();
            // [Kiran-Designx | 2026-07-02] Before removing customer labels, free any excel serials
            // that were consumed by them so they become available for future production runs.
            $consumedLabelIds = CustomerLabel::where('production_planning_id', $id)->pluck('id');
            if ($consumedLabelIds->isNotEmpty()) {
                CustomerLabelExcelSerial::whereIn('consumed_customer_label_id', $consumedLabelIds)
                    ->update([
                        'is_consumed'               => false,
                        'consumed_customer_label_id' => null,
                        'consumed_at'               => null,
                    ]);
            }
            CustomerLabel::where('production_planning_id', $id)->delete();
            WipLabelStageCheck::where('production_planning_id', $id)->delete();
            WipLabelStageCheckAttempt::where('production_planning_id', $id)->delete();
            WipLabelScanLog::where('production_planning_id', $id)->delete();

            // [Kiran-Designx | 2026-09-16] Audit log for production planning deletion
            $this->activityLogService->record(
                ActivityLogService::ACTION_DELETED,
                ActivityLogService::SUBJECT_PRODUCTION_PLANNING,
                (int) $id,
                $subjectLabel,
                'Production planning deleted',
                $request
            );

            return ApiResponse::success($productionPlanning,"Production planning deleted successfully");
        } catch (\Exception $e) {
            return ApiResponse::error($e->getMessage(),500);
        }
    }

    // 0 : In-active(Pending),1-Active(Approved),2-Completed , 3 : Paused , 4 : Stop
    public function changeStatus(Request $request,$id){
        try {
            $validator = Validator::make($request->all(),[
                'status' => 'required|in:0,1,2,3,4',
                'quantity' => 'nullable|numeric|min:1',
            ]);
            if ($validator->fails()) {
                return ApiResponse::error(
                    $validator->errors()->first(),
                    422,
                    $validator->errors()
                );
            }
            $productionPlanning = ProductionPlanning::find($id);
            if(!$productionPlanning){
                return ApiResponse::error("Production planning not found",404);
            }

            if ((int) $request->status === 2) {
                return ApiResponse::error(
                    'Production planning cannot be marked completed manually. It is completed automatically when all stages are finished.',
                    422
                );
            }

            $oldStatus = (int) $productionPlanning->status;

            // [Kiran-Designx | 2026-10-07] Allow multiple active plannings for the same model and line (Improvement - Allow the same line and model to be activated.)
            $productionPlanning->update([
                'status' => $request->status,
                'quantity' => $request->quantity ?? $productionPlanning->quantity
            ]);

            // Update trace map planning status
            ProductionPlanningTraceMap::where('production_planning_id', $productionPlanning->id)
            ->update([
                'planning_status' => $request->status
            ]);
            //End Update trace map planning status

            // Start Rebuild trace-map history when production planning status becomes active (status = 1).
            if ((int) $request->status == 1) {
                app(ProductionPlanningTraceMapService::class)->rebuild(
                    (int) $productionPlanning->id
                );
            }
            //End Rebuild trace-map history

            // [Kiran-Designx | 2026-09-16] Audit log for manual production planning status change
            $newStatus = (int) $request->status;
            if ($oldStatus !== $newStatus) {
                $this->activityLogService->record(
                    ActivityLogService::ACTION_UPDATED,
                    ActivityLogService::SUBJECT_PRODUCTION_PLANNING,
                    (int) $productionPlanning->id,
                    $this->planningSubjectLabel($productionPlanning),
                    sprintf(
                        'Production planning status changed from %s to %s',
                        ProductionPlanning::statuslist()[$oldStatus] ?? (string) $oldStatus,
                        ProductionPlanning::statuslist()[$newStatus] ?? (string) $newStatus
                    ),
                    $request,
                    [
                        'production_planning_id' => (int) $productionPlanning->id,
                        'old_status' => $oldStatus,
                        'new_status' => $newStatus,
                        'change_type' => 'planning_status',
                    ]
                );
            }

            return ApiResponse::success($productionPlanning,"Production planning status changed successfully");
        } catch (\Exception $e) {
            return ApiResponse::error($e->getMessage(),500);
        }
    }

    public function getModelWithPlanningStages(Request $request)
    {
        try {

            $validator = Validator::make($request->all(),[
                'production_model_id' => 'required|exists:production_models,id',
                'production_planning_id' => 'nullable|exists:production_plannings,id',
            ]);
            if ($validator->fails()) {
                return ApiResponse::error(
                    $validator->errors()->first(),
                    422,
                    $validator->errors()
                );
            }

            $planningId = $request->production_planning_id;
            $modelId = $request->production_model_id;

            // ✅ Always get model
            $model = ProductionModel::with([
                'stages.stage',
                'stages.parts.part',
                'stages.rules',
                'stages.printConfigs' => fn($q) => $q->orderBy('id')
                    ->with(['printingMaster' => fn($pmQ) => $pmQ->withoutGlobalScopes()->withTrashed()]),
            ])->find($modelId);

            if (!$model) {
                return ApiResponse::error("Model not found", 404);
            }

            // ✅ Default empty collection
            $planningStages = collect();

            // ✅ If planning exists → fetch planning stages
            if ($planningId) {
                $planningStages = ProductionPlanningStage::where('production_planning_id', $planningId)
                    ->get()
                    ->keyBy('model_stage_id');
            }

            $loggedInUser = auth()->user();
            if (
                $planningId
                && $loggedInUser
                && (int) $loggedInUser->role_id === 3
            ) {
                $assignedStageId = $loggedInUser->stage_id;
                if ($assignedStageId === null) {
                    $model->setRelation('stages', collect());
                } else {
                    $filtered = $model->stages->filter(function ($modelStage) use ($assignedStageId) {
                        return (int) $modelStage->stage_id === (int) $assignedStageId;
                    });
                    $model->setRelation('stages', $filtered->values());
                }
            }

            // ✅ Merge model + planning
            $stages = $model->stages->map(function ($stage) use ($planningStages) {

                $planningData = $planningStages->get($stage->id);
                $primaryPm = $stage->printConfigs->first()?->printingMaster;

                return [
                    // ✅ ModelStage data
                    'id' => $stage->id,
                    'company_id' => $stage->company_id,
                    'production_model_id' => $stage->production_model_id,
                    'stage_id' => $stage->stage->id,
                    'model_stage_id' => $stage->model_stage_id,
                    'stage_sequence' => $stage->stage_sequence,
                    'stage_url' => $stage->stage_url,
                    'is_final_stage' => $stage->is_final_stage,
                    'is_wip_stage' => $stage->is_wip_stage,
                    'created_at' => $stage->created_at,
                    'updated_at' => $stage->updated_at,
                    'deleted_at' => $stage->deleted_at,

                    // ✅ Planning data (NULL if not exists)
                    'planning_status_data' => $planningData ? [
                        'id' => $planningData->id,
                        'status' => $planningData->status,
                        'status_name' => $planningData->status_name,
                    ] : null,

                    'printing_master' => $primaryPm ? [
                        'id' => $primaryPm->id,
                        'name' => $primaryPm->name,
                        'nomenclature' => $primaryPm->nomenclature,
                    ] : null,

                    // ✅ Same structure
                    'stage' => $stage->stage,
                    'parts' => $stage->parts ?? [],
                    'rules' => $stage->rules ?? [],
                ];
            });

            $modelArray = $model->toArray();
            $modelArray['stages'] = $stages;

            if ($planningId) {
                $planning = ProductionPlanning::withCount('wipLabels')->find($planningId);
                $wip_label_data = [
                    'total_generated_wip' => $planning->wip_labels_count,
                    'remaining_quantity' => $planning->quantity - $planning->wip_labels_count,
                    'planned_quantity' => $planning->quantity,
                ];
                $modelArray['wip_label_data'] = $wip_label_data;
            }

            return ApiResponse::success($modelArray, "Model with planning stages fetched successfully");

        } catch (\Exception $e) {
            return ApiResponse::error($e->getMessage(), 500);
        }
    }

    public function updatePlanningStageStatus(Request $request){
        try {
            $validator = Validator::make($request->all(),[
                'id' => 'required|exists:production_planning_stages,id',
                'status' => 'required|in:0,1,2,3',
            ]);
            if ($validator->fails()) {
                return ApiResponse::error(
                    $validator->errors()->first(),
                    422,
                    $validator->errors()
                );
            }
            $productionPlanningStage = ProductionPlanningStage::with([
                'stage.stage:id,name',
                'productionPlanning.production_model:id,name',
                'productionPlanning.line:id,name',
            ])->find($request->id);
            if(!$productionPlanningStage){
                return ApiResponse::error("Production planning stage not found",404);
            }

            $oldStageStatus = (int) $productionPlanningStage->status;

            $productionPlanningStage->update([
                'status' => $request->status
            ]);

            $nextPlanningStageStatus = (int) $request->status;
            $planningId = (int) $productionPlanningStage->production_planning_id;
            $modelStageId = (int) $productionPlanningStage->model_stage_id;

            // Sync station checks when stage activation flips:
            // inactive -> bypass all non-completed checks; active -> restore bypassed checks to pending.
            if ($nextPlanningStageStatus === 0) {
                WipLabelStageCheck::query()
                    ->where('production_planning_id', $planningId)
                    ->where('model_stage_id', $modelStageId)
                    ->where('status', '!=', WipLabelStageCheck::STATUS_PASSED)
                    ->update(['status' => WipLabelStageCheck::STATUS_BYPASS]);
            } elseif ($nextPlanningStageStatus === 1) {
                // [Kiran-Designx | 2026-08-07] Keep bypass for WIPs already past this stage so re-activate does not force re-scan
                $currentSequence = (int) (ModelStage::query()
                    ->where('id', $modelStageId)
                    ->value('stage_sequence') ?? 0);

                $labelsAlreadyPastStage = WipLabelStageCheck::query()
                    ->join('model_stages', 'model_stages.id', '=', 'wip_label_stage_checks.model_stage_id')
                    ->where('wip_label_stage_checks.production_planning_id', $planningId)
                    ->where('model_stages.stage_sequence', '>', $currentSequence)
                    ->whereNull('model_stages.deleted_at')
                    ->distinct()
                    ->pluck('wip_label_stage_checks.wip_label_id');

                $restoreQuery = WipLabelStageCheck::query()
                    ->where('production_planning_id', $planningId)
                    ->where('model_stage_id', $modelStageId)
                    ->where('status', WipLabelStageCheck::STATUS_BYPASS);

                if ($labelsAlreadyPastStage->isNotEmpty()) {
                    $restoreQuery->whereNotIn('wip_label_id', $labelsAlreadyPastStage->all());
                }

                $restoreQuery->update(['status' => WipLabelStageCheck::STATUS_PENDING]);
            }

            // [Kiran-Designx | 2026-09-16] Audit log for manual planning stage status change
            if ($oldStageStatus !== $nextPlanningStageStatus) {
                $this->activityLogService->record(
                    ActivityLogService::ACTION_UPDATED,
                    ActivityLogService::SUBJECT_PRODUCTION_PLANNING_STAGE,
                    (int) $productionPlanningStage->id,
                    $this->planningStageSubjectLabel($productionPlanningStage),
                    sprintf(
                        'Planning stage status changed from %s to %s',
                        ProductionPlanningStage::statuslist()[$oldStageStatus] ?? (string) $oldStageStatus,
                        ProductionPlanningStage::statuslist()[$nextPlanningStageStatus] ?? (string) $nextPlanningStageStatus
                    ),
                    $request,
                    [
                        'production_planning_id' => $planningId,
                        'production_planning_stage_id' => (int) $productionPlanningStage->id,
                        'model_stage_id' => $modelStageId,
                        'old_status' => $oldStageStatus,
                        'new_status' => $nextPlanningStageStatus,
                        'change_type' => 'planning_stage_status',
                    ]
                );
            }
            
            return ApiResponse::success($productionPlanningStage,"Production planning stage status changed successfully");
        } catch (\Exception $e) {
            return ApiResponse::error($e->getMessage(),500);
        }
    }

    public function operatorStages(int $productionPlanningId)
    {
        try {
            $planning = ProductionPlanning::query()
                ->where('id', $productionPlanningId)
                ->whereNull('deleted_at')
                ->first();

            if (! $planning) {
                return ApiResponse::error("Production planning not found", 404);
            }

            $model = ProductionModel::query()
                ->where('id', (int) $planning->production_model_id)
                ->whereNull('deleted_at')
                ->first();

            $line = Line::query()
                ->where('id', (int) $planning->line_id)
                ->whereNull('deleted_at')
                ->first();

            // Role-based stage scoping:
            //   super_admin / admin (role_id 1 or 2) → all stages for this planning
            //   user (role_id 3 / "user")            → only stages mapped to the
            //                                          login user's assigned stage_id
            // Falls back to role->name when role_id isn't one of the seeded ids,
            // so renaming/adding admin-equivalent roles via the role table still works.
            $authUser = auth()->user();
            $isAdminLikeUser = false;
            $assignedStageIds = [];

            if ($authUser) {
                $roleId = (int) ($authUser->role_id ?? 0);
                $roleName = strtolower((string) ($authUser->role->name ?? ''));
                $isAdminLikeUser =
                    in_array($roleId, [1, 2], true) ||
                    in_array($roleName, ['super_admin', 'admin'], true);

                if (! $isAdminLikeUser) {
                    $stageId = $authUser->stage_id;
                    if ($stageId !== null && (int) $stageId > 0) {
                        $assignedStageIds[] = (int) $stageId;
                    }
                }
            }

            $stagesQuery = ProductionPlanningStage::query()
                ->select([
                    'production_planning_stages.id',
                    'production_planning_stages.model_stage_id',
                    'stages.id as stage_id',
                    'stages.name as stage_name',
                    'model_stages.stage_sequence as sequence',
                    'production_planning_stages.status',
                ])
                ->join('model_stages', 'model_stages.id', '=', 'production_planning_stages.model_stage_id')
                ->join('stages', 'stages.id', '=', 'model_stages.stage_id')
                ->where('production_planning_stages.production_planning_id', $planning->id)
                ->whereIn('production_planning_stages.status', [1, 2]) //1: Active, 2: Completed
                ->whereNull('production_planning_stages.deleted_at')
                ->whereNull('model_stages.deleted_at')
                ->whereNull('stages.deleted_at')
                ->orderBy('model_stages.stage_sequence')
                ->orderBy('production_planning_stages.id');

            if (! $isAdminLikeUser) {
                // Operator with no assigned stage → empty list (intentional;
                // they shouldn't see any planning stages until an admin assigns one).
                if (count($assignedStageIds) === 0) {
                    $stagesQuery->whereRaw('1 = 0');
                } else {
                    $stagesQuery->whereIn('stages.id', $assignedStageIds);
                }
            }

            $stages = $stagesQuery
                ->get()
                ->map(function ($row) {
                    return [
                        'id' => (int) $row->id,
                        'model_stage_id' => (int) $row->model_stage_id,
                        'stage_id' => (int) $row->stage_id,
                        'stage_name' => (string) $row->stage_name,
                        'sequence' => (int) $row->sequence,
                        'status' => ((int) $row->status === 1) ? 'active' : 'inactive',
                    ];
                })
                ->values();

            return ApiResponse::success([
                'production_planning_id' => (int) $planning->id,
                'model_name' => (string) ($model?->name ?? ''),
                'line_name' => (string) ($line?->name ?? ''),
                'production_model_id' => (int) $planning->production_model_id,
                'line_id' => (int) $planning->line_id,
                'stages' => $stages,
            ], 'Operator stages fetched successfully');
        } catch (\Exception $e) {
            return ApiResponse::error($e->getMessage(), 500);
        }
    }

    private function planningSubjectLabel(ProductionPlanning $planning): string
    {
        $planning->loadMissing(['production_model:id,name', 'line:id,name']);

        $model = $planning->production_model?->name ?? 'Unknown model';
        $line = $planning->line?->name ?? 'Unknown line';

        return sprintf('Planning #%d — %s / %s', (int) $planning->id, $model, $line);
    }

    private function planningStageSubjectLabel(ProductionPlanningStage $planningStage): string
    {
        $planningStage->loadMissing([
            'stage.stage:id,name',
            'productionPlanning.production_model:id,name',
            'productionPlanning.line:id,name',
        ]);

        $stageName = $planningStage->stage?->stage?->name
            ?? ('Model stage ' . (int) $planningStage->model_stage_id);
        $planningLabel = $planningStage->productionPlanning
            ? $this->planningSubjectLabel($planningStage->productionPlanning)
            : ('Planning #' . (int) $planningStage->production_planning_id);

        return sprintf('%s — %s', $planningLabel, $stageName);
    }
}
