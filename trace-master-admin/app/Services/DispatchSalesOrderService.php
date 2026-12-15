<?php

// ============================================================
// Author : Kiran-Designx
// Date : 2026-08-05
// Description : Dispatch sales order business logic — multi-model
// lines, brand selection, available qty, and per-model scan caps.
// ============================================================

namespace App\Services;

use App\Models\Brand;
use App\Models\CustomerLabel;
use App\Models\CustomerLabelQuality;
use App\Models\DispatchSalesOrder;
use App\Models\DispatchSalesOrderItem;
use App\Models\DispatchSalesOrderProductionModel;
use App\Models\ProductionModel;
use Illuminate\Support\Facades\DB;

class DispatchSalesOrderService
{
    /**
     * @param  array{
     *   brand_id: int,
     *   transporter_name: string,
     *   vehicle_number: string,
     *   delivery_location: string,
     *   loading_dock?: int|null,
     *   is_sap_order?: bool|int,
     *   models: list<array{production_model_id: int, quantity: int}>
     * }  $payload
     */
    public function createOrder(array $payload, int $userId, ?int $companyId): array
    {
        $brandId = (int) $payload['brand_id'];
        $brand = Brand::query()->find($brandId);
        if (! $brand) {
            throw new \RuntimeException('Brand not found.', 404);
        }

        $modelRows = $this->normalizeModelRows($payload['models'] ?? []);
        $this->assertModelsBelongToBrand($modelRows, $brandId);

        $totalQuantity = array_sum(array_column($modelRows, 'quantity'));
        $firstModelId = (int) $modelRows[0]['production_model_id'];

        $order = DB::transaction(function () use ($payload, $userId, $companyId, $brandId, $modelRows, $totalQuantity, $firstModelId) {
            $order = DispatchSalesOrder::query()->create([
                'company_id' => $companyId,
                'brand_id' => $brandId,
                'production_model_id' => $firstModelId,
                'transporter_name' => trim((string) $payload['transporter_name']),
                'vehicle_number' => trim((string) $payload['vehicle_number']),
                'delivery_location' => trim((string) $payload['delivery_location']),
                'loading_dock' => $this->normalizeLoadingDock($payload['loading_dock'] ?? null),
                'quantity' => $totalQuantity,
                'is_sap_order' => (bool) ($payload['is_sap_order'] ?? false),
                'status' => DispatchSalesOrder::STATUS_PENDING,
                'created_by' => $userId > 0 ? $userId : null,
            ]);

            foreach ($modelRows as $row) {
                DispatchSalesOrderProductionModel::query()->create([
                    'dispatch_sales_order_id' => (int) $order->id,
                    'production_model_id' => (int) $row['production_model_id'],
                    'quantity' => (int) $row['quantity'],
                ]);
            }

            return $order;
        });

        return $this->formatOrderRow(
            $order->fresh([
                'productionModel:id,name',
                'brand:id,name',
                'productionModels.productionModel:id,name',
            ])->loadCount('items')
        );
    }

