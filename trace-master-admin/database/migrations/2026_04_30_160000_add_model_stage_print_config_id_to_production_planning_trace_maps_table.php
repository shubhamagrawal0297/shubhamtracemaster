<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Links a trace-map row to a specific model_stage_print_configs record (used when a stage has multiple print configs).
     */
    public function up(): void
    {
        Schema::table('production_planning_trace_maps', function (Blueprint $table) {
            $table->unsignedBigInteger('model_stage_print_config_id')
                ->nullable()
                ->after('printing_master_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('production_planning_trace_maps', function (Blueprint $table) {
            $table->dropColumn('model_stage_print_config_id');
        });
    }
};
