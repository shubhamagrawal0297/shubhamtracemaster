<?php

// ============================================================
// Author : Kiran-Designx
// Date : 2026-07-14
// Description : Adds mqtt_validation_type on model_stages so
// MQTT stages can choose Manual vs Automatic machine validation.
// ============================================================

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('model_stages', function (Blueprint $table) {
            if (! Schema::hasColumn('model_stages', 'mqtt_validation_type')) {
                $table->string('mqtt_validation_type', 32)
                    ->default('manual')
                    ->after('allow_manual_unload')
                    ->comment('manual : runtime machine validation by calling MQTT topic, automatic : auto-validate machine data using external_machine_data table');
            }
        });
    }

    public function down(): void
    {
        Schema::table('model_stages', function (Blueprint $table) {
            if (Schema::hasColumn('model_stages', 'mqtt_validation_type')) {
                $table->dropColumn('mqtt_validation_type');
            }
        });
    }
};