    /**
     * @param  array{
     *   transporter_name: string,
     *   vehicle_number: string,
     *   delivery_location: string,
     *   loading_dock?: int|null,
     *   models?: list<array{production_model_id: int, quantity: int}>
     * }  $payload
     */
    public function updateOrder(int $orderId, array $payload): array
    {
        $order = DispatchSalesOrder::query()
            ->with('productionModels')
            ->find($orderId);
        if (! $order) {
            throw new \RuntimeException('Dispatch order not found.', 404);
        }

        if ((int) $order->status === DispatchSalesOrder::STATUS_COMPLETED) {
            throw new \InvalidArgumentException('Completed dispatch orders cannot be edited.', 422);
        }

        $scannedByModel = $this->scannedCountsByModelId($orderId);

        DB::transaction(function () use ($order, $payload, $scannedByModel) {
            if (array_key_exists('models', $payload) && is_array($payload['models'])) {
                $modelRows = $this->normalizeModelRows($payload['models']);
                $this->assertModelsBelongToBrand($modelRows, (int) $order->brand_id);
                $this->syncOrderModels($order, $modelRows, $scannedByModel);
            }

            $order->refresh();
            $order->load('productionModels');

            $totalQuantity = (int) $order->productionModels->sum('quantity');
            $scannedCount = array_sum($scannedByModel);

            foreach ($order->productionModels as $line) {
                $scanned = (int) ($scannedByModel[(int) $line->production_model_id] ?? 0);
                if ((int) $line->quantity < $scanned) {
                    throw new \InvalidArgumentException(
                        'Quantity cannot be less than scanned count ('.$scanned.') for a model.',
                        422
                    );
                }
            }

            $order->transporter_name = trim((string) $payload['transporter_name']);
            $order->vehicle_number = trim((string) $payload['vehicle_number']);
            $order->delivery_location = trim((string) $payload['delivery_location']);
            $order->loading_dock = $this->normalizeLoadingDock($payload['loading_dock'] ?? null);
            $order->quantity = $totalQuantity;
            $order->production_model_id = (int) ($order->productionModels->first()?->production_model_id ?? $order->production_model_id);
            $order->status = $scannedCount >= $totalQuantity && $scannedCount > 0
                ? DispatchSalesOrder::STATUS_COMPLETED
                : DispatchSalesOrder::STATUS_PENDING;
            $order->save();
        });

        return $this->getOrder($orderId);
    }

    public function deleteOrder(int $orderId): void
    {
        $order = DispatchSalesOrder::query()->find($orderId);
        if (! $order) {
            throw new \RuntimeException('Dispatch order not found.', 404);
        }

        $order->delete();
    }

    public function listOrders(array $filters): array
    {
        $search = trim((string) ($filters['search'] ?? ''));
        $limit = max(1, min(100, (int) ($filters['limit'] ?? 10)));
        $offset = max(0, (int) ($filters['offset'] ?? 0));

        $query = DispatchSalesOrder::query()
            ->with([
                'productionModel:id,name',
                'brand:id,name',
                'productionModels.productionModel:id,name',
            ])
            ->withCount('items')
            ->orderByDesc('id');

        if ($search !== '') {
            $query->where(function ($sub) use ($search) {
                $sub->where('id', (int) $search)
                    ->orWhere('transporter_name', 'like', '%'.$search.'%')
                    ->orWhere('vehicle_number', 'like', '%'.$search.'%')
                    ->orWhere('delivery_location', 'like', '%'.$search.'%')
                    ->orWhereHas('productionModel', fn ($m) => $m->where('name', 'like', '%'.$search.'%'))
                    ->orWhereHas(
                        'productionModels.productionModel',
                        fn ($m) => $m->where('name', 'like', '%'.$search.'%')
                    );
            });
        }

        $total = (clone $query)->count();
        $rows = $query->offset($offset)->limit($limit)->get()
            ->map(fn (DispatchSalesOrder $order) => $this->formatOrderRow($order))
            ->values()
            ->all();

        return [
            'total' => $total,
            'limit' => $limit,
            'offset' => $offset,
            'records' => $rows,
        ];
    }

    public function getOrder(int $orderId): array
    {
        $order = DispatchSalesOrder::query()
            ->with([
                'productionModel:id,name',
                'brand:id,name',
                'productionModels.productionModel:id,name',
                'items',
            ])
            ->withCount('items')
            ->find($orderId);

        if (! $order) {
            throw new \RuntimeException('Dispatch order not found.', 404);
        }

        $data = $this->formatOrderRow($order);
        $data['items'] = $order->items
            ->sortByDesc('id')
            ->values()
            ->map(fn (DispatchSalesOrderItem $item) => [
                'id' => (int) $item->id,
                'customer_label_id' => (int) $item->customer_label_id,
                'customer_label' => (string) $item->customer_label,
                'production_model_id' => $item->production_model_id !== null
                    ? (int) $item->production_model_id
                    : null,
                'dispatch_sales_order_production_model_id' => $item->dispatch_sales_order_production_model_id !== null
                    ? (int) $item->dispatch_sales_order_production_model_id
                    : null,
                'scanned_at' => optional($item->created_at)->toIso8601String(),
            ])
            ->all();

        return $data;
    }

