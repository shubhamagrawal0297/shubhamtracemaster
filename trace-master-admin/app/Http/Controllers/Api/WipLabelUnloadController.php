<?php

namespace App\Http\Controllers\Api;

use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Services\WipLabelUnloadReportService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class WipLabelUnloadController extends Controller
{
    public function __construct(protected WipLabelUnloadReportService $reportService)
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

    public function index(Request $request, int $line_id, int $production_planning_id)
    {
        $validator = Validator::make(
            array_merge($request->all(), [
                'line_id' => $line_id,
                'production_planning_id' => $production_planning_id,
            ]),
            [
                'line_id' => 'required|integer|exists:lines,id',
                'production_planning_id' => 'required|integer|exists:production_plannings,id',
                'date' => 'nullable|date',
                'from_date' => 'nullable|date',
                'to_date' => 'nullable|date',
                'limit' => 'nullable|integer|min:1|max:100',
                'offset' => 'nullable|integer|min:0',
                'status' => 'nullable|string',
                'search' => 'nullable|string',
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
            $data = $this->reportService->getUnloadReport($line_id, $production_planning_id, $validator->validated());
            return ApiResponse::success($data, 'Repair/Rework report fetched successfully');
        } catch (\Throwable $e) {
            return ApiResponse::error($e->getMessage(), $this->resolveStatusCode($e));
        }
    }

    public function reportByModel(Request $request, int $line_id, int $production_model_id)
    {
        $validator = Validator::make(
            array_merge($request->all(), [
                'line_id' => $line_id,
                'production_model_id' => $production_model_id,
            ]),
            [
                'line_id' => 'required|integer|exists:lines,id',
                'production_model_id' => 'required|integer|exists:production_models,id',
                'from_date' => 'nullable|date',
                'to_date' => 'nullable|date',
                'limit' => 'nullable|integer|min:1|max:100',
                'offset' => 'nullable|integer|min:0',
                'status' => 'nullable|string',
                'search' => 'nullable|string',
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
            $data = $this->reportService->getUnloadReportByModel(
                $line_id,
                $production_model_id,
                $validator->validated()
            );

            return ApiResponse::success($data, 'Repair/Rework report fetched successfully');
        } catch (\Throwable $e) {
            return ApiResponse::error($e->getMessage(), $this->resolveStatusCode($e));
        }
    }

    public function repairStageOptions(int $unload_id)
    {
        try {
            $data = $this->reportService->getRepairReworkStageOptions($unload_id);

            return ApiResponse::success($data, 'Repair/Rework stage options fetched successfully');
        } catch (\Throwable $e) {
            return ApiResponse::error($e->getMessage(), $this->resolveStatusCode($e));
        }
    }

    public function submitRepairRework(Request $request, int $unload_id)
    {
        // [Kiran-Designx | 2026-07-06] Accept multiple re-scan stages; only selected stages are reset to pending
        $validator = Validator::make($request->all(), [
            'reload_model_stage_ids' => 'required|array|min:1',
            'reload_model_stage_ids.*' => 'integer|exists:model_stages,id',
            'remark' => 'nullable|string|max:2000',
        ]);

        if ($validator->fails()) {
            return ApiResponse::error(
                $validator->errors()->first(),
                422,
                $validator->errors()
            );
        }

        try {
            $data = $this->reportService->submitRepairRework($unload_id, $validator->validated());

            return ApiResponse::success($data, 'Repair/Rework saved successfully');
        } catch (\InvalidArgumentException $e) {
            return ApiResponse::error($e->getMessage(), 422);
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

