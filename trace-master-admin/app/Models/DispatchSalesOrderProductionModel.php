<?php

// ============================================================
// Author : Kiran-Designx
// Date : 2026-08-05
// Description : Eloquent model for per-order production model
// lines (model + planned quantity) on dispatch sales orders.
// ============================================================

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class DispatchSalesOrderProductionModel extends Model
{
    use SoftDeletes;

    protected $table = 'dispatch_sales_order_production_models';

    protected $fillable = [
        'dispatch_sales_order_id',
        'production_model_id',
        'quantity',
    ];

    protected $casts = [
        'quantity' => 'integer',
    ];

    public function dispatchSalesOrder(): BelongsTo
    {
        return $this->belongsTo(DispatchSalesOrder::class, 'dispatch_sales_order_id');
    }

    public function productionModel(): BelongsTo
    {
        return $this->belongsTo(ProductionModel::class, 'production_model_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(
            DispatchSalesOrderItem::class,
            'dispatch_sales_order_production_model_id'
        );
    }
}
