<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Helpers\ApiResponse;
use App\Models\Line;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class LineController extends Controller
{

    public function index(Request $request)
    {
        $search = $request->search;
        $lines = Line::select('id','company_id','name','line_code','description', 'status','created_at')->orderBy('id','desc');
        if($search){
            $lines->where(function ($query) use ($search) {
                $query->where('name','like','%'.$search.'%');
                $query->orWhere('id','like',"{$search}");
                $query->orWhere('description','like','%'.$search.'%');
            });
        }
        $lines = $lines->get();

        return ApiResponse::success($lines,"Lines fetched successfully");
    }

    public function details(Request $request,$id)
    {
        $line = Line::find($id);
        if(!$line){
            return ApiResponse::error("Line not found",404);
        }
        return ApiResponse::success($line,"Line fetched successfully");
    }

    public function store(Request $request)
    {
        $user = $request->user();

        if ($request->has('line_code')) {
            $trimmed = trim((string) $request->line_code);
            $request->merge(['line_code' => $trimmed === '' ? null : $trimmed]);
        }

        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:255',
            'line_code' => [
                'nullable',
                'string',
                'max:255',
                Rule::unique('lines', 'line_code')->where(function ($q) use ($user) {
                    $q->where('company_id', $user->company_id)
                        ->whereNull('deleted_at');
                }),
            ],
            'description' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return ApiResponse::error(
                $validator->errors()->first(),
                422,
                $validator->errors()
            );
        }

        $line = Line::where('name',$request->name)
                    ->first();

        if($line){
            return ApiResponse::error("Line already exists",409);
        }

        $line = Line::create([
            'company_id' => $user->company_id,
            'name' => $request->name,
            'line_code' => $request->line_code,
            'description' => $request->description,
            'status' => 0 //In-active by default
        ]);

        return ApiResponse::success($line,"Line created successfully");
    }


    public function update(Request $request,$id)
    {
        $line = Line::find($id);

        if(!$line){
            return ApiResponse::error("Line not found",404);
        }

        if ($request->has('line_code')) {
            $trimmed = trim((string) $request->line_code);
            $request->merge(['line_code' => $trimmed === '' ? null : $trimmed]);
        }

        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:255',
            'line_code' => [
                'nullable',
                'string',
                'max:255',
                Rule::unique('lines', 'line_code')->ignore($line->id)->where(function ($q) use ($line) {
                    $q->where('company_id', $line->company_id)
                        ->whereNull('deleted_at');
                }),
            ],
            'description' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return ApiResponse::error(
                $validator->errors()->first(),
                422,
                $validator->errors()
            );
        }

        $line->update([
            'name' => $request->name,
            'line_code' => $request->line_code,
            'description' => $request->description
        ]);

        return ApiResponse::success($line,"Line updated successfully");
    }

    public function delete(Request $request,$id)
    {
        $line = Line::find($id);

        if(!$line){
            return ApiResponse::error("Line not found",404);
        }

        $line->delete(); // soft delete

        return ApiResponse::success([],"Line deleted successfully");
    }
    
    public function changeStatus(Request $request,$id)
    {
        try{
            $line = Line::find($id);
            if(!$line){
                return ApiResponse::error("Line not found",404);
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
            $line->update([
                'status' => $request->status
            ]);
            return ApiResponse::success($line,"Line status changed successfully");
        }
        catch(Exception $e){
            return ApiResponse::error($e->getMessage(),500);
        }
    }
}