    /**
     * Available (ready-to-dispatch) quantity per production model for a brand.
     *
     * @return list<array{production_model_id: int, model_name: string, available_qty: int}>
     */
    public function availableQuantitiesByBrand(int $brandId): array
    {
        $brand = Brand::query()->find($brandId);
        if (! $brand) {
            throw new \RuntimeException('Brand not found.', 404);
        }

        $models = ProductionModel::query()
            ->where('brand_id', $brandId)
            ->where('status', 1)
            ->orderBy('name')
            ->get(['id', 'name']);

        if ($models->isEmpty()) {
            return [];
        }

        $modelIds = $models->pluck('id')->map(fn ($id) => (int) $id)->all();

        // [Kiran-Designx | 2026-08-05] Ready-to-dispatch = Smog OK, not blocked, not already on any dispatch
        $counts = CustomerLabel::query()
            ->selectRaw('customer_labels.production_model_id, COUNT(*) as available_qty')
            ->join('customer_label_qualities', 'customer_label_qualities.customer_label_id', '=', 'customer_labels.id')
            ->whereIn('customer_labels.production_model_id', $modelIds)
            ->where(function ($q) {
                $q->where('customer_labels.is_blocked', false)
                    ->orWhereNull('customer_labels.is_blocked');
            })
            ->whereRaw('UPPER(customer_label_qualities.status_smog_hours) = ?', ['OK'])
            ->whereNotExists(function ($sub) {
                $sub->selectRaw('1')
                    ->from('dispatch_sales_order_items')
                    ->whereColumn('dispatch_sales_order_items.customer_label_id', 'customer_labels.id')
                    ->whereNull('dispatch_sales_order_items.deleted_at');
            })
            ->groupBy('customer_labels.production_model_id')
            ->pluck('available_qty', 'production_model_id');

        return $models->map(fn (ProductionModel $model) => [
            'production_model_id' => (int) $model->id,
            'model_name' => (string) $model->name,
            'available_qty' => (int) ($counts[(int) $model->id] ?? 0),
        ])->values()->all();
    }

    /**
     * Validate and persist a scanned customer label immediately.
     *
     * @return array{
     *   order: array<string, mixed>,
     *   item: array{
     *     id: int,
     *     customer_label_id: int,
     *     customer_label: string,
     *     scanned_at: string|null,
     *     smog_status: string,
     *     smog_verified_at: string|null
     *   }
     * }
     */
    public function scanLabel(int $orderId, string $scannedLabel): array
    {
        $order = DispatchSalesOrder::query()
            ->with('productionModels.productionModel:id,name')
            ->find($orderId);
        if (! $order) {
            throw new \RuntimeException('Dispatch order not found.', 404);
        }

        if ((int) $order->status === DispatchSalesOrder::STATUS_COMPLETED) {
            throw new \RuntimeException('This dispatch order is already completed.', 422);
        }

        [$label, $orderModelLine] = $this->resolveEligibleCustomerLabel($order, $scannedLabel);

        $existingInOrder = DispatchSalesOrderItem::query()
            ->where('dispatch_sales_order_id', $orderId)
            ->where('customer_label_id', (int) $label->id)
            ->exists();

        if ($existingInOrder) {
            throw new \InvalidArgumentException('This customer label is already scanned for this dispatch order.', 422);
        }

        $alreadyDispatched = DispatchSalesOrderItem::query()
            ->where('customer_label_id', (int) $label->id)
            ->where('dispatch_sales_order_id', '!=', $orderId)
            ->exists();

        if ($alreadyDispatched) {
            throw new \InvalidArgumentException('This customer label is already linked to another dispatch order.', 422);
        }

        $modelScannedCount = (int) DispatchSalesOrderItem::query()
            ->where('dispatch_sales_order_id', $orderId)
            ->where('production_model_id', (int) $orderModelLine->production_model_id)
            ->count();

        if ($modelScannedCount >= (int) $orderModelLine->quantity) {
            throw new \InvalidArgumentException(
                'Quantity limit reached for model '.$orderModelLine->productionModel?->name.'.',
                422
            );
        }

        $totalScanned = (int) DispatchSalesOrderItem::query()
            ->where('dispatch_sales_order_id', $orderId)
            ->count();

        if ($totalScanned >= (int) $order->quantity) {
            throw new \InvalidArgumentException('Dispatch order quantity limit has been reached.', 422);
        }

        $quality = CustomerLabelQuality::query()
            ->where('customer_label_id', (int) $label->id)
            ->first();

        $item = DB::transaction(function () use ($order, $label, $orderModelLine) {
            return DispatchSalesOrderItem::query()->create([
                'dispatch_sales_order_id' => (int) $order->id,
                'dispatch_sales_order_production_model_id' => (int) $orderModelLine->id,
                'production_model_id' => (int) $orderModelLine->production_model_id,
                'customer_label_id' => (int) $label->id,
                'customer_label' => (string) $label->customer_label,
            ]);
        });

        return [
            'order' => $this->getOrder($orderId),
            'item' => [
                'id' => (int) $item->id,
                'customer_label_id' => (int) $item->customer_label_id,
                'customer_label' => (string) $item->customer_label,
                'scanned_at' => optional($item->created_at)->toIso8601String(),
                'smog_status' => (string) ($quality?->status_smog_hours ?? ''),
                'smog_verified_at' => $quality?->status_smog_hours_at?->toIso8601String(),
            ],
        ];
    }

