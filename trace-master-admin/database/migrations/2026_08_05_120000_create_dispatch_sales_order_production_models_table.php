<?php

// ============================================================
// Author : Kiran-Designx
// Date : 2026-08-05
// Description : Multi-model dispatch support — production model
// lines per order, nullable header model/qty, scan item FKs,
// and backfill of existing single-model orders.
// ============================================================

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('dispatch_sales_order_production_models');

        Schema::create('dispatch_sales_order_production_models', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('dispatch_sales_order_id');
            $table->unsignedBigInteger('production_model_id');
            $table->unsignedInteger('quantity');
            $table->timestamps();
            $table->softDeletes();

            $table->foreign('dispatch_sales_order_id', 'dsopm_order_fk')
                ->references('id')
                ->on('dispatch_sales_orders')
                ->cascadeOnDelete();
            $table->foreign('production_model_id', 'dsopm_model_fk')
                ->references('id')
                ->on('production_models')
                ->restrictOnDelete();

            $table->unique(
                ['dispatch_sales_order_id', 'production_model_id', 'deleted_at'],
                'dsopm_order_model_deleted_unique'
            );
            $table->index('dispatch_sales_order_id', 'dsopm_order_idx');
            $table->index('production_model_id', 'dsopm_model_idx');
        });

        if (! Schema::hasColumn('dispatch_sales_order_items', 'dispatch_sales_order_production_model_id')) {
            Schema::table('dispatch_sales_order_items', function (Blueprint $table) {
                $table->unsignedBigInteger('dispatch_sales_order_production_model_id')
                    ->nullable()
                    ->after('dispatch_sales_order_id');
                $table->unsignedBigInteger('production_model_id')
                    ->nullable()
                    ->after('dispatch_sales_order_production_model_id');

                $table->foreign('dispatch_sales_order_production_model_id', 'dsoi_dsopm_fk')
                    ->references('id')
                    ->on('dispatch_sales_order_production_models')
                    ->nullOnDelete();
                $table->foreign('production_model_id', 'dsoi_pm_fk')
                    ->references('id')
                    ->on('production_models')
                    ->nullOnDelete();

                $table->index(
                    'dispatch_sales_order_production_model_id',
                    'dsoi_order_prod_model_idx'
                );
                $table->index('production_model_id', 'dsoi_prod_model_idx');
            });
        }

        // Backfill lines from existing single-model header rows
        $orders = DB::table('dispatch_sales_orders')
            ->whereNull('deleted_at')
            ->whereNotNull('production_model_id')
            ->get(['id', 'production_model_id', 'quantity']);

        $existingLineOrderIds = DB::table('dispatch_sales_order_production_models')
            ->pluck('dispatch_sales_order_id')
            ->flip();

        foreach ($orders as $order) {
            if (isset($existingLineOrderIds[$order->id])) {
                continue;
            }

            $lineId = DB::table('dispatch_sales_order_production_models')->insertGetId([
                'dispatch_sales_order_id' => $order->id,
                'production_model_id' => $order->production_model_id,
                'quantity' => (int) $order->quantity,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            DB::table('dispatch_sales_order_items')
                ->where('dispatch_sales_order_id', $order->id)
                ->whereNull('deleted_at')
                ->update([
                    'dispatch_sales_order_production_model_id' => $lineId,
                    'production_model_id' => $order->production_model_id,
                ]);
        }

        // Make header production_model_id / quantity nullable via raw SQL (no doctrine/dbal)
        $fkRows = DB::select("
            SELECT CONSTRAINT_NAME
            FROM information_schema.KEY_COLUMN_USAGE
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = 'dispatch_sales_orders'
              AND COLUMN_NAME = 'production_model_id'
              AND REFERENCED_TABLE_NAME IS NOT NULL
        ");

        foreach ($fkRows as $fkRow) {
            DB::statement('ALTER TABLE dispatch_sales_orders DROP FOREIGN KEY `'.$fkRow->CONSTRAINT_NAME.'`');
        }

        DB::statement('ALTER TABLE dispatch_sales_orders MODIFY production_model_id BIGINT UNSIGNED NULL');
        DB::statement('ALTER TABLE dispatch_sales_orders MODIFY quantity INT UNSIGNED NULL');

        DB::statement('
            ALTER TABLE dispatch_sales_orders
            ADD CONSTRAINT dso_production_model_fk
            FOREIGN KEY (production_model_id) REFERENCES production_models(id)
            ON DELETE SET NULL
        ');
    }

    public function down(): void
    {
        $fkRows = DB::select("
            SELECT CONSTRAINT_NAME
            FROM information_schema.KEY_COLUMN_USAGE
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = 'dispatch_sales_orders'
              AND COLUMN_NAME = 'production_model_id'
              AND REFERENCED_TABLE_NAME IS NOT NULL
        ");

        foreach ($fkRows as $fkRow) {
            DB::statement('ALTER TABLE dispatch_sales_orders DROP FOREIGN KEY `'.$fkRow->CONSTRAINT_NAME.'`');
        }

        // Restore header values from first production-model line before dropping
        $lines = DB::table('dispatch_sales_order_production_models')
            ->whereNull('deleted_at')
            ->orderBy('id')
            ->get(['dispatch_sales_order_id', 'production_model_id', 'quantity']);

        $seen = [];
        foreach ($lines as $line) {
            if (isset($seen[$line->dispatch_sales_order_id])) {
                continue;
            }
            $seen[$line->dispatch_sales_order_id] = true;
            DB::table('dispatch_sales_orders')
                ->where('id', $line->dispatch_sales_order_id)
                ->update([
                    'production_model_id' => $line->production_model_id,
                    'quantity' => $line->quantity,
                ]);
        }

        DB::statement('ALTER TABLE dispatch_sales_orders MODIFY production_model_id BIGINT UNSIGNED NOT NULL');
        DB::statement('ALTER TABLE dispatch_sales_orders MODIFY quantity INT UNSIGNED NOT NULL');
        DB::statement('
            ALTER TABLE dispatch_sales_orders
            ADD CONSTRAINT dso_production_model_fk
            FOREIGN KEY (production_model_id) REFERENCES production_models(id)
            ON DELETE CASCADE
        ');

        if (Schema::hasColumn('dispatch_sales_order_items', 'dispatch_sales_order_production_model_id')) {
            Schema::table('dispatch_sales_order_items', function (Blueprint $table) {
                $table->dropForeign('dsoi_dsopm_fk');
                $table->dropForeign('dsoi_pm_fk');
                $table->dropIndex('dsoi_order_prod_model_idx');
                $table->dropIndex('dsoi_prod_model_idx');
                $table->dropColumn([
                    'dispatch_sales_order_production_model_id',
                    'production_model_id',
                ]);
            });
        }

        Schema::dropIfExists('dispatch_sales_order_production_models');
    }
};
