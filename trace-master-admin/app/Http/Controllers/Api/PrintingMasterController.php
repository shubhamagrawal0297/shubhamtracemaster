<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\PrintingMaster;
use App\Services\ActivityLogService;
use App\Helpers\ApiResponse;
use Illuminate\Support\Facades\Validator;

class PrintingMasterController extends Controller
{
    public function __construct(
        protected ActivityLogService $activityLogService
    ) {
    }

    // ✅ LIST
    public function index(Request $request)
    {
        try {

            $validator = Validator::make($request->all(),[
                'printing_category_id' => 'required|exists:printing_categories,id',
            ]);
            if ($validator->fails()) {
                return ApiResponse::error(
                    $validator->errors()->first(),
                    422,
                    $validator->errors()
                );
            }

            $search = $request->search;
            $limit  = $request->limit ?? 10;
            $offset = $request->offset ?? 0;

            $query = PrintingMaster::query();

            //with brand
            $query->with('brand:id,name');
            
            // 🔍 Search
            if ($search) {
                $query->where(function ($q) use ($search) {
                    $q->where('factory_code', 'like', "%{$search}%")
                    ->orWhere('name', 'like', "%{$search}%")
                    ->orWhere('location_code', 'like', "%{$search}%")
                    ->orWhere('nomenclature', 'like', "%{$search}%")
                    ->orWhere('id', 'like', "{$search}");
                });
            }

            $query->where('printing_category_id',$request->printing_category_id);

            // 📊 Total count
            $total = $query->count();

            // 📦 Data fetch
            $data = $query->orderBy('id', 'desc')
                ->offset($offset)
                ->limit($limit)
                ->get();

            if ($data->isEmpty()) {
                return ApiResponse::error("No Printing Master found", 404);
            }

            return ApiResponse::success([
                'total'  => $total,
                'offset' => (int) $offset,
                'limit'  => (int) $limit,
                'records'=> $data
            ], "Printing Master fetched successfully");

        } catch (\Exception $e) {
            return ApiResponse::error($e->getMessage(), 500);
        }
    }

    // ✅ STORE
    public function store(Request $request)
    {
        try {
            
            $validator = $this->validateRequest($request);

            if ($validator->fails()) {
                return ApiResponse::error(
                    $validator->errors()->first(),
                    422,
                    $validator->errors()
                );
            }

            $data = PrintingMaster::create([
                'company_id' => auth()->user()->company_id,
                'printing_category_id' => $request->printing_category_id,
                'brand_id' => $request->brand_id,
                'name' => $request->name,
                'factory_code' => $request->factory_code,
                'location_code' => $request->location_code,
                //'year' => $request->year,
                //'year_alphabet' => $request->year_alphabet,
                //'month' => $request->month,
                //'month_alphabet' => $request->month_alphabet,
                //'week' => $request->week,
                //'week_alphabet' => $request->week_alphabet,
                //'day' => $request->day,
                //'serial_limit' => $request->serial_limit,
                'reset_serial' => $request->reset_serial,
                'special_character' => $request->special_character,
                'status' => 1
            ]);

            $this->activityLogService->record(
                ActivityLogService::ACTION_CREATED,
                ActivityLogService::SUBJECT_PRINTING_MASTER,
                (int) $data->id,
                $data->name,
                'Printing master created',
                $request
            );

            return ApiResponse::success($data, "Printing Master created successfully");

        } catch (\Exception $e) {
            return ApiResponse::error($e->getMessage(), 500);
        }
    }

    // ✅ UPDATE
    public function update(Request $request, $id)
    {
        try {

            $validator = $this->validateRequest($request);

            if ($validator->fails()) {
                return ApiResponse::error(
                    $validator->errors()->first(),
                    422,
                    $validator->errors()
                );
            }

            $data = PrintingMaster::find($id);

            if (!$data) {
                return ApiResponse::error("Printing Master not found", 404);
            }

            $data->update([
                'printing_category_id' => $request->printing_category_id,
                'brand_id' => $request->brand_id,
                'name' => $request->name,
                'factory_code' => $request->factory_code,
                'location_code' => $request->location_code,
                //'year' => $request->year,
                //'year_alphabet' => $request->year_alphabet,
                //'month' => $request->month,
                //'month_alphabet' => $request->month_alphabet,
                //'week' => $request->week,
                //'week_alphabet' => $request->week_alphabet,
                //'day' => $request->day,
                //'serial_limit' => $request->serial_limit,
                'reset_serial' => $request->reset_serial,
                'special_character' => $request->special_character
            ]);

            $this->activityLogService->record(
                ActivityLogService::ACTION_UPDATED,
                ActivityLogService::SUBJECT_PRINTING_MASTER,
                (int) $data->id,
                $data->name,
                'Printing master updated',
                $request
            );

            return ApiResponse::success($data, "Printing Master updated successfully");

        } catch (\Exception $e) {
            return ApiResponse::error($e->getMessage(), 500);
        }
    }

    private function validateRequest(Request $request)
    {
        return Validator::make($request->all(), [
            'printing_category_id' => 'required|exists:printing_categories,id',
            'brand_id' => 'required|exists:brands,id',
            'name' => 'required|string',
            'serial_limit' => 'nullable|numeric|min:1',
            'reset_serial' => 'nullable|in:weekly,monthly,yearly,none,never'
        ]);
    }

    // ✅ DETAILS
    public function show($id)
    {
        try {
            $data = PrintingMaster::find($id);

            if (!$data) {
                return ApiResponse::error("Printing Master not found", 404);
            }

            return ApiResponse::success($data, "Printing Master fetched");

        } catch (\Exception $e) {
            return ApiResponse::error($e->getMessage(), 500);
        }
    }

    // ✅ DELETE
    public function delete($id)
    {
        try {
            $data = PrintingMaster::find($id);

            if (!$data) {
                return ApiResponse::error("Printing Master not found", 404);
            }

            $subjectLabel = $data->name;

            $data->delete();

            $this->activityLogService->record(
                ActivityLogService::ACTION_DELETED,
                ActivityLogService::SUBJECT_PRINTING_MASTER,
                (int) $id,
                $subjectLabel,
                'Printing master deleted',
                request()
            );

            return ApiResponse::success([], "Printing Master deleted successfully");

        } catch (\Exception $e) {
            return ApiResponse::error($e->getMessage(), 500);
        }
    }

    public function storeNomenclature(Request $request)
    {
        try {
            
            $validator = Validator::make($request->all(), [
                'id' => 'required|exists:printing_masters,id',
                'nomenclature' => 'required|string',
                'nomenclature_config_json' => 'nullable|array',
            ]);

            if ($validator->fails()) {
                return ApiResponse::error(
                    $validator->errors()->first(),
                    422,
                    $validator->errors()
                );
            }

            $data = PrintingMaster::find($request->id);

            if (!$data) {
                return ApiResponse::error("Printing Master not found", 404);
            }

            // [Kiran-Designx | 2026-08-11] Description-only log for printing nomenclature/config updates
            $data->update([
                'nomenclature' => $request->nomenclature,
                'nomenclature_config_json' => $request->input('nomenclature_config_json'),
            ]);

            $this->activityLogService->record(
                ActivityLogService::ACTION_UPDATED,
                ActivityLogService::SUBJECT_PRINTING_MASTER,
                (int) $data->id,
                $data->name,
                'Printing nomenclature updated',
                $request
            );

            return ApiResponse::success($data, "Print Nomenclature updated successfully");

        } catch (\Exception $e) {
            return ApiResponse::error($e->getMessage(), 500);
        }
    }
}
