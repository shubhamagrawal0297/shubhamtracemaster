<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('production_planning_trace_maps', 'line_code')) {
            Schema::table('production_planning_trace_maps', function (Blueprint $table) {
                $table->string('line_code')->nullable()->after('line_id');
            });
        }

        if (! Schema::hasColumn('production_planning_trace_maps', 'line_name')) {
            Schema::table('production_planning_trace_maps', function (Blueprint $table) {
                $table->string('line_name')->nullable()->after('line_code');
            });
        }

        if (! Schema::hasColumn('production_planning_trace_maps', 'stage_code')) {
            Schema::table('production_planning_trace_maps', function (Blueprint $table) {
                $table->string('stage_code')->nullable()->after('stage_name');
            });
        }

        if (! Schema::hasColumn('production_planning_trace_maps', 'stage_name')) {
            Schema::table('production_planning_trace_maps', function (Blueprint $table) {
                $table->string('stage_name')->nullable()->after('model_code');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasColumn('production_planning_trace_maps', 'line_name')) {
            Schema::table('production_planning_trace_maps', function (Blueprint $table) {
                $table->dropColumn('line_name');
            });
        }

        if (Schema::hasColumn('production_planning_trace_maps', 'line_code')) {
            Schema::table('production_planning_trace_maps', function (Blueprint $table) {
                $table->dropColumn('line_code');
            });
        }
    }
};
