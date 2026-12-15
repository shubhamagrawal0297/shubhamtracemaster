<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class DispatchSalesOrder extends Model
{
    use SoftDeletes;

    protected $table = 'dispatch_sales_orders';

    protected $fillable = [
        'company_id',
        'brand_id',
        'production_model_id',
        'transporter_name',
        'vehicle_number',
        'delivery_location',
        'loading_dock',
        'quantity',
        'is_sap_order',
        'status',
        'created_by',
    ];

    protected $casts = [
        'quantity' => 'integer',
        'loading_dock' => 'integer',
        'is_sap_order' => 'boolean',
        'status' => 'integer',
    ];

    public const STATUS_PENDING = 0;

    public const STATUS_COMPLETED = 1;

    public static function statusList(): array
    {
        return [
            self::STATUS_PENDING => 'Pending',
            self::STATUS_COMPLETED => 'Completed',
        ];
    }

    public function getStatusNameAttribute(): string
    {
        return self::statusList()[$this->status] ?? 'Unknown';
    }

    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class);
    }

    public function productionModel(): BelongsTo
    {
        return $this->belongsTo(ProductionModel::class, 'production_model_id');
    }

    // [Kiran-Designx | 2026-08-05] Multi-model lines for a single truck dispatch order
    public function productionModels(): HasMany
    {
        return $this->hasMany(DispatchSalesOrderProductionModel::class, 'dispatch_sales_order_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function items(): HasMany
    {
        return $this->hasMany(DispatchSalesOrderItem::class, 'dispatch_sales_order_id');
    }

    protected static function booted(): void
    {
        static::deleting(function (DispatchSalesOrder $order) {
            if ($order->isForceDeleting()) {
                return;
            }

            $order->items()->get()->each->delete();
            $order->productionModels()->get()->each->delete();
        });
    }
}
