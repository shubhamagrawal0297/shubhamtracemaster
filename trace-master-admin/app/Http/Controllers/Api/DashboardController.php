<?php

namespace App\Http\Controllers\Api;

use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Services\DashboardService;

class DashboardController extends Controller
{
    public function __construct(protected DashboardService $dashboardService)
    {
    }

    public function kpi()
    {
        try {
            $data = $this->dashboardService->getKpis();
            return ApiResponse::success($data, 'Dashboard KPI fetched successfully');
        } catch (\Throwable $e) {
            $code = (int) $e->getCode();
            $statusCode = ($code >= 400 && $code < 600) ? $code : 500;
            return ApiResponse::error($e->getMessage(), $statusCode);
        }
    }

    public function planningVsActual()
    {
        try {
            $data = $this->dashboardService->getPlanningVsActual();
            return ApiResponse::success($data, 'Planning vs actual fetched successfully');
        } catch (\Throwable $e) {
            $code = (int) $e->getCode();
            $statusCode = ($code >= 400 && $code < 600) ? $code : 500;
            return ApiResponse::error($e->getMessage(), $statusCode);
        }
    }
}
