<?php
// ============================================================
// Author : Kiran-Designx
// Date : 2026-09-01
// Description : API endpoints for Quality Reports (Smog 6/12 Hours).
// ============================================================

namespace App\Http\Controllers\Api;

use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Services\QualityReportService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class QualityReportController extends Controller
{
    public function __construct(protected QualityReportService $qualityReportService)
    {
    }

    public function smogHoursReport(Request $request)
    {
        return $this->smogReport($request, 'smog_hours');
    }

    public function smog12HoursReport(Request $request)
    {
        return $this->smogReport($request, 'smog_12_hours');
    }

    // [Kiran-Designx | 2026-09-01] Detail export payload for per-model Smog 6 Hours Excel report
    public function smogHoursDetailReport(Request $request)
    {
        return $this->smogDetailReport($request, 'smog_hours');
    }

    // [Kiran-Designx | 2026-09-01] Detail export payload for per-model Smog 12 Hours Excel report
    public function smog12HoursDetailReport(Request $request)
    {
        return $this->smogDetailReport($request, 'smog_12_hours');
    }

    // [Kiran-Designx | 2026-09-07] OQC upload-wise report list for Quality Reports
    public function oqcUploadReport(Request $request)
    {
        return $this->qualityUploadReport($request, 'oqc');
    }

    // [Kiran-Designx | 2026-09-07] ELT upload-wise report list for Quality Reports
    public function eltUploadReport(Request $request)
    {
        return $this->qualityUploadReport($request, 'elt');
    }

    // [Kiran-Designx | 2026-09-07] Download stored OQC Excel from upload record
    public function downloadOqcUploadExcel(int $uploadId)
    {
        return $this->downloadQualityUploadExcel($uploadId, 'oqc');
    }

    // [Kiran-Designx | 2026-09-07] Download stored ELT Excel from upload record
    public function downloadEltUploadExcel(int $uploadId)
    {
        return $this->downloadQualityUploadExcel($uploadId, 'elt');
    }

    private function qualityUploadReport(Request $request, string $uploadType)
    {
        $validator = Validator::make($request->all(), [
            'from_date' => 'required|date',
            'to_date' => 'required|date|after_or_equal:from_date',
        ]);

        if ($validator->fails()) {
            return ApiResponse::error(
                $validator->errors()->first(),
                422,
                $validator->errors()
            );
        }

        try {
            $data = $this->qualityReportService->getQualityUploadReport(
                (string) $request->from_date,
                (string) $request->to_date,
                $uploadType
            );

            $message = $uploadType === 'elt'
                ? 'ELT report fetched successfully'
                : 'OQC report fetched successfully';

            return ApiResponse::success($data, $message);
        } catch (\Throwable $e) {
            return ApiResponse::error($e->getMessage(), $this->resolveStatusCode($e));
        }
    }

    private function downloadQualityUploadExcel(int $uploadId, string $uploadType)
    {
        try {
            return $this->qualityReportService->downloadQualityUploadExcel($uploadId, $uploadType);
        } catch (\Throwable $e) {
            return ApiResponse::error($e->getMessage(), $this->resolveStatusCode($e));
        }
    }

    private function smogReport(Request $request, string $smogType)
    {
        $validator = Validator::make($request->all(), [
            'from_date' => 'required|date',
            'to_date' => 'required|date|after_or_equal:from_date',
        ]);

        if ($validator->fails()) {
            return ApiResponse::error(
                $validator->errors()->first(),
                422,
                $validator->errors()
            );
        }

        try {
            $data = $this->qualityReportService->getSmogSummaryReport(
                (string) $request->from_date,
                (string) $request->to_date,
                $smogType
            );

            $message = $smogType === 'smog_12_hours'
                ? 'Smog 12 Hours report fetched successfully'
                : 'Smog 6 Hours report fetched successfully';

            return ApiResponse::success($data, $message);
        } catch (\Throwable $e) {
            return ApiResponse::error($e->getMessage(), $this->resolveStatusCode($e));
        }
    }

    private function smogDetailReport(Request $request, string $smogType)
    {
        $validator = Validator::make($request->all(), [
            'from_date' => 'required|date',
            'to_date' => 'required|date|after_or_equal:from_date',
            'production_model_id' => 'required|integer|min:1',
        ]);

        if ($validator->fails()) {
            return ApiResponse::error(
                $validator->errors()->first(),
                422,
                $validator->errors()
            );
        }

        try {
            $data = $this->qualityReportService->getSmogDetailReport(
                (string) $request->from_date,
                (string) $request->to_date,
                (int) $request->production_model_id,
                $smogType
            );

            $message = $smogType === 'smog_12_hours'
                ? 'Smog 12 Hours detail report fetched successfully'
                : 'Smog 6 Hours detail report fetched successfully';

            return ApiResponse::success($data, $message);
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
