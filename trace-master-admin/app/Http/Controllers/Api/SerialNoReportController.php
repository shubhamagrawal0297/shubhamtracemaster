<?php

namespace App\Http\Controllers\Api;

use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Services\SerialNoReportService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class SerialNoReportController extends Controller
{
    public function __construct(protected SerialNoReportService $reportService)
    {
    }

    public function linesWithActivePlanning()
    {
        try {
            $data = $this->reportService->getLinesWithActivePlanning();
            return ApiResponse::success($data, 'Lines fetched successfully');
        } catch (\Throwable $e) {
            return ApiResponse::error($e->getMessage(), $this->resolveStatusCode($e));
        }
    }

    public function report(Request $request, int $line_id, int $production_planning_id)
    {
        $validator = Validator::make(
            array_merge($request->all(), [
                'line_id'                => $line_id,
                'production_planning_id' => $production_planning_id,
            ]),
            [
                'line_id'                => 'required|integer|exists:lines,id',
                'production_planning_id' => 'required|integer|exists:production_plannings,id',
                'limit'                  => 'nullable|integer|min:1|max:100',
                'offset'                 => 'nullable|integer|min:0',
                'search'                 => 'nullable|string',
                'from_date'              => 'nullable|date',
                'to_date'                => 'nullable|date',
            ]
        );

        if ($validator->fails()) {
            return ApiResponse::error(
                $validator->errors()->first(),
                422,
                $validator->errors()
            );
        }

        try {
            $data = $this->reportService->getReport($line_id, $production_planning_id, $validator->validated());
            return ApiResponse::success($data, 'Serial No report fetched successfully');
        } catch (\Throwable $e) {
            return ApiResponse::error($e->getMessage(), $this->resolveStatusCode($e));
        }
    }

    // [Kiran-Designx | 2026-09-09] Brand + multi model + multi line serial no report
    public function reportByFilters(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'brand_id'               => 'required|integer|exists:brands,id',
            'line_ids'               => 'required|array|min:1',
            'line_ids.*'             => 'integer|exists:lines,id',
            'production_model_ids'   => 'required|array|min:1',
            'production_model_ids.*' => 'integer|exists:production_models,id',
            'limit'                  => 'nullable|integer|min:1|max:100',
            'offset'                 => 'nullable|integer|min:0',
            'search'                 => 'nullable|string',
            'from_date'              => 'required|date',
            'to_date'                => 'required|date|after_or_equal:from_date',
        ]);

        if ($validator->fails()) {
            return ApiResponse::error(
                $validator->errors()->first(),
                422,
                $validator->errors()
            );
        }

        try {
            $data = $this->reportService->getReportByFilters($validator->validated());
            return ApiResponse::success($data, 'Serial No report fetched successfully');
        } catch (\Throwable $e) {
            return ApiResponse::error($e->getMessage(), $this->resolveStatusCode($e));
        }
    }

    public function reportByModel(Request $request, int $line_id, int $production_model_id)
    {
        $validator = Validator::make(
            array_merge($request->all(), [
                'line_id'              => $line_id,
                'production_model_id'  => $production_model_id,
            ]),
            [
                'line_id'              => 'required|integer|exists:lines,id',
                'production_model_id'  => 'required|integer|exists:production_models,id',
                'limit'                => 'nullable|integer|min:1|max:100',
                'offset'               => 'nullable|integer|min:0',
                'search'               => 'nullable|string',
                'from_date'            => 'nullable|date',
                'to_date'              => 'nullable|date',
            ]
        );

        if ($validator->fails()) {
            return ApiResponse::error(
                $validator->errors()->first(),
                422,
                $validator->errors()
            );
        }

        try {
            $data = $this->reportService->getReportByModel($line_id, $production_model_id, $validator->validated());
            return ApiResponse::success($data, 'Serial No report fetched successfully');
        } catch (\Throwable $e) {
            return ApiResponse::error($e->getMessage(), $this->resolveStatusCode($e));
        }
    }

    private function resolveStatusCode(\Throwable $e): int
    {
        $code = (int) $e->getCode();
        return ($code >= 400 && $code < 600) ? $code : 500;
    }
}
