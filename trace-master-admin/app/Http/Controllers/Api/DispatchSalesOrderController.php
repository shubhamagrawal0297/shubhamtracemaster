<?php

namespace App\Http\Controllers\Api;

use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Services\DispatchSalesOrderService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Throwable;

class DispatchSalesOrderController extends Controller
{
    public function __construct(protected DispatchSalesOrderService $dispatchSalesOrderService)
    {
    }

    public function index(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'search' => 'nullable|string|max:255',
            'limit' => 'nullable|integer|min:1|max:100',
            'offset' => 'nullable|integer|min:0',
        ]);

        if ($validator->fails()) {
            return ApiResponse::error($validator->errors()->first(), 422, $validator->errors());
        }

        try {
            $data = $this->dispatchSalesOrderService->listOrders($validator->validated());

            return ApiResponse::success($data, 'Dispatch orders fetched successfully');
        } catch (Throwable $e) {
            return ApiResponse::error($e->getMessage(), $this->resolveStatusCode($e));
        }
    }

    public function show(int $id)
    {
        try {
            $data = $this->dispatchSalesOrderService->getOrder($id);

            return ApiResponse::success($data, 'Dispatch order fetched successfully');
        } catch (Throwable $e) {
            return ApiResponse::error($e->getMessage(), $this->resolveStatusCode($e));
        }
    }

    // [Kiran-Designx | 2026-08-05] Ready-to-dispatch qty per model for a brand
    public function availableQuantities(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'brand_id' => 'required|integer|exists:brands,id',
        ]);

        if ($validator->fails()) {
            return ApiResponse::error($validator->errors()->first(), 422, $validator->errors());
        }

        try {
            $data = $this->dispatchSalesOrderService->availableQuantitiesByBrand(
                (int) $validator->validated()['brand_id']
            );

            return ApiResponse::success($data, 'Available quantities fetched successfully');
        } catch (Throwable $e) {
            return ApiResponse::error($e->getMessage(), $this->resolveStatusCode($e));
        }
    }

    // [Kiran-Designx | 2026-08-05] Create accepts brand_id + models[] instead of single model/qty
    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'brand_id' => 'required|integer|exists:brands,id',
            'transporter_name' => 'required|string|max:255',
            'vehicle_number' => 'required|string|max:100',
            'delivery_location' => 'required|string|max:500',
            'is_sap_order' => 'nullable|boolean',
            'loading_dock' => 'nullable|integer|in:1,2,3,4,5',
            'models' => 'required|array|min:1',
            'models.*.production_model_id' => 'required|integer|exists:production_models,id|distinct',
            'models.*.quantity' => 'required|integer|min:1|max:100000',
        ]);

        if ($validator->fails()) {
            return ApiResponse::error($validator->errors()->first(), 422, $validator->errors());
        }

        try {
            $user = auth()->user();
            $data = $this->dispatchSalesOrderService->createOrder(
                $validator->validated(),
                (int) (auth()->id() ?? 0),
                $user?->company_id !== null ? (int) $user->company_id : null
            );

            return ApiResponse::success($data, 'Dispatch order created successfully', 201);
        } catch (Throwable $e) {
            return ApiResponse::error($e->getMessage(), $this->resolveStatusCode($e));
        }
    }

    // [Kiran-Designx | 2026-08-05] Update supports optional models[] with per-model quantities
    public function update(Request $request, int $id)
    {
        $validator = Validator::make($request->all(), [
            'transporter_name' => 'required|string|max:255',
            'vehicle_number' => 'required|string|max:100',
            'delivery_location' => 'required|string|max:500',
            'loading_dock' => 'nullable|integer|in:1,2,3,4,5',
            'models' => 'nullable|array|min:1',
            'models.*.production_model_id' => 'required_with:models|integer|exists:production_models,id|distinct',
            'models.*.quantity' => 'required_with:models|integer|min:1|max:100000',
        ]);

        if ($validator->fails()) {
            return ApiResponse::error($validator->errors()->first(), 422, $validator->errors());
        }

        try {
            $data = $this->dispatchSalesOrderService->updateOrder($id, $validator->validated());

            return ApiResponse::success($data, 'Dispatch order updated successfully');
        } catch (Throwable $e) {
            return ApiResponse::error($e->getMessage(), $this->resolveStatusCode($e));
        }
    }

    public function delete(int $id)
    {
        try {
            $this->dispatchSalesOrderService->deleteOrder($id);

            return ApiResponse::success(null, 'Dispatch order deleted successfully');
        } catch (Throwable $e) {
            return ApiResponse::error($e->getMessage(), $this->resolveStatusCode($e));
        }
    }

    public function scanLabel(Request $request, int $id)
    {
        $validator = Validator::make($request->all(), [
            'customer_label' => 'required|string|max:255',
        ]);

        if ($validator->fails()) {
            return ApiResponse::error($validator->errors()->first(), 422, $validator->errors());
        }

        try {
            $data = $this->dispatchSalesOrderService->scanLabel(
                $id,
                (string) $request->customer_label
            );

            return ApiResponse::success($data, 'Customer label scanned successfully');
        } catch (Throwable $e) {
            return ApiResponse::error($e->getMessage(), $this->resolveStatusCode($e));
        }
    }

    public function deleteItem(int $id, int $itemId)
    {
        try {
            $data = $this->dispatchSalesOrderService->deleteScanItem($id, $itemId);

            return ApiResponse::success($data, 'Scanned label removed successfully');
        } catch (Throwable $e) {
            return ApiResponse::error($e->getMessage(), $this->resolveStatusCode($e));
        }
    }

    public function complete(int $id)
    {
        try {
            $data = $this->dispatchSalesOrderService->completeOrder($id);

            return ApiResponse::success($data, 'Dispatch order completed successfully');
        } catch (Throwable $e) {
            return ApiResponse::error($e->getMessage(), $this->resolveStatusCode($e));
        }
    }

    private function resolveStatusCode(Throwable $e): int
    {
        $code = (int) $e->getCode();

        return $code >= 400 && $code < 600 ? $code : 500;
    }
}
