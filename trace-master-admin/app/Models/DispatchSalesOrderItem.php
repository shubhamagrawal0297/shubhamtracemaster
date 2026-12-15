<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class DispatchSalesOrderItem extends Model
{
    use SoftDeletes;

    protected $table = 'dispatch_sales_order_items';

    protected $fillable = [
        'dispatch_sales_order_id',
        'dispatch_sales_order_production_model_id',
        'production_model_id',
        'customer_label_id',
        'customer_label',
    ];

    public function dispatchSalesOrder(): BelongsTo
    {
        return $this->belongsTo(DispatchSalesOrder::class, 'dispatch_sales_order_id');
    }

    // [Kiran-Designx | 2026-08-05] Link scanned label to the order's production-model line
    public function orderProductionModel(): BelongsTo
    {
        return $this->belongsTo(
            DispatchSalesOrderProductionModel::class,
            'dispatch_sales_order_production_model_id'
        );
    }

    public function productionModel(): BelongsTo
    {
        return $this->belongsTo(ProductionModel::class, 'production_model_id');
    }

    public function customerLabel(): BelongsTo
    {
        return $this->belongsTo(CustomerLabel::class, 'customer_label_id');
    }
}
