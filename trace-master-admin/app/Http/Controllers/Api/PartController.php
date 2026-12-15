<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Part;
use App\Services\ActivityLogService;
use Illuminate\Support\Facades\Validator;
use App\Helpers\ApiResponse;
use Exception;

class PartController extends Controller
{
    public function __construct(
        protected ActivityLogService $activityLogService
    ) {
    }

    public function index(Request $request)
    {
        try {
            
            $validator = Validator::make($request->all(),[
                'part_category_id' => 'required|exists:part_categories,id',
            ]);
            if ($validator->fails()) {
                return ApiResponse::error(
                    $validator->errors()->first(),
                    422,
                    $validator->errors()
                );
            }
            
            $search = $request->search;
            $parts = Part::with('partCategory:id,name')->select('id','company_id','name','description','part_category_id','master_string','erp_code','string_count','model_number','serial_no_logic','validation_type','is_serialize_rm','status','created_at','serial_start','serial_end','nomenclature','nomenclature_value')->orderBy('id','desc');
            if($search){
                $parts->where(function ($query) use ($search) {
                    $query->where('name','like','%'.$search.'%');
                    $query->orWhere('id','like',"{$search}");
                    $query->orWhere('description','like','%'.$search.'%');
                    $query->orWhere('master_string','like','%'.$search.'%');
                    $query->orWhere('erp_code','like','%'.$search.'%');
                    $query->orWhere('string_count','like','%'.$search.'%');
                    $query->orWhere('model_number','like','%'.$search.'%');
                    $query->orWhere('serial_no_logic','like','%'.$search.'%');
                    $query->orWhere('is_serialize_rm','like','%'.$search.'%');
                    $query->orWhere('serial_start','like','%'.$search.'%');
                    $query->orWhere('serial_end','like','%'.$search.'%');
                });
            }
            $parts->where('part_category_id',$request->part_category_id);
            $parts = $parts->get();
            return ApiResponse::success($parts,"Parts fetched successfully");
        } catch (\Exception $e) {
            return ApiResponse::error($e->getMessage(), 500);
        }
    }

    public function details(Request $request,$id)
    {
        $part = Part::with('partCategory:id,name')->find($id);
        if(!$part){
            return ApiResponse::error("Part not found",404);
        }
        return ApiResponse::success($part,"Part fetched successfully");
    }

    public function store(Request $request)
    {
        $user = $request->user();

        $validator = Validator::make($request->all(),[
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'part_category_id' => 'required|exists:part_categories,id',
            'master_string' => 'nullable|string|max:255',
            'erp_code' => 'nullable|string|max:255',
            'string_count' => 'nullable|integer',
            'model_number' => 'nullable|string|max:255',
            'serial_no_logic' => 'nullable|string|max:255',
            'validation_type' => 'nullable|string|max:255',
        ]);

        if ($validator->fails()) {
            return ApiResponse::error(
                $validator->errors()->first(),
                422,
                $validator->errors()
            );
        }

        $part = Part::where('name',$request->name)
                    ->first();

        if($part){
            return ApiResponse::error("Part already exists",409);
        }

        $part = Part::create([
            'company_id' => $user->company_id,
            'name' => $request->name,
            'description' => $request->description,
            'status' => 1,
            'part_category_id' => $request->part_category_id,
            'master_string' => $request->master_string,
            'erp_code' => $request->erp_code,
            // [Kiran-Designx | 2026-08-19] Persist blank string_count as null instead of 0
            'string_count' => $request->string_count,
            'model_number' => $request->model_number,
            'serial_no_logic' => $request->serial_no_logic,
            'validation_type' => $request->validation_type,
            'is_serialize_rm' => $request->is_serialize_rm ? 1 : 0,
            'serial_start' => $request->serial_start,
            'serial_end' => $request->serial_end,
        ]);

        $this->activityLogService->record(
            ActivityLogService::ACTION_CREATED,
            ActivityLogService::SUBJECT_PART,
            (int) $part->id,
            $part->name,
            'Master part created',
            $request
        );

        return ApiResponse::success($part,"Part created successfully");
    }


