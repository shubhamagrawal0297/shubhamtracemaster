<?php

namespace App\Http\Controllers\Api;

use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\ProductionPlanning;
use App\Models\ProductionPlanningStage;
use App\Models\ProductionPlanningTraceMap;
use App\Models\WipLabel;
use App\Models\WipLabelStageCheck;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class PlanningScanBlockingContextController extends Controller
{
    private const PLANNING_STAGE_STATUS_ACTIVE = 1;
    private const PLANNING_STAGE_STATUS_COMPLETED = 2;
    private const PLANNING_STAGE_STATUS_PAUSED = 3;

    public function context(Request $request, int $production_planning_id)
    {
        try {
            $validator = Validator::make(
                array_merge($request->all(), ['production_planning_id' => $production_planning_id]),
                [
                    'production_planning_id' => 'required|exists:production_plannings,id',
                    'model_stage_id' => 'required|integer',
                    'wip_code' => 'nullable|string',
                ]
            );

            if ($validator->fails()) {
                return ApiResponse::error(
                    $validator->errors()->first(),
                    422,
                    $validator->errors()
                );
            }

            $modelStageId = (int) $request->model_stage_id;
            $wipCodeFilter = $request->query('wip_code');
            $wipCodeFilter = is_string($wipCodeFilter) && trim($wipCodeFilter) !== ''
                ? trim($wipCodeFilter)
                : null;

            $planning = ProductionPlanning::with([
                'line:id,name,line_code,company_id',
                'production_model:id,name',
            ])->find($production_planning_id);

            if (! $planning) {
                return ApiResponse::error('Production planning not found', 404);
            }

            $scopedWipLabel = null;
            if ($wipCodeFilter !== null) {
                $scopedWipLabel = WipLabel::query()
                    ->where('production_planning_id', $production_planning_id)
                    ->where('wip_code', $wipCodeFilter)
                    ->first();

                if (! $scopedWipLabel) {
                    return ApiResponse::error('WIP label not found for this planning', 404);
                }
            }

            $activeStageMap = ProductionPlanningTraceMap::query()
                ->where('production_planning_id', $production_planning_id)
                ->where('model_stage_id', $modelStageId)
                ->orderBy('stage_sequence')
                ->orderBy('id')
                ->first();

            $planningStages = DB::table('production_planning_stages as pps')
                ->join('model_stages as ms', 'ms.id', '=', 'pps.model_stage_id')
                ->join('stages as s', 's.id', '=', 'ms.stage_id')
                ->where('pps.production_planning_id', $production_planning_id)
                ->whereIn('pps.status', [
                    self::PLANNING_STAGE_STATUS_ACTIVE,
                    self::PLANNING_STAGE_STATUS_COMPLETED,
                ])
                ->whereNull('pps.deleted_at')
                ->whereNull('ms.deleted_at')
                ->whereNull('s.deleted_at')
                ->orderBy('ms.stage_sequence')
                ->orderBy('pps.id')
                ->get([
                    'pps.id as planning_status_id',
                    'pps.model_stage_id',
                    'pps.status as planning_stage_status',
                    'pps.updated_at as planning_stage_updated_at',
                    'ms.stage_id',
                    'ms.stage_sequence',
                    'ms.is_wip_stage',
                    'ms.allow_manual_unload',
                    's.validation_type as stage_validation_type',
                    's.name as stage_name',
                    's.stage_code as stage_code',
                ]);

            if (! $activeStageMap) {
                $activeStageMap = $planningStages->firstWhere('model_stage_id', $modelStageId);
            }

            if (! $activeStageMap) {
                return ApiResponse::error('Active stage not found for this production planning', 404);
            }

            $stageProgress = $planningStages->map(function ($stage) {
                $status = (int) $stage->planning_stage_status;
                return [
                    'stage_id' => (int) $stage->stage_id,
                    'model_stage_id' => (int) $stage->model_stage_id,
                    'planning_status_id' => (int) $stage->planning_status_id,
                    'stage_sequence' => (int) $stage->stage_sequence,
                    'name' => $stage->stage_name,
                    'status' => $status,
                    'status_name' => ProductionPlanningStage::statuslist()[$status] ?? 'Unknown',
                    'is_wip_stage' => (bool) $stage->is_wip_stage,
                    'allow_manual_unload' => (bool) ($stage->allow_manual_unload ?? false),
                    'stage_validation_type' => $stage->stage_validation_type,
                ];
            })->values();

            $activeStageRow = $planningStages->firstWhere('model_stage_id', (int) $activeStageMap->model_stage_id);
            if (! $activeStageRow) {
                return ApiResponse::error('Requested stage is paused or not available for scan context', 404);
            }
            $activeStageStatus = (int) ($activeStageRow->planning_stage_status ?? $activeStageMap->planning_stage_status ?? 0);
            $activeStageStatusName = ProductionPlanningStage::statuslist()[$activeStageStatus] ?? 'Unknown';
            // [Kiran-Designx | 2026-08-13] WIP Actual counts printed labels only, not pending-print generated ones
            $totalWip = WipLabel::query()
                ->where('production_planning_id', $production_planning_id)
                ->where('is_printed', true)
                ->count();
            $isActiveWipStage = (bool) ($activeStageMap->is_wip_stage ?? false);
            $totalScannedByChecks = WipLabelStageCheck::query()
                ->where('production_planning_id', $production_planning_id)
                ->where('model_stage_id', (int) $activeStageMap->model_stage_id)
                ->select('wip_label_id')
                ->groupBy('wip_label_id')
                ->havingRaw('COUNT(*) > 0')
                ->havingRaw('SUM(CASE WHEN status != '.self::PLANNING_STAGE_STATUS_COMPLETED.' THEN 1 ELSE 0 END) = 0')
                ->get()
                ->count();
            $actualStageWipCount = $isActiveWipStage
                ? (int) $totalWip
                : (int) $totalScannedByChecks;

            $payload = [
                'production_planning_id' => (int) $planning->id,
                'line' => [
                    'id' => (int) $planning->line_id,
                    'name' => $planning->line?->name,
                    'line_code' => $planning->line?->line_code,
                    'company_id' => $planning->line?->company_id !== null
                        ? (int) $planning->line->company_id
                        : null,
                ],
                'model' => [
                    'id' => (int) $planning->production_model_id,
                    'name' => $planning->production_model?->name,
                ],
                'active_stage' => [
                    'stage_id' => (int) $activeStageMap->stage_id,
                    'model_stage_id' => (int) $activeStageMap->model_stage_id,
                    'planning_status_id' => $activeStageRow->planning_status_id ?? $activeStageMap->planning_status_id ?? null,
                    'name' => $activeStageRow->stage_name ?? $activeStageMap->stage_name ?? null,
                    'stage_code' => $activeStageRow->stage_code ?? data_get($activeStageMap, 'stage_code'),
                    'stage_sequence' => (int) $activeStageMap->stage_sequence,
                    'status' => $activeStageStatus,
                    'status_name' => $activeStageStatusName,
                    'is_wip_stage' => (bool) $activeStageMap->is_wip_stage,
                    'allow_manual_unload' => (bool) ($activeStageRow->allow_manual_unload ?? false),
                    'stage_validation_type' => $activeStageRow->stage_validation_type ?? $activeStageMap->stage_validation_type,
                ],
                'wip_label_data' => [
                    'planned_quantity' => (int) $planning->quantity,
                    'total_generated_wip' => (int) $totalWip,
                    'total_scanned_wip' => $isActiveWipStage ? null : (int) $totalScannedByChecks,
                    'remaining_quantity' => max((int) $planning->quantity - $actualStageWipCount, 0),
                ],
                'stage_progress' => $stageProgress,
                'updated_at' => now()->toISOString(),
            ];

            if ($scopedWipLabel !== null) {
                $payload['wip_context'] = [
                    'wip_label_id' => (int) $scopedWipLabel->id,
                    'wip_code' => (string) $scopedWipLabel->wip_code,
                    'model_stage_id' => (int) $scopedWipLabel->model_stage_id,
                    'stage_id' => (int) $scopedWipLabel->stage_id,
                    'production_planning_id' => (int) $scopedWipLabel->production_planning_id,
                ];
            }

            return ApiResponse::success($payload, 'Planning scan context fetched successfully');
        } catch (\Exception $e) {
            return ApiResponse::error($e->getMessage(), 500);
        }
    }
}