    public function deleteScanItem(int $orderId, int $itemId): array
    {
        $order = DispatchSalesOrder::query()->find($orderId);
        if (! $order) {
            throw new \RuntimeException('Dispatch order not found.', 404);
        }

        if ((int) $order->status === DispatchSalesOrder::STATUS_COMPLETED) {
            throw new \RuntimeException('This dispatch order is already completed.', 422);
        }

        $item = DispatchSalesOrderItem::query()
            ->where('dispatch_sales_order_id', $orderId)
            ->where('id', $itemId)
            ->first();

        if (! $item) {
            throw new \RuntimeException('Scanned label not found for this dispatch order.', 404);
        }

        DB::transaction(function () use ($item) {
            $item->delete();
        });

        return $this->getOrder($orderId);
    }

    public function completeOrder(int $orderId): array
    {
        $order = DispatchSalesOrder::query()->find($orderId);
        if (! $order) {
            throw new \RuntimeException('Dispatch order not found.', 404);
        }

        if ((int) $order->status === DispatchSalesOrder::STATUS_COMPLETED) {
            throw new \RuntimeException('This dispatch order is already completed.', 422);
        }

        $scannedCount = (int) DispatchSalesOrderItem::query()
            ->where('dispatch_sales_order_id', $orderId)
            ->count();

        if ($scannedCount <= 0) {
            throw new \InvalidArgumentException('Scan at least one customer label before completing dispatch.', 422);
        }

        $order->status = DispatchSalesOrder::STATUS_COMPLETED;
        $order->save();

        return $this->getOrder($orderId);
    }

    /**
     * @return array{0: CustomerLabel, 1: DispatchSalesOrderProductionModel}
     */
    private function resolveEligibleCustomerLabel(DispatchSalesOrder $order, string $scannedLabel): array
    {
        $scanned = trim($scannedLabel);
        if ($scanned === '') {
            throw new \InvalidArgumentException('Customer label is required.', 422);
        }

        $label = CustomerLabel::query()
            ->where('customer_label', $scanned)
            ->first();

        if (! $label) {
            throw new \RuntimeException('Customer label not found.', 404);
        }

        $labelModelId = (int) ($label->production_model_id ?? 0);
        if ($labelModelId <= 0) {
            $labelModelId = (int) \App\Models\ProductionPlanning::query()
                ->where('id', (int) $label->production_planning_id)
                ->value('production_model_id');
        }

        $order->loadMissing('productionModels.productionModel:id,name');
        $allowedModelIds = $order->productionModels
            ->pluck('production_model_id')
            ->map(fn ($id) => (int) $id)
            ->filter()
            ->values()
            ->all();

        // Backward compat: single-model header when lines were not migrated
        if ($allowedModelIds === [] && (int) $order->production_model_id > 0) {
            $allowedModelIds = [(int) $order->production_model_id];
        }

        if ($labelModelId <= 0 || ! in_array($labelModelId, $allowedModelIds, true)) {
            throw new \InvalidArgumentException('Customer label does not belong to a model on this dispatch order.', 422);
        }

        $orderModelLine = $order->productionModels
            ->first(fn (DispatchSalesOrderProductionModel $line) => (int) $line->production_model_id === $labelModelId);

        if (! $orderModelLine) {
            throw new \InvalidArgumentException('Customer label does not belong to a model on this dispatch order.', 422);
        }

        $quality = CustomerLabelQuality::query()
            ->where('customer_label_id', (int) $label->id)
            ->first();

        if (! $quality || strtoupper((string) $quality->status_smog_hours) !== 'OK') {
            throw new \InvalidArgumentException('Customer label must complete Smog 6 Hours with OK status before dispatch.', 422);
        }

        if ($label->is_blocked) {
            throw new \InvalidArgumentException('This customer serial is blocked and cannot be dispatched.', 422);
        }

        return [$label, $orderModelLine];
    }

