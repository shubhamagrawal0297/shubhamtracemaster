<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('production_plannings', function (Blueprint $table) {
            if (! Schema::hasColumn('production_plannings', 'pallet_size')) {
                $table->unsignedInteger('pallet_size')
                    ->default(0)
                    ->after('quantity')
                    ->comment('Units per pallet lot for this planning');
            }
        });

        Schema::table('production_planning_trace_maps', function (Blueprint $table) {
            if (! Schema::hasColumn('production_planning_trace_maps', 'planning_pallet_size')) {
                $table->unsignedInteger('planning_pallet_size')
                    ->default(0)
                    ->after('planning_status')
                    ->comment('Snapshot from production_plannings.pallet_size');
            }
        });

        Schema::table('production_planning_trace_maps', function (Blueprint $table) {
            if (Schema::hasColumn('production_planning_trace_maps', 'model_pallet_size')) {
                $table->dropColumn('model_pallet_size');
            }
        });

        Schema::table('production_models', function (Blueprint $table) {
            if (Schema::hasColumn('production_models', 'pallet_size')) {
                $table->dropColumn('pallet_size');
            }
        });
    }

    public function down(): void
    {
        Schema::table('production_models', function (Blueprint $table) {
            if (! Schema::hasColumn('production_models', 'pallet_size')) {
                $table->integer('pallet_size')->default(0);
            }
        });

        Schema::table('production_planning_trace_maps', function (Blueprint $table) {
            if (! Schema::hasColumn('production_planning_trace_maps', 'model_pallet_size')) {
                $table->unsignedInteger('model_pallet_size')->default(0)->after('production_model_name');
            }
        });

        Schema::table('production_planning_trace_maps', function (Blueprint $table) {
            if (Schema::hasColumn('production_planning_trace_maps', 'planning_pallet_size')) {
                $table->dropColumn('planning_pallet_size');
            }
        });

        Schema::table('production_plannings', function (Blueprint $table) {
            if (Schema::hasColumn('production_plannings', 'pallet_size')) {
                $table->dropColumn('pallet_size');
            }
        });
    }
};
