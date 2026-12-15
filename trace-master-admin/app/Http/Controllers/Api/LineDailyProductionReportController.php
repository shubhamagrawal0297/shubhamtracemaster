<?php

namespace App\Http\Controllers\Api;

use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Services\LineDailyProductionReportService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class LineDailyProductionReportController extends Controller
{
    public function __construct(protected LineDailyProductionReportService $reportService)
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

    public function wipLabels(Request $request, int $line_id, int $production_planning_id)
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
            $data = $this->reportService->getWipLabelsReport($line_id, $production_planning_id, $validator->validated());
            return ApiResponse::success($data, 'WIP labels report fetched successfully');
        } catch (\Throwable $e) {
            return ApiResponse::error($e->getMessage(), $this->resolveStatusCode($e));
        }
    }

    public function wipLabelsByModel(Request $request, int $line_id, int $production_model_id)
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
            $data = $this->reportService->getWipLabelsReportByModel($line_id, $production_model_id, $validator->validated());
            return ApiResponse::success($data, 'WIP labels report fetched successfully');
        } catch (\Throwable $e) {
            return ApiResponse::error($e->getMessage(), $this->resolveStatusCode($e));
        }
    }

    public function history(int $wip_label_id)
    {
        try {
            $data = $this->reportService->getWipLabelHistory($wip_label_id);
            return ApiResponse::success($data, 'WIP label history fetched successfully');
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
