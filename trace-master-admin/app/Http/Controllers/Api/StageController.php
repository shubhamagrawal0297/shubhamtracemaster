<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Helpers\ApiResponse;
use App\Models\Stage;
use App\Services\ActivityLogService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class StageController extends Controller
{
    public function __construct(
        protected ActivityLogService $activityLogService
    ) {
    }

    public function index(Request $request)
    {
        try {
            $search = $request->search;
            $limit = (int) ($request->limit ?? 10);
            $offset = (int) ($request->offset ?? 0);

            $query = Stage::select(
                'id',
                'company_id',
                'name',
                'stage_code',
                'description',
                'label_option',
                'status',
                'dependency_type',
                'validation_type',
                'printing_category_id',
                'created_at'
            );

            if ($search) {
                $query->where(function ($subQuery) use ($search) {
                    $subQuery->where('name', 'like', '%'.$search.'%')
                        ->orWhere('id', 'like', "{$search}")
                        ->orWhere('description', 'like', '%'.$search.'%');
                });
            }

            $total = $query->count();

            $stages = $query->orderBy('id', 'desc')
                ->offset($offset)
                ->limit($limit)
                ->get();

            return ApiResponse::success([
                'total' => $total,
                'offset' => $offset,
                'limit' => $limit,
                'records' => $stages,
            ], 'Stages fetched successfully');
        } catch (\Exception $e) {
            return ApiResponse::error($e->getMessage(), 500);
        }
    }

    public function details(Request $request,$id)
    {
        $stage = Stage::find($id);
        if(!$stage){
            return ApiResponse::error("Stage not found",404);
        }
        return ApiResponse::success($stage,"Stage fetched successfully");
    }

    public function store(Request $request)
    {
        $user = $request->user();

        if ($request->has('stage_code')) {
            $trimmed = trim((string) $request->stage_code);
            $request->merge(['stage_code' => $trimmed === '' ? null : $trimmed]);
        }

        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:255',
            'stage_code' => [
                'nullable',
                'string',
                'max:100',
                Rule::unique('stages', 'stage_code')->where(function ($q) use ($user) {
                    $q->where('company_id', $user->company_id)
                        ->whereNull('deleted_at');
                }),
            ],
            'printing_category_id' => 'nullable|exists:printing_categories,id',
            'label_option' => 'required|string|max:255',
            'dependency_type' => 'nullable|string|max:255',
            'validation_type' => 'nullable|string|max:255',
            'description' => 'nullable|string|max:255',
        ]);

        if ($validator->fails()) {
            return ApiResponse::error(
                $validator->errors()->first(),
                422,
                $validator->errors()
            );
        }

        $stage = Stage::where('name',$request->name)
                    ->first();

        if($stage){
            return ApiResponse::error("Stage already exists",409);
        }

        $stage = Stage::create([
            'company_id' => $user->company_id,
            'name' => $request->name,
            'stage_code' => $request->stage_code ?? null,
            'printing_category_id' => $request->printing_category_id ?? null,
            'label_option' => $request->label_option,
            'dependency_type' => $request->dependency_type ?? null,
            'validation_type' => $request->validation_type ?? null,
            'description' => $request->description ?? null,
            'status' => 0 //In-active by default
        ]);

        $this->activityLogService->record(
            ActivityLogService::ACTION_CREATED,
            ActivityLogService::SUBJECT_STAGE,
            (int) $stage->id,
            $stage->name,
            'Master stage created',
            $request
        );

        return ApiResponse::success($stage,"Stage created successfully");
    }


    public function update(Request $request,$id)
    {
        $stage = Stage::find($id);

        if(!$stage){
            return ApiResponse::error("Stage not found",404);
        }

        if ($request->has('stage_code')) {
            $trimmed = trim((string) $request->stage_code);
            $request->merge(['stage_code' => $trimmed === '' ? null : $trimmed]);
        }

        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:255',
            'stage_code' => [
                'nullable',
                'string',
                'max:100',
                Rule::unique('stages', 'stage_code')->ignore($stage->id)->where(function ($q) use ($stage) {
                    $q->where('company_id', $stage->company_id)
                        ->whereNull('deleted_at');
                }),
            ],
            'printing_category_id' => 'nullable|exists:printing_categories,id',
            'label_option' => 'required|string|max:255',
            'dependency_type' => 'nullable|string|max:255',
            'validation_type' => 'nullable|string|max:255',
            'description' => 'nullable|string|max:255',
        ]);

        if ($validator->fails()) {
            return ApiResponse::error(
                $validator->errors()->first(),
                422,
                $validator->errors()
            );
        }
        
        $stage->update([
            'name' => $request->name,
            'stage_code' => $request->stage_code ?? null,
            'printing_category_id' => $request->printing_category_id ?? null,
            'label_option' => $request->label_option,
            'dependency_type' => $request->dependency_type,
            'validation_type' => $request->validation_type,
            'description' => $request->description
        ]);

        $this->activityLogService->record(
            ActivityLogService::ACTION_UPDATED,
            ActivityLogService::SUBJECT_STAGE,
            (int) $stage->id,
            $stage->name,
            'Master stage updated',
            $request
        );

        return ApiResponse::success($stage,"Stage updated successfully");
    }


    public function delete(Request $request,$id)
    {
        $stage = Stage::find($id);

        if(!$stage){
            return ApiResponse::error("Stage not found",404);
        }

        $subjectLabel = $stage->name;

        $stage->delete(); // soft delete

        $this->activityLogService->record(
            ActivityLogService::ACTION_DELETED,
            ActivityLogService::SUBJECT_STAGE,
            (int) $id,
            $subjectLabel,
            'Master stage deleted',
            $request
        );

        return ApiResponse::success([],"Stage deleted successfully");
    }

    public function changeStatus(Request $request,$id)
    {
        try{
            $stage = Stage::find($id);
            if(!$stage){
                return ApiResponse::error("Stage not found",404);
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
            $stage->update([
                'status' => $request->status
            ]);
            return ApiResponse::success($stage,"Stage status changed successfully");
        }
        catch(Exception $e){
            return ApiResponse::error($e->getMessage(),500);
        }
    }

}