    /**
     * @param  list<array{production_model_id?: mixed, quantity?: mixed}>  $models
     * @return list<array{production_model_id: int, quantity: int}>
     */
    private function normalizeModelRows(array $models): array
    {
        if ($models === []) {
            throw new \InvalidArgumentException('At least one production model is required.', 422);
        }

        $normalized = [];
        $seen = [];

        foreach ($models as $row) {
            $modelId = (int) ($row['production_model_id'] ?? 0);
            $quantity = (int) ($row['quantity'] ?? 0);

            if ($modelId <= 0) {
                throw new \InvalidArgumentException('Invalid production model selected.', 422);
            }
            if ($quantity < 1) {
                throw new \InvalidArgumentException('Each model quantity must be at least 1.', 422);
            }
            if ($quantity > 100000) {
                throw new \InvalidArgumentException('Each model quantity cannot exceed 100000.', 422);
            }
            if (isset($seen[$modelId])) {
                throw new \InvalidArgumentException('Duplicate production models are not allowed on one dispatch order.', 422);
            }

            $seen[$modelId] = true;
            $normalized[] = [
                'production_model_id' => $modelId,
                'quantity' => $quantity,
            ];
        }

        return $normalized;
    }

    /**
     * @param  list<array{production_model_id: int, quantity: int}>  $modelRows
     */
    private function assertModelsBelongToBrand(array $modelRows, int $brandId): void
    {
        $ids = array_column($modelRows, 'production_model_id');
        $models = ProductionModel::query()
            ->whereIn('id', $ids)
            ->get(['id', 'brand_id', 'name', 'status']);

        if ($models->count() !== count($ids)) {
            throw new \InvalidArgumentException('One or more production models were not found.', 422);
        }

        foreach ($models as $model) {
            if ((int) $model->brand_id !== $brandId) {
                throw new \InvalidArgumentException(
                    'Production model "'.$model->name.'" does not belong to the selected brand.',
                    422
                );
            }
            if ((int) $model->status !== 1) {
                throw new \InvalidArgumentException(
                    'Production model "'.$model->name.'" is not active.',
                    422
                );
            }
        }
    }

    /**
     * @param  list<array{production_model_id: int, quantity: int}>  $modelRows
     * @param  array<int, int>  $scannedByModel
     */
    private function syncOrderModels(
        DispatchSalesOrder $order,
        array $modelRows,
        array $scannedByModel
    ): void {
        $existing = $order->productionModels->keyBy(fn ($line) => (int) $line->production_model_id);
        $incomingIds = [];

        foreach ($modelRows as $row) {
            $modelId = (int) $row['production_model_id'];
            $quantity = (int) $row['quantity'];
            $incomingIds[] = $modelId;
            $scanned = (int) ($scannedByModel[$modelId] ?? 0);

            if ($quantity < $scanned) {
                throw new \InvalidArgumentException(
                    'Quantity cannot be less than scanned count ('.$scanned.') for a model.',
                    422
                );
            }

            if ($existing->has($modelId)) {
                $line = $existing->get($modelId);
                $line->quantity = $quantity;
                $line->save();
            } else {
                DispatchSalesOrderProductionModel::query()->create([
                    'dispatch_sales_order_id' => (int) $order->id,
                    'production_model_id' => $modelId,
                    'quantity' => $quantity,
                ]);
            }
        }

        foreach ($existing as $modelId => $line) {
            if (in_array((int) $modelId, $incomingIds, true)) {
                continue;
            }

            $scanned = (int) ($scannedByModel[(int) $modelId] ?? 0);
            if ($scanned > 0) {
                throw new \InvalidArgumentException(
                    'Cannot remove a production model that already has scanned labels.',
                    422
                );
            }

            $line->delete();
        }
    }

