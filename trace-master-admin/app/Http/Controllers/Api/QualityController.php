<?php

namespace App\Http\Controllers\Api;

use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Services\CustomerLabelBlockService;
use App\Services\QualityService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Throwable;

class QualityController extends Controller
{
    public function __construct(
        protected QualityService $qualityService,
        protected CustomerLabelBlockService $customerLabelBlockService
    ) {
    }

    public function lines(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'check_type' => 'nullable|string|in:oqc,elt,smog_hours,smog_12_hours',
        ]);

        if ($validator->fails()) {
            return ApiResponse::error(
                $validator->errors()->first(),
                422,
                $validator->errors()
            );
        }

        $checkType = strtolower((string) ($request->input('check_type') ?? ''));
        if (! in_array($checkType, ['oqc', 'elt', 'smog_hours', 'smog_12_hours'], true)) {
            $checkType = null;
        }

        try {
            $data = $this->qualityService->getLinesWithPlannings($checkType);

            return ApiResponse::success($data, 'Quality lines fetched successfully');
        } catch (\Throwable $e) {
            return ApiResponse::error($e->getMessage(), $this->resolveStatusCode($e));
        }
    }

    public function plannings(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'check_type' => 'nullable|string|in:oqc,elt',
        ]);

        if ($validator->fails()) {
            return ApiResponse::error(
                $validator->errors()->first(),
                422,
                $validator->errors()
            );
        }

        $checkType = strtolower((string) ($request->input('check_type') ?? ''));
        if (! in_array($checkType, ['oqc', 'elt'], true)) {
            $checkType = null;
        }

        try {
            $data = $this->qualityService->getPlannings($checkType);

            return ApiResponse::success($data, 'Quality production plannings fetched successfully');
        } catch (\Throwable $e) {
            return ApiResponse::error($e->getMessage(), $this->resolveStatusCode($e));
        }
    }

    public function scanCustomerLabel(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'customer_label' => 'required|string|max:255',
            'check_type' => 'nullable|string|in:oqc,elt,smog_hours,smog_12_hours',
        ]);

        if ($validator->fails()) {
            return ApiResponse::error(
                $validator->errors()->first(),
                422,
                $validator->errors()
            );
        }

        $checkType = strtolower((string) ($request->input('check_type') ?? ''));
        if (! in_array($checkType, ['oqc', 'elt', 'smog_hours', 'smog_12_hours'], true)) {
            $checkType = null;
        }

        try {
            $data = $this->qualityService->scanCustomerLabel(
                (string) $request->customer_label,
                $checkType
            );

            return ApiResponse::success($data, 'Customer label matched successfully');
        } catch (\InvalidArgumentException $e) {
            return ApiResponse::error($e->getMessage(), 422);
        } catch (\RuntimeException $e) {
            return ApiResponse::error($e->getMessage(), (int) $e->getCode() ?: 422);
        } catch (\Throwable $e) {
            return ApiResponse::error($e->getMessage(), $this->resolveStatusCode($e));
        }
    }

    public function submitOqcExcel(Request $request)
    {
        return $this->submitQualityExcel($request, 'oqc');
    }

    public function submitEltExcel(Request $request)
    {
        return $this->submitQualityExcel($request, 'elt');
    }

    public function smogHoursScans(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'limit' => 'nullable|integer|min:1|max:100',
            'offset' => 'nullable|integer|min:0',
            'search' => 'nullable|string|max:255',
        ]);

        if ($validator->fails()) {
            return ApiResponse::error(
                $validator->errors()->first(),
                422,
                $validator->errors()
            );
        }

        try {
            $data = $this->qualityService->getSmogHoursScans(
                (int) ($request->input('limit') ?? 10),
                (int) ($request->input('offset') ?? 0),
                (string) ($request->input('search') ?? '')
            );

            return ApiResponse::success($data, 'Smog 6 Hours scans fetched successfully');
        } catch (\Throwable $e) {
            return ApiResponse::error($e->getMessage(), $this->resolveStatusCode($e));
        }
    }

    public function submitSmogHoursScan(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'customer_label' => 'required|string|max:255',
            'status' => 'required|string|in:OK,NG',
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
            $data = $this->qualityService->submitSmogHoursScan(
                (string) $request->customer_label,
                (string) $request->status,
                $request->filled('remark') ? (string) $request->remark : null
            );

            return ApiResponse::success($data, 'Smog 6 Hours scan processed');
        } catch (\InvalidArgumentException $e) {
            return ApiResponse::error($e->getMessage(), 422);
        } catch (\RuntimeException $e) {
            return ApiResponse::error($e->getMessage(), (int) $e->getCode() ?: 422);
        } catch (\Throwable $e) {
            return ApiResponse::error($e->getMessage(), $this->resolveStatusCode($e));
        }
    }

    public function smog12HoursScans(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'limit' => 'nullable|integer|min:1|max:100',
            'offset' => 'nullable|integer|min:0',
            'search' => 'nullable|string|max:255',
        ]);

        if ($validator->fails()) {
            return ApiResponse::error(
                $validator->errors()->first(),
                422,
                $validator->errors()
            );
        }

        try {
            $data = $this->qualityService->getSmog12HoursScans(
                (int) ($request->input('limit') ?? 10),
                (int) ($request->input('offset') ?? 0),
                (string) ($request->input('search') ?? '')
            );

            return ApiResponse::success($data, 'Smog 12 Hours scans fetched successfully');
        } catch (\Throwable $e) {
            return ApiResponse::error($e->getMessage(), $this->resolveStatusCode($e));
        }
    }

    public function submitSmog12HoursScan(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'customer_label' => 'required|string|max:255',
            'status' => 'required|string|in:OK,NG,BYPASS',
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
            $data = $this->qualityService->submitSmog12HoursScan(
                (string) $request->customer_label,
                (string) $request->status,
                $request->filled('remark') ? (string) $request->remark : null
            );

            return ApiResponse::success($data, 'Smog 12 Hours scan processed');
        } catch (\InvalidArgumentException $e) {
            return ApiResponse::error($e->getMessage(), 422);
        } catch (\RuntimeException $e) {
            return ApiResponse::error($e->getMessage(), (int) $e->getCode() ?: 422);
        } catch (\Throwable $e) {
            return ApiResponse::error($e->getMessage(), $this->resolveStatusCode($e));
        }
    }

    public function updateSmogHoursDuration(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'production_planning_id' => 'required|integer|min:1',
            'smog_hours_duration' => 'required|string|max:8',
        ]);

        if ($validator->fails()) {
            return ApiResponse::error(
                $validator->errors()->first(),
                422,
                $validator->errors()
            );
        }

        try {
            $data = $this->qualityService->updateSmogHoursDuration(
                (int) $request->production_planning_id,
                (string) $request->smog_hours_duration
            );

            return ApiResponse::success($data, 'Smog 6 Hours duration updated successfully');
        } catch (\InvalidArgumentException $e) {
            return ApiResponse::error($e->getMessage(), 422);
        } catch (\RuntimeException $e) {
            return ApiResponse::error($e->getMessage(), (int) $e->getCode() ?: 422);
        } catch (\Throwable $e) {
            return ApiResponse::error($e->getMessage(), $this->resolveStatusCode($e));
        }
    }

    public function blockedCustomerSerialSample()
    {
        return $this->customerLabelBlockService->downloadSampleExcel();
    }

    // [Kiran-Designx | 2026-06-30] Added status param to support blocked/unblocked list toggle
    public function blockedCustomerSerials(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'limit' => 'nullable|integer|min:1|max:100',
            'offset' => 'nullable|integer|min:0',
            'search' => 'nullable|string|max:255',
            'status' => 'nullable|string|in:blocked,unblocked',
        ]);

        if ($validator->fails()) {
            return ApiResponse::error(
                $validator->errors()->first(),
                422,
                $validator->errors()
            );
        }

        try {
            $data = $this->customerLabelBlockService->listBlockedLabels(
                (int) ($request->input('limit') ?? 10),
                (int) ($request->input('offset') ?? 0),
                (string) ($request->input('search') ?? ''),
                (string) ($request->input('status') ?? 'blocked')
            );

            return ApiResponse::success($data, 'Blocked customer serials fetched successfully');
        } catch (\Throwable $e) {
            return ApiResponse::error($e->getMessage(), $this->resolveStatusCode($e));
        }
    }

    public function uploadBlockedCustomerSerials(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'excel' => 'required|file|mimes:xlsx,xls|max:51200',
            'action' => 'nullable|string|in:block,unblock',
        ]);

        if ($validator->fails()) {
            return ApiResponse::error(
                $validator->errors()->first(),
                422,
                $validator->errors()
            );
        }

        $file = $request->file('excel');
        if (! $file || ! $file->isValid()) {
            return ApiResponse::error('Invalid Excel upload.', 422);
        }

        $action = strtolower((string) ($request->input('action') ?? 'block'));
        if (! in_array($action, ['block', 'unblock'], true)) {
            $action = 'block';
        }

        try {
            $data = $this->customerLabelBlockService->uploadBlockExcel(
                $file,
                (int) (auth()->id() ?? 0),
                $action
            );

            if ($action === 'unblock') {
                $message = sprintf(
                    'Unblocked %d label(s). %d were not blocked. %d not found.',
                    (int) ($data['labels_unblocked'] ?? 0),
                    (int) ($data['labels_not_blocked'] ?? 0),
                    (int) $data['labels_not_found']
                );
            } else {
                $message = sprintf(
                    'Blocked %d label(s). %d already blocked. %d not found.',
                    (int) ($data['labels_blocked'] ?? 0),
                    (int) ($data['labels_already_blocked'] ?? 0),
                    (int) $data['labels_not_found']
                );
            }

            return ApiResponse::success($data, $message);
        } catch (\InvalidArgumentException $e) {
            return ApiResponse::error($e->getMessage(), 422);
        } catch (\RuntimeException $e) {
            return ApiResponse::error($e->getMessage(), (int) $e->getCode() ?: 422);
        } catch (\Throwable $e) {
            return ApiResponse::error($e->getMessage(), $this->resolveStatusCode($e));
        }
    }

    public function unblockCustomerSerial(Request $request, int $id)
    {
        if ($id <= 0) {
            return ApiResponse::error('Invalid customer serial ID.', 422);
        }

        $validator = Validator::make($request->all(), [
            'reason' => 'required|string|max:2000',
        ]);

        if ($validator->fails()) {
            return ApiResponse::error(
                $validator->errors()->first(),
                422,
                $validator->errors()
            );
        }

        try {
            $data = $this->customerLabelBlockService->unblockSingleLabel(
                $id,
                (int) (auth()->id() ?? 0),
                (string) $request->input('reason')
            );

            return ApiResponse::success($data, 'Customer serial unblocked successfully.');
        } catch (\InvalidArgumentException $e) {
            return ApiResponse::error($e->getMessage(), (int) $e->getCode() ?: 422);
        } catch (\RuntimeException $e) {
            return ApiResponse::error($e->getMessage(), (int) $e->getCode() ?: 422);
        } catch (\Throwable $e) {
            return ApiResponse::error($e->getMessage(), $this->resolveStatusCode($e));
        }
    }

    private function submitQualityExcel(Request $request, string $kind): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'customer_label' => 'required|string|max:255',
            'excel' => 'required|file|mimes:xlsx,xls|max:51200',
        ]);

        if ($validator->fails()) {
            return ApiResponse::error(
                $validator->errors()->first(),
                422,
                $validator->errors()
            );
        }

        $file = $request->file('excel');
        if (! $file || ! $file->isValid()) {
            return ApiResponse::error('Invalid Excel upload.', 422);
        }

        $message = $kind === 'elt' ? 'ELT results saved successfully' : 'OQC results saved successfully';

        try {
            $data = $kind === 'elt'
                ? $this->qualityService->submitEltExcel($file, (string) $request->customer_label)
                : $this->qualityService->submitOqcExcel($file, (string) $request->customer_label);

            return ApiResponse::success($data, $message);
        } catch (\InvalidArgumentException $e) {
            return ApiResponse::error($e->getMessage(), 422);
        } catch (\RuntimeException $e) {
            return ApiResponse::error($e->getMessage(), $this->resolveRuntimeStatusCode($e));
        } catch (Throwable $e) {
            return ApiResponse::error(
                'Could not process the Excel file. '.$e->getMessage(),
                422
            );
        }
    }

    private function resolveRuntimeStatusCode(\RuntimeException $e): int
    {
        $code = (int) $e->getCode();

        return $code >= 400 && $code < 600 ? $code : 422;
    }

    private function resolveStatusCode(\Throwable $e): int
    {
        $code = (int) $e->getCode();

        return $code >= 400 && $code < 600 ? $code : 500;
    }
}
