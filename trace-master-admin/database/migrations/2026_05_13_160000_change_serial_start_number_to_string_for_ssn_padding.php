<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Store serial start as VARCHAR so leading zeros (e.g. "0001") survive for SSNO padding.
     */
    public function up(): void
    {
        if (Schema::hasTable('model_stage_print_configs') && Schema::hasColumn('model_stage_print_configs', 'serial_start_number')) {
            Schema::table('model_stage_print_configs', function (Blueprint $table) {
                $table->string('serial_start_number', 64)->nullable()->change();
            });
        }

        if (Schema::hasTable('production_planning_trace_maps') && Schema::hasColumn('production_planning_trace_maps', 'serial_start_number')) {
            Schema::table('production_planning_trace_maps', function (Blueprint $table) {
                $table->string('serial_start_number', 64)->nullable()->change();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('model_stage_print_configs') && Schema::hasColumn('model_stage_print_configs', 'serial_start_number')) {
            Schema::table('model_stage_print_configs', function (Blueprint $table) {
                $table->unsignedInteger('serial_start_number')->nullable()->default(1)->change();
            });
        }

        if (Schema::hasTable('production_planning_trace_maps') && Schema::hasColumn('production_planning_trace_maps', 'serial_start_number')) {
            Schema::table('production_planning_trace_maps', function (Blueprint $table) {
                $table->unsignedInteger('serial_start_number')->nullable()->change();
            });
        }
    }
};
