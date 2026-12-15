<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dispatch_sales_orders', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->foreignId('brand_id')->constrained()->cascadeOnDelete();
            $table->foreignId('production_model_id')->constrained()->cascadeOnDelete();
            $table->string('transporter_name', 255);
            $table->string('vehicle_number', 100);
            $table->string('delivery_location', 500);
            $table->unsignedInteger('quantity');
            $table->boolean('is_sap_order')->default(false);
            $table->tinyInteger('status')->default(0)->comment('0: Pending, 1: Completed');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['production_model_id', 'status'], 'dso_model_status_idx');
            $table->index('created_at', 'dso_created_at_idx');
        });

        Schema::create('dispatch_sales_order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('dispatch_sales_order_id')
                ->constrained('dispatch_sales_orders')
                ->cascadeOnDelete();
            $table->foreignId('customer_label_id')->constrained()->restrictOnDelete();
            $table->string('customer_label', 255);
            $table->timestamps();

            $table->unique('customer_label_id', 'dsoi_customer_label_unique');
            $table->unique(
                ['dispatch_sales_order_id', 'customer_label'],
                'dsoi_order_label_unique'
            );
            $table->index('dispatch_sales_order_id', 'dsoi_order_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dispatch_sales_order_items');
        Schema::dropIfExists('dispatch_sales_orders');
    }
};
