<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('production_planning_trace_maps', function (Blueprint $table) {
            if (! Schema::hasColumn('production_planning_trace_maps', 'print_kind')) {
                $table->string('print_kind', 40)
                    ->nullable()
                    ->after('model_stage_print_config_id')
                    ->comment('new_label | previous_stage_label');
            }
            if (! Schema::hasColumn('production_planning_trace_maps', 'source_model_stage_id')) {
                $table->unsignedBigInteger('source_model_stage_id')
                    ->nullable()
                    ->after('print_kind');
            }
            if (! Schema::hasColumn('production_planning_trace_maps', 'source_printing_master_id')) {
                $table->unsignedBigInteger('source_printing_master_id')
                    ->nullable()
                    ->after('source_model_stage_id');
            }
        });
    }

    public function down(): void
    {
        Schema::table('production_planning_trace_maps', function (Blueprint $table) {
            if (Schema::hasColumn('production_planning_trace_maps', 'source_printing_master_id')) {
                $table->dropColumn('source_printing_master_id');
            }
            if (Schema::hasColumn('production_planning_trace_maps', 'source_model_stage_id')) {
                $table->dropColumn('source_model_stage_id');
            }
            if (Schema::hasColumn('production_planning_trace_maps', 'print_kind')) {
                $table->dropColumn('print_kind');
            }
        });
    }
};
