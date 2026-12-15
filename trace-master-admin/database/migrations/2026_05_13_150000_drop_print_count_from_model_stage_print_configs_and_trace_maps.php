<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Removes stage print "print count" from model config and planning trace-map snapshots.
     */
    public function up(): void
    {
        if (Schema::hasTable('model_stage_print_configs') && Schema::hasColumn('model_stage_print_configs', 'print_count')) {
            Schema::table('model_stage_print_configs', function (Blueprint $table) {
                $table->dropColumn('print_count');
            });
        }

        if (Schema::hasTable('production_planning_trace_maps') && Schema::hasColumn('production_planning_trace_maps', 'print_count')) {
            Schema::table('production_planning_trace_maps', function (Blueprint $table) {
                $table->dropColumn('print_count');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('model_stage_print_configs') && ! Schema::hasColumn('model_stage_print_configs', 'print_count')) {
            Schema::table('model_stage_print_configs', function (Blueprint $table) {
                $table->unsignedInteger('print_count')->default(1)->after('model_stage_id');
            });
        }

        if (Schema::hasTable('production_planning_trace_maps') && ! Schema::hasColumn('production_planning_trace_maps', 'print_count')) {
            Schema::table('production_planning_trace_maps', function (Blueprint $table) {
                $table->unsignedInteger('print_count')->nullable()->after('model_stage_print_config_id');
            });
        }
    }
};
