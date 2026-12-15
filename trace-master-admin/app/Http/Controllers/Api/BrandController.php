<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Brand;
use Illuminate\Support\Facades\Validator;
use App\Helpers\ApiResponse;

class BrandController extends Controller
{
    public function index(Request $request)
    {
        $search = $request->search;
        $brands = Brand::select('id', 'company_id', 'name', 'status', 'description', 'created_at')->orderBy('id', 'desc');

        if ($search) {
            $brands->where(function ($query) use ($search) {
                $query->where('name', 'like', '%' . $search . '%');
                $query->orWhere('id', 'like', "{$search}");
                $query->orWhere('description', 'like', '%' . $search . '%');
            });
        }

        $brands = $brands->get();
        return ApiResponse::success($brands, "Brands fetched successfully");
    }

    public function details(Request $request, $id)
    {
        $brand = Brand::find($id);

        if (!$brand) {
            return ApiResponse::error("Brand not found", 404);
        }

        return ApiResponse::success($brand, "Brand fetched successfully");
    }

    public function store(Request $request)
    {
        $user = $request->user();

        $validator = Validator::make($request->all(), [
            'name'        => 'required|string|max:255',
            'description' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return ApiResponse::error(
                $validator->errors()->first(),
                422,
                $validator->errors()
            );
        }

        $brand = Brand::where('name', $request->name)->first();

        if ($brand) {
            return ApiResponse::error("Brand already exists", 409);
        }

        $brand = Brand::create([
            'company_id'  => $user->company_id,
            'name'        => $request->name,
            'description' => $request->description,
            'status' => 1 //Active by default
        ]);

        return ApiResponse::success($brand, "Brand created successfully");
    }

    public function update(Request $request, $id)
    {
        $brand = Brand::find($id);

        if (!$brand) {
            return ApiResponse::error("Brand not found", 404);
        }

        $validator = Validator::make($request->all(), [
            'name'        => 'required|string|max:255',
            'description' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return ApiResponse::error(
                $validator->errors()->first(),
                422,
                $validator->errors()
            );
        }

        $brand->update([
            'name'        => $request->name,
            'description' => $request->description,
            'status' => 1 //Active by default
        ]);

        return ApiResponse::success($brand, "Brand updated successfully");
    }

    public function delete(Request $request, $id)
    {
        $brand = Brand::find($id);

        if (!$brand) {
            return ApiResponse::error("Brand not found", 404);
        }

        $brand->delete();

        return ApiResponse::success([], "Brand deleted successfully");
    }
}