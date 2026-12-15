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
        Schema::table('wip_labels', function (Blueprint $table) {
            $table->index('production_planning_id', 'idx_wl_ppid');
            $table->index('wip_code', 'idx_wl_wip_code');
            $table->index(['production_planning_id', 'wip_code'], 'idx_wl_ppid_wip_code');
        });

        Schema::table('wip_label_stage_checks', function (Blueprint $table) {
            $table->index(
                ['wip_label_id', 'model_stage_id', 'check_type', 'reference_key'],
                'idx_wlsc_hot_lookup'
            );
        });

        Schema::table('wip_label_stage_histories', function (Blueprint $table) {
            $table->index(['wip_label_id', 'model_stage_id'], 'idx_wlsh_wip_stage');
        });

        Schema::table('production_planning_trace_maps', function (Blueprint $table) {
            $table->index(['production_planning_id', 'model_stage_id'], 'idx_pptm_ppid_stage');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('production_planning_trace_maps', function (Blueprint $table) {
            $table->dropIndex('idx_pptm_ppid_stage');
        });

        Schema::table('wip_label_stage_histories', function (Blueprint $table) {
            $table->dropIndex('idx_wlsh_wip_stage');
        });

        Schema::table('wip_label_stage_checks', function (Blueprint $table) {
            $table->dropIndex('idx_wlsc_hot_lookup');
        });

        Schema::table('wip_labels', function (Blueprint $table) {
            $table->dropIndex('idx_wl_ppid_wip_code');
            $table->dropIndex('idx_wl_wip_code');
            $table->dropIndex('idx_wl_ppid');
        });
    }
};

