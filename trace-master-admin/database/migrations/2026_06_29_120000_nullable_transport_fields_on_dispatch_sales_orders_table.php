<?php

// ============================================================
// Author : Kiran-Designx
// Date : 2026-06-29
// Description : Allow NULL for transporter_name, vehicle_number,
// and delivery_location on dispatch_sales_orders table.
// ============================================================

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dispatch_sales_orders', function (Blueprint $table) {
            $table->string('transporter_name', 255)->nullable()->change();
            $table->string('vehicle_number', 100)->nullable()->change();
            $table->string('delivery_location', 500)->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('dispatch_sales_orders', function (Blueprint $table) {
            $table->string('transporter_name', 255)->nullable(false)->change();
            $table->string('vehicle_number', 100)->nullable(false)->change();
            $table->string('delivery_location', 500)->nullable(false)->change();
        });
    }
};
