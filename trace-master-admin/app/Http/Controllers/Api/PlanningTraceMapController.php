<?php

namespace App\Http\Controllers\Api;

use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\ProductionPlanning;
use App\Models\ProductionPlanningTraceMap;
use App\Services\ProductionPlanningTraceMapService;

class PlanningTraceMapController extends Controller
{
    public function __construct(
        protected ProductionPlanningTraceMapService $traceMapService
    ) {
    }

    public function getTraceMap($id)
    {
        try {
            $productionPlanning = ProductionPlanning::find($id);
            if (!$productionPlanning) {
                return ApiResponse::error("Production planning not found", 404);
            }

            $records = ProductionPlanningTraceMap::where('production_planning_id', $id)
                ->orderBy('stage_sequence')
                ->orderBy('id')
                ->get();

            return ApiResponse::success([
                'records' => $records,
            ], "Sync Succesfully");
        } catch (\Exception $e) {
            return ApiResponse::error($e->getMessage(), 500);
        }
    }

    public function syncTraceMap($id)
    {
        try {
            $productionPlanning = ProductionPlanning::find($id);
            if (!$productionPlanning) {
                return ApiResponse::error("Production planning not found", 404);
            }

            $this->traceMapService->rebuild((int) $id);

            $records = ProductionPlanningTraceMap::where('production_planning_id', $id)
                ->orderBy('stage_sequence')
                ->orderBy('id')
                ->get();

            return ApiResponse::success([
                'action' => 'synced',
                'records' => $records,
            ], "Sync Succesfully");
        } catch (\Exception $e) {
            return ApiResponse::error($e->getMessage(), 500);
        }
    }
}
