<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('dispatch_sales_orders', 'deleted_at')) {
            Schema::table('dispatch_sales_orders', function (Blueprint $table) {
                $table->softDeletes();
            });
        }

        Schema::table('dispatch_sales_order_items', function (Blueprint $table) {
            if (! Schema::hasColumn('dispatch_sales_order_items', 'deleted_at')) {
                $table->index('customer_label_id', 'dsoi_customer_label_id_idx');
                $table->dropUnique('dsoi_customer_label_unique');
                $table->dropUnique('dsoi_order_label_unique');
                $table->softDeletes();
                $table->unique(
                    ['customer_label_id', 'deleted_at'],
                    'dsoi_customer_label_deleted_unique'
                );
                $table->unique(
                    ['dispatch_sales_order_id', 'customer_label', 'deleted_at'],
                    'dsoi_order_label_deleted_unique'
                );
            }
        });
    }

    public function down(): void
    {
        Schema::table('dispatch_sales_order_items', function (Blueprint $table) {
            if (Schema::hasColumn('dispatch_sales_order_items', 'deleted_at')) {
                $table->dropUnique('dsoi_customer_label_deleted_unique');
                $table->dropUnique('dsoi_order_label_deleted_unique');
                $table->dropSoftDeletes();
                $table->unique('customer_label_id', 'dsoi_customer_label_unique');
                $table->unique(
                    ['dispatch_sales_order_id', 'customer_label'],
                    'dsoi_order_label_unique'
                );
                $table->dropIndex('dsoi_customer_label_id_idx');
            }
        });

        if (Schema::hasColumn('dispatch_sales_orders', 'deleted_at')) {
            Schema::table('dispatch_sales_orders', function (Blueprint $table) {
                $table->dropSoftDeletes();
            });
        }
    }
};
