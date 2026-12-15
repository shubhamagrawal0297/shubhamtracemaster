<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wip_labels', function (Blueprint $table) {
            if (! Schema::hasIndex('wip_labels', 'wip_labels_ppid_mstage_id_idx')) {
                $table->index(
                    ['production_planning_id', 'model_stage_id', 'id'],
                    'wip_labels_ppid_mstage_id_idx'
                );
            }
        });

        Schema::table('wip_label_stage_checks', function (Blueprint $table) {
            if (! Schema::hasIndex('wip_label_stage_checks', 'wlsc_station_checks_list_idx')) {
                $table->index(
                    ['production_planning_id', 'model_stage_id', 'wip_label_id'],
                    'wlsc_station_checks_list_idx'
                );
            }
        });

        Schema::table('production_planning_stages', function (Blueprint $table) {
            if (! Schema::hasIndex('production_planning_stages', 'idx_pps_ppid_model_stage')) {
                $table->index(
                    ['production_planning_id', 'model_stage_id'],
                    'idx_pps_ppid_model_stage'
                );
            }
        });

        Schema::table('production_planning_trace_maps', function (Blueprint $table) {
            if (! Schema::hasIndex('production_planning_trace_maps', 'idx_pptm_ppid_mstage_id')) {
                $table->index(
                    ['production_planning_id', 'model_stage_id', 'id'],
                    'idx_pptm_ppid_mstage_id'
                );
            }
        });
    }

    public function down(): void
    {
        Schema::table('production_planning_trace_maps', function (Blueprint $table) {
            if (Schema::hasIndex('production_planning_trace_maps', 'idx_pptm_ppid_mstage_id')) {
                $table->dropIndex('idx_pptm_ppid_mstage_id');
            }
        });

        Schema::table('production_planning_stages', function (Blueprint $table) {
            if (Schema::hasIndex('production_planning_stages', 'idx_pps_ppid_model_stage')) {
                $table->dropIndex('idx_pps_ppid_model_stage');
            }
        });

        Schema::table('wip_label_stage_checks', function (Blueprint $table) {
            if (Schema::hasIndex('wip_label_stage_checks', 'wlsc_station_checks_list_idx')) {
                $table->dropIndex('wlsc_station_checks_list_idx');
            }
        });

        Schema::table('wip_labels', function (Blueprint $table) {
            if (Schema::hasIndex('wip_labels', 'wip_labels_ppid_mstage_id_idx')) {
                $table->dropIndex('wip_labels_ppid_mstage_id_idx');
            }
        });
    }
};
