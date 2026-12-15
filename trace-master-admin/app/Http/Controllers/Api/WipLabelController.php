<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\WipLabel;
use App\Models\ProductionPlanning;
use App\Helpers\ApiResponse;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\DB;

class WipLabelController extends Controller
{
    /*
    |--------------------------------------------------------------------------
    | List WIP Labels
    |--------------------------------------------------------------------------
    */
    public function index(Request $request, $production_planning_id)
    {
        try {
            $search = $request->search;
            $limit = $request->limit ?? 10;
            $offset = $request->offset ?? 0;

            $query = WipLabel::select(
                    'id',
                    'production_planning_id',
                    'wip_code',
                    'status',
                    'is_printed',
                    'created_at'
                )
                // ->with([
                //     'production_planning:id,line_id,production_model_id',
                //     'production_planning.line:id,name',
                //     'production_planning.production_model:id,name'
                // ])
                ->where('production_planning_id', $production_planning_id)
                ->when($search, function ($q) use ($search) {
                    $q->where(function ($sub) use ($search) {
                        $sub->where('wip_code', 'like', "%{$search}%")
                            ->orWhere('status', 'like', "%{$search}%")
                            ->orWhere('id', $search);
                    });
                    // ->orWhereHas('production_planning.line', function ($l) use ($search) {
                    //     $l->where('name', 'like', "%{$search}%");
                    // })
                    // ->orWhereHas('production_planning.production_model', function ($pm) use ($search) {
                    //     $pm->where('name', 'like', "%{$search}%");
                    // });
                });

            $total = $query->count();

            $records = $query->orderBy('id', 'desc')
                ->offset($offset)
                ->limit($limit)
                ->get();

            if ($records->isEmpty()) {
                return ApiResponse::error("WIP labels not found", 404);
            }

            return ApiResponse::success([
                'total' => $total,
                'offset' => (int)$offset,
                'limit' => (int)$limit,
                'records' => $records
            ], "WIP labels fetched successfully");

        } catch (\Exception $e) {
            return ApiResponse::error($e->getMessage(), 500);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Generate WIP Labels
    |--------------------------------------------------------------------------
    */
    public function store(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'production_planning_id' => 'required|exists:production_plannings,id',
                'target_quantity' => 'required|numeric|min:1',
                'model_stage_id' => 'nullable|exists:model_stages,id',
                'stage_id' => 'nullable|exists:stages,id'
            ]);

            if ($validator->fails()) {
                return ApiResponse::error(
                    $validator->errors()->first(),
                    422,
                    $validator->errors()
                );
            }

            $planning = ProductionPlanning::find($request->production_planning_id);

            if (!$planning) {
                return ApiResponse::error("Production planning not found", 404);
            }

            // ✅ Get already generated count
            $generatedCount = WipLabel::where('production_planning_id', $planning->id)->count();

            // ✅ Remaining quantity
            $remaining = $planning->quantity - $generatedCount;

            // ❌ Validate target quantity
            if ($request->target_quantity > $remaining) {
                return ApiResponse::error(
                    "Target quantity exceeds remaining limit. Remaining allowed: {$remaining}",
                    422
                );
            }

            // ✅ Get last sequence safely
            $lastSequence = WipLabel::where('production_planning_id', $planning->id)
                ->lockForUpdate()
                ->max('sequence_no');

            $nextSequence = $lastSequence
                ? $lastSequence + 1
                : ($planning->starting_sequence ?? 1);

            $labels = [];

            DB::beginTransaction();

            for ($i = 0; $i < $request->target_quantity; $i++) {

                $sequence = $nextSequence + $i;

                // ✅ Build 14 char code
                $wipCode = $this->generateWipCode($planning, $sequence);

                $labels[] = WipLabel::create([
                    'company_id' => $planning->company_id,
                    'production_planning_id' => $planning->id,
                    'production_model_id' => (int) $planning->production_model_id,
                    'wip_code' => $wipCode,
                    'sequence_no' => $sequence,
                    'model_stage_id' => $request->model_stage_id,
                    'stage_id' => $request->stage_id,
                    'status' => 1
                ]);
            }

            DB::commit();

            return ApiResponse::success($labels, "WIP labels generated successfully");

        } catch (\Exception $e) {
            DB::rollBack();
            return ApiResponse::error($e->getMessage(), 500);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Generate Unique WIP Code (21 chars)
    |--------------------------------------------------------------------------
    */
    private function generateWipCode($planning, $sequence)
    {
        $prefix = 'WIP';

        $lineCode = str_pad($planning->line_id, 3, '0', STR_PAD_LEFT);
        $modelCode = str_pad($planning->production_model_id, 2, '0', STR_PAD_LEFT);
        $year = date('y');
        $sequenceStr = str_pad($sequence, 5, '0', STR_PAD_LEFT);

        // Fixed-length format with dashes
        return $prefix . '-' . $lineCode . '-' . $modelCode . '-' . $year . '-' . $sequenceStr;
    }

    /*
    |--------------------------------------------------------------------------
    | Details
    |--------------------------------------------------------------------------
    */
    public function details($id)
    {
        try {
            $data = WipLabel::with([
                'productionPlanning.line',
                'productionPlanning.production_model'
            ])->find($id);

            if (!$data) {
                return ApiResponse::error("WIP label not found", 404);
            }

            return ApiResponse::success($data, "WIP label details fetched");

        } catch (\Exception $e) {
            return ApiResponse::error($e->getMessage(), 500);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Delete
    |--------------------------------------------------------------------------
    */
    public function delete($id)
    {
        try {
            $data = WipLabel::find($id);

            if (!$data) {
                return ApiResponse::error("WIP label not found", 404);
            }

            $data->delete();

            return ApiResponse::success($data, "WIP label deleted");

        } catch (\Exception $e) {
            return ApiResponse::error($e->getMessage(), 500);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Mark as Printed
    |--------------------------------------------------------------------------
    */
    public function markPrinted($id)
    {
        try {
            $data = WipLabel::find($id);

            if (!$data) {
                return ApiResponse::error("WIP label not found", 404);
            }

            $data->update([
                'is_printed' => true,
                'printed_at' => now(),
                'print_count' => $data->print_count + 1
            ]);

            return ApiResponse::success($data, "Marked as printed");

        } catch (\Exception $e) {
            return ApiResponse::error($e->getMessage(), 500);
        }
    }
}