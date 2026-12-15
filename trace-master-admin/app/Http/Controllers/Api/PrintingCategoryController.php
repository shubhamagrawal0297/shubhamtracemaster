<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\PrintingCategory;
use Illuminate\Support\Facades\Validator;
use Exception;
use App\Helpers\ApiResponse;
use App\Models\PrintingMaster;
use Illuminate\Support\Facades\DB;

class PrintingCategoryController extends Controller
{
    public function index(Request $request)
    {
        $search = $request->search;
        $printingCategories = PrintingCategory::select('id','company_id','name', 'description', 'status','created_at')->orderBy('id','desc');
        if($search){
            $printingCategories->where(function ($query) use ($search) {
                $query->where('name','like','%'.$search.'%');
                $query->orWhere('id','like',"{$search}");
                $query->orWhere('description','like','%'.$search.'%');
            });
        }
        $printingCategories = $printingCategories->get();

        return ApiResponse::success($printingCategories,"Printing Categories fetched successfully");
    }

    public function details(Request $request,$id)
    {
        $printingCategory = PrintingCategory::find($id);
        if(!$printingCategory){
            return ApiResponse::error("Printing Category not found",404);
        }
        return ApiResponse::success($printingCategory,"Printing Category fetched successfully");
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

        $printingCategory = PrintingCategory::where('name',$request->name)
                    ->first();

        if($printingCategory){
            return ApiResponse::error("Printing Category already exists",409);
        }

        $printingCategory = PrintingCategory::create([
            'company_id' => $user->company_id,
            'name' => $request->name,
            'description' => $request->description,
            'status' => 1
        ]);

        return ApiResponse::success($printingCategory,"Printing Category created successfully");
    }


    public function update(Request $request,$id)
    {
        $printingCategory = PrintingCategory::find($id);

        if(!$printingCategory){
            return ApiResponse::error("Printing Category not found",404);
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

        $printingCategory->update([
            'name' => $request->name,
            'description' => $request->description
        ]);

        return ApiResponse::success($printingCategory,"Printing Category updated successfully");
    }

    public function delete(Request $request,$id)
    {
        DB::beginTransaction();

        try {
            $printingCategory = PrintingCategory::find($id);

            if(!$printingCategory){
                return ApiResponse::error("Printing Category not found",404);
            }

            $printingCategory->delete(); // soft delete

            PrintingMaster::where('printing_category_id',$id)->delete();

            DB::commit();

            return ApiResponse::success([],'Printing Category deleted successfully');
        } catch (\Exception $e) {
            DB::rollBack();
            return ApiResponse::error($e->getMessage(),500);
        }
    }
    
}