    public function update(Request $request,$id)
    {
        $part = Part::find($id);

        if(!$part){
            return ApiResponse::error("Part not found",404);
        }

        $validator = Validator::make($request->all(),[
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'part_category_id' => 'required|exists:part_categories,id',
            'master_string' => 'nullable|string|max:255',
            'erp_code' => 'nullable|string|max:255',
            'string_count' => 'nullable|integer',
            'model_number' => 'nullable|string|max:255',
            'serial_no_logic' => 'nullable|string|max:255',
            'validation_type' => 'nullable|string|max:255',
        ]);

        if ($validator->fails()) {
            return ApiResponse::error(
                $validator->errors()->first(),
                422,
                $validator->errors()
            );
        }

        $existingPart = Part::where('name', $request->name)
            ->where('id', '!=', $id)
            ->first();

        if ($existingPart) {
            return ApiResponse::error("Part already exists", 409);
        }

        $part->update([
            'name' => $request->name,
            'description' => $request->description,
            'part_category_id' => $request->part_category_id,
            'master_string' => $request->master_string,
            'erp_code' => $request->erp_code,
            'string_count' => $request->string_count,
            'model_number' => $request->model_number,
            'serial_no_logic' => $request->serial_no_logic,
            'validation_type' => $request->validation_type,
            'is_serialize_rm' => $request->is_serialize_rm ? 1 : 0,
            'serial_start' => $request->serial_start,
            'serial_end' => $request->serial_end,
        ]);

        $this->activityLogService->record(
            ActivityLogService::ACTION_UPDATED,
            ActivityLogService::SUBJECT_PART,
            (int) $part->id,
            $part->name,
            'Master part updated',
            $request
        );

        return ApiResponse::success($part,"Part updated successfully");
    }


    public function delete(Request $request,$id)
    {
        $part = Part::find($id);

        if(!$part){
            return ApiResponse::error("Part not found",404);
        }

        $subjectLabel = $part->name;

        $part->delete(); // soft delete

        $this->activityLogService->record(
            ActivityLogService::ACTION_DELETED,
            ActivityLogService::SUBJECT_PART,
            (int) $id,
            $subjectLabel,
            'Master part deleted',
            $request
        );

        return ApiResponse::success([],"Part deleted successfully");
    }

    public function changeStatus(Request $request,$id)
    {
        try{
            $part = Part::find($id);
            if(!$part){
                return ApiResponse::error("Part not found",404);
            }
            $validator = Validator::make($request->all(),[
                'status' => 'required|in:1,0' // 0 = Inactive, 1 = Active
            ]);
            if ($validator->fails()) {
                return ApiResponse::error(
                    $validator->errors()->first(),
                    422,
                    $validator->errors()
                );
            }
            $part->update([
                'status' => $request->status
            ]);
            return ApiResponse::success($part,"Part status changed successfully");
        }
        catch(Exception $e){
            return ApiResponse::error($e->getMessage(),500);
        }
    }

    public function storeNomenclature(Request $request)
    {
        try {
            
            $validator = Validator::make($request->all(), [
                'id' => 'required|exists:parts,id',
                'nomenclature' => 'required|string',
                'nomenclature_value' => 'required|string',
                'validation_type' => 'nullable|string|max:255',
            ]);

            if ($validator->fails()) {
                return ApiResponse::error(
                    $validator->errors()->first(),
                    422,
                    $validator->errors()
                );
            }

            $data = Part::find($request->id);

            if (!$data) {
                return ApiResponse::error("Part not found", 404);
            }

            $data->update([
                'nomenclature' => $request->nomenclature,
                'nomenclature_value' => $request->nomenclature_value,
                'validation_type' => $request->validation_type,
            ]);

            return ApiResponse::success($data, "Part nomenclature updated successfully");

        } catch (\Exception $e) {
            return ApiResponse::error($e->getMessage(), 500);
        }
    }

}