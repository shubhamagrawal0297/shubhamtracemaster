<?php

// ============================================================
// Author : Kiran-Designx
// Date : 2026-07-01
// Description : API controller for Excel serial upload, stats,
//               and serial listing for the excel_upload
//               customer label generation type.
// ============================================================

namespace App\Http\Controllers\Api;

use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Services\CustomerLabelExcelSerialUploadService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class CustomerLabelExcelController extends Controller
{
    public function __construct(
        protected CustomerLabelExcelSerialUploadService $service
    ) {}

    /**
     * POST /customer-label-excel/upload
     * Upload an Excel file with SerialNo, M LOT NUMBER, MaterialCode columns.
     */
    public function upload(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'excel'          => 'required|file|mimes:xlsx,xls',
            'model_stage_id' => 'required|integer|exists:model_stages,id',
        ]);

        if ($validator->fails()) {
            return ApiResponse::error($validator->errors()->first(), 422, $validator->errors());
        }

        try {
            $result = $this->service->upload(
                $request->file('excel'),
                (int) $request->input('model_stage_id')
            );

            return ApiResponse::success($result, "Excel serials uploaded successfully. {$result['total_rows']} serials stored.");
        } catch (\RuntimeException $e) {
            return ApiResponse::error($e->getMessage(), (int) $e->getCode() ?: 422);
        } catch (\Throwable $e) {
            return ApiResponse::error('Upload failed: ' . $e->getMessage(), 500);
        }
    }

    /**
     * GET /customer-label-excel/stats
     * Returns total / consumed / remaining counts for a model+stage.
     */
    public function stats(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'production_model_id' => 'required|integer|exists:production_models,id',
            'model_stage_id'      => 'required|integer|exists:model_stages,id',
        ]);

        if ($validator->fails()) {
            return ApiResponse::error($validator->errors()->first(), 422, $validator->errors());
        }

        try {
            $stats = $this->service->getStats(
                (int) $request->input('production_model_id'),
                (int) $request->input('model_stage_id')
            );

            return ApiResponse::success($stats, 'Stats fetched');
        } catch (\Throwable $e) {
            return ApiResponse::error($e->getMessage(), 500);
        }
    }

    /**
     * GET /customer-label-excel/serials
     * Paginated list of uploaded serials for a model+stage.
     *
     * [Kiran-Designx | 2026-07-22] Added optional status filter (available|used) so the
     * frontend can filter the list by consumption status.
     */
    public function serials(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'production_model_id' => 'required|integer|exists:production_models,id',
            'model_stage_id'      => 'required|integer|exists:model_stages,id',
            'limit'               => 'nullable|integer|min:1|max:500',
            'offset'              => 'nullable|integer|min:0',
            'status'              => 'nullable|in:available,used',
        ]);

        if ($validator->fails()) {
            return ApiResponse::error($validator->errors()->first(), 422, $validator->errors());
        }

        try {
            $result = $this->service->getSerials(
                (int) $request->input('production_model_id'),
                (int) $request->input('model_stage_id'),
                (int) ($request->input('limit') ?? 100),
                (int) ($request->input('offset') ?? 0),
                $request->input('status')
            );

            return ApiResponse::success($result, 'Serials fetched');
        } catch (\Throwable $e) {
            return ApiResponse::error($e->getMessage(), 500);
        }
    }

    /**
     * POST /customer-label-excel/serials/delete
     * Bulk-deletes uploaded Excel serials that are still available (not yet used/printed).
     */
    // [Kiran-Designx | 2026-07-22] New endpoint — lets users clean up unused uploaded serials
    public function deleteSerials(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'ids'   => 'required|array|min:1',
            'ids.*' => 'integer|exists:customer_label_excel_serials,id',
        ]);

        if ($validator->fails()) {
            return ApiResponse::error($validator->errors()->first(), 422, $validator->errors());
        }

        try {
            $result = $this->service->deleteSerials(
                $request->input('ids'),
                (int) (auth()->user()->company_id ?? 0)
            );

            $message = $result['skipped'] > 0
                ? "{$result['deleted']} serial(s) deleted. {$result['skipped']} skipped (already used or not accessible)."
                : "{$result['deleted']} serial(s) deleted.";

            return ApiResponse::success($result, $message);
        } catch (\Throwable $e) {
            return ApiResponse::error('Delete failed: ' . $e->getMessage(), 500);
        }
    }
}
