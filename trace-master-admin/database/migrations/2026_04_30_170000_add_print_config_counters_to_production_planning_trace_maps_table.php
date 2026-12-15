<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Snapshot print_count and serial_start_number from model_stage_print_configs per trace-map row.
     */
    public function up(): void
    {
        Schema::table('production_planning_trace_maps', function (Blueprint $table) {
            $table->unsignedInteger('print_count')->nullable()->after('model_stage_print_config_id');
            $table->unsignedInteger('serial_start_number')->nullable()->after('print_count');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('production_planning_trace_maps', function (Blueprint $table) {
            $table->dropColumn(['print_count', 'serial_start_number']);
        });
    }
};
