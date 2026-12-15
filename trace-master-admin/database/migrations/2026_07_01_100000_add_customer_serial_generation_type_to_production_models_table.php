<?php

// ============================================================
// Author : Kiran-Designx
// Date : 2026-07-01
// Description : Adds customer_serial_generation_type to production_models
//               so each model can declare whether customer labels are
//               generated via Standard (MQTT) or Excel Upload flow.
// ============================================================

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('production_models', function (Blueprint $table) {
            if (! Schema::hasColumn('production_models', 'customer_serial_generation_type')) {
                $table->enum('customer_serial_generation_type', ['standard', 'excel_upload'])
                    ->default('standard')
                    ->after('elt_excel_defect_rate_cell')
                    ->comment('standard = MQTT print flow; excel_upload = serials come from pre-uploaded Excel');
            }
        });
    }

    public function down(): void
    {
        Schema::table('production_models', function (Blueprint $table) {
            if (Schema::hasColumn('production_models', 'customer_serial_generation_type')) {
                $table->dropColumn('customer_serial_generation_type');
            }
        });
    }
};