    /**
     * @return array<int, int>
     */
    private function scannedCountsByModelId(int $orderId): array
    {
        return DispatchSalesOrderItem::query()
            ->where('dispatch_sales_order_id', $orderId)
            ->whereNotNull('production_model_id')
            ->selectRaw('production_model_id, COUNT(*) as scanned_count')
            ->groupBy('production_model_id')
            ->pluck('scanned_count', 'production_model_id')
            ->map(fn ($count) => (int) $count)
            ->all();
    }

    private function normalizeLoadingDock(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        $dock = (int) $value;

        return in_array($dock, [1, 2, 3, 4, 5], true) ? $dock : null;
    }

    private function formatOrderRow(DispatchSalesOrder $order): array
    {
        $order->loadMissing([
            'productionModels.productionModel:id,name',
            'brand:id,name',
            'productionModel:id,name',
        ]);

        $scannedByModel = [];
        if ($order->relationLoaded('items')) {
            foreach ($order->items as $item) {
                $mid = (int) ($item->production_model_id ?? 0);
                if ($mid <= 0) {
                    continue;
                }
                $scannedByModel[$mid] = ($scannedByModel[$mid] ?? 0) + 1;
            }
        } else {
            $scannedByModel = $this->scannedCountsByModelId((int) $order->id);
        }

        $models = $order->productionModels
            ->sortBy('id')
            ->values()
            ->map(function (DispatchSalesOrderProductionModel $line) use ($scannedByModel) {
                $modelId = (int) $line->production_model_id;

                return [
                    'id' => (int) $line->id,
                    'production_model_id' => $modelId,
                    'model_name' => (string) ($line->productionModel?->name ?? ''),
                    'quantity' => (int) $line->quantity,
                    'scanned_count' => (int) ($scannedByModel[$modelId] ?? 0),
                ];
            })
            ->all();

        // Fallback for unmigrated rows
        if ($models === [] && (int) $order->production_model_id > 0) {
            $modelId = (int) $order->production_model_id;
            $models = [[
                'id' => null,
                'production_model_id' => $modelId,
                'model_name' => (string) ($order->productionModel?->name ?? ''),
                'quantity' => (int) ($order->quantity ?? 0),
                'scanned_count' => (int) ($scannedByModel[$modelId] ?? ($order->items_count ?? 0)),
            ]];
        }

        $modelNames = array_values(array_filter(array_column($models, 'model_name')));
        $totalQuantity = $models !== []
            ? (int) array_sum(array_column($models, 'quantity'))
            : (int) ($order->quantity ?? 0);

        return [
            'id' => (int) $order->id,
            'brand_id' => (int) $order->brand_id,
            'brand_name' => (string) ($order->brand?->name ?? ''),
            'production_model_id' => (int) ($order->production_model_id ?? ($models[0]['production_model_id'] ?? 0)),
            'model_name' => $modelNames !== []
                ? implode(', ', $modelNames)
                : (string) ($order->productionModel?->name ?? ''),
            'models' => $models,
            'transporter_name' => (string) $order->transporter_name,
            'vehicle_number' => (string) $order->vehicle_number,
            'delivery_location' => (string) $order->delivery_location,
            'loading_dock' => $order->loading_dock !== null ? (int) $order->loading_dock : null,
            'quantity' => $totalQuantity,
            'scanned_count' => (int) ($order->items_count ?? $order->items?->count() ?? array_sum($scannedByModel)),
            'is_sap_order' => (bool) $order->is_sap_order,
            'status' => (int) $order->status,
            'status_name' => $order->status_name,
            'created_at' => optional($order->created_at)->toIso8601String(),
            'created_by' => $order->created_by !== null ? (int) $order->created_by : null,
        ];
    }
}
