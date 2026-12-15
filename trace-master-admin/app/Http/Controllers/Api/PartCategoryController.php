<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\PartCategory;
use Illuminate\Support\Facades\Validator;
use App\Helpers\ApiResponse;
use App\Models\Part;
use Illuminate\Support\Facades\DB;

class PartCategoryController extends Controller
{

    public function index(Request $request)
    {
        try {
            $search = $request->search;
            $limit = (int) ($request->limit ?? 10);
            $offset = (int) ($request->offset ?? 0);

            $query = PartCategory::select('id', 'company_id', 'name', 'description', 'status', 'created_at');

            if ($search) {
                $query->where(function ($subQuery) use ($search) {
                    $subQuery->where('name', 'like', '%'.$search.'%')
                        ->orWhere('id', 'like', "{$search}")
                        ->orWhere('description', 'like', '%'.$search.'%');
                });
            }

            $total = $query->count();

            $partCategories = $query->orderBy('id', 'desc')
                ->offset($offset)
                ->limit($limit)
                ->get();

            return ApiResponse::success([
                'total' => $total,
                'offset' => $offset,
                'limit' => $limit,
                'records' => $partCategories,
            ], 'Part Categories fetched successfully');
        } catch (\Exception $e) {
            return ApiResponse::error($e->getMessage(), 500);
        }
    }

    public function details(Request $request,$id)
    {
        $partCategory = PartCategory::find($id);
        if(!$partCategory){
            return ApiResponse::error("Part Category not found",404);
        }
        return ApiResponse::success($partCategory,"Part Category fetched successfully");
    }

    public function store(Request $request)
    {
        $user = $request->user();

        $validator = Validator::make($request->all(),[
            'name' => 'required|string|max:255',
            'description' => 'nullable|string'
        ]);

        if ($validator->fails()) {
            return ApiResponse::error(
                $validator->errors()->first(),
                422,
                $validator->errors()
            );
        }

        $partCategory = PartCategory::where('name',$request->name)
                    ->first();

        if($partCategory){
            return ApiResponse::error("Part Category already exists",409);
        }

        $partCategory = PartCategory::create([
            'company_id' => $user->company_id,
            'name' => $request->name,
            'description' => $request->description,
            'status' => 1
        ]);

        return ApiResponse::success($partCategory,"Part Category created successfully");
    }


    public function update(Request $request,$id)
    {
        $partCategory = PartCategory::find($id);

        if(!$partCategory){
            return ApiResponse::error("Part Category not found",404);
        }

        $validator = Validator::make($request->all(),[
            'name' => 'required|string|max:255',
            'description' => 'nullable|string'
        ]);

        if ($validator->fails()) {
            return ApiResponse::error(
                $validator->errors()->first(),
                422,
                $validator->errors()
            );
        }

        $partCategory->update([
            'name' => $request->name,
            'description' => $request->description,
            'status' => 1 //Active by default
        ]);

        return ApiResponse::success($partCategory,"Part Category updated successfully");
    }

    public function delete(Request $request,$id)
    {
        DB::beginTransaction();
        
        try {   
            
            $partCategory = PartCategory::find($id);
            if(!$partCategory){
                return ApiResponse::error("Part Category not found",404);
            }
            $partCategory->delete(); // soft delete
            Part::where('part_category_id',$id)->delete();
            DB::commit();

            return ApiResponse::success([],'Part Category deleted successfully');

        } catch (\Exception $e) {
            DB::rollBack();
            return ApiResponse::error($e->getMessage(),500);
        }
    }
}