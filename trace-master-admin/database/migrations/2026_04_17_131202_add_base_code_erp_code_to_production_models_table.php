<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('production_models', function (Blueprint $table) {
            $table->string('material_type')->nullable();
            $table->string('base_code')->nullable();
            $table->string('erp_code')->nullable();
            $table->string('kit_number')->nullable();
            $table->string('inverter_code')->nullable();
            $table->string('ac_type_code')->nullable();
            $table->string('customer_serial_start_number')->nullable();
            $table->string('model_code_rating')->nullable();
            $table->string('item_no')->nullable();
            $table->string('model_code')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('production_models', function (Blueprint $table) {
            $table->dropColumn(['material_type', 'base_code', 'erp_code', 'kit_number', 'inverter_code', 'ac_type_code', 'customer_serial_start_number', 'model_code_rating', 'item_no', 'model_code']);
        });
    }
};
