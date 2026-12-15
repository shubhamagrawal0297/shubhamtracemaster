<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wip_labels', function (Blueprint $table) {
            if (! Schema::hasIndex('wip_labels', 'wip_labels_planning_stage_seq_idx')) {
                $table->index(
                    ['production_planning_id', 'model_stage_id', 'sequence_no'],
                    'wip_labels_planning_stage_seq_idx'
                );
            }
        });

        Schema::table('production_planning_trace_maps', function (Blueprint $table) {
            if (! Schema::hasIndex('production_planning_trace_maps', 'idx_pptm_mqtt_wip_line_stage')) {
                $table->index(
                    ['company_id', 'is_wip_stage', 'line_code', 'stage_code', 'deleted'],
                    'idx_pptm_mqtt_wip_line_stage'
                );
            }

            if (! Schema::hasIndex('production_planning_trace_maps', 'idx_pptm_mqtt_wip_lineid_stageid')) {
                $table->index(
                    ['company_id', 'is_wip_stage', 'line_id', 'stage_id', 'deleted'],
                    'idx_pptm_mqtt_wip_lineid_stageid'
                );
            }

            if (! Schema::hasIndex('production_planning_trace_maps', 'idx_pptm_ppid_seq_id')) {
                $table->index(
                    ['production_planning_id', 'stage_sequence', 'id'],
                    'idx_pptm_ppid_seq_id'
                );
            }
        });

        Schema::table('production_planning_stages', function (Blueprint $table) {
            if (! Schema::hasIndex('production_planning_stages', 'idx_pps_ppid_status_mstage')) {
                $table->index(
                    ['production_planning_id', 'status', 'model_stage_id', 'deleted_at'],
                    'idx_pps_ppid_status_mstage'
                );
            }
        });

        Schema::table('nomenclature_fields', function (Blueprint $table) {
            if (! Schema::hasIndex('nomenclature_fields', 'idx_nf_code_deleted')) {
                $table->index(['code', 'deleted_at'], 'idx_nf_code_deleted');
            }
        });
    }

    public function down(): void
    {
        Schema::table('nomenclature_fields', function (Blueprint $table) {
            if (Schema::hasIndex('nomenclature_fields', 'idx_nf_code_deleted')) {
                $table->dropIndex('idx_nf_code_deleted');
            }
        });

        Schema::table('production_planning_stages', function (Blueprint $table) {
            if (Schema::hasIndex('production_planning_stages', 'idx_pps_ppid_status_mstage')) {
                $table->dropIndex('idx_pps_ppid_status_mstage');
            }
        });

        Schema::table('production_planning_trace_maps', function (Blueprint $table) {
            if (Schema::hasIndex('production_planning_trace_maps', 'idx_pptm_ppid_seq_id')) {
                $table->dropIndex('idx_pptm_ppid_seq_id');
            }

            if (Schema::hasIndex('production_planning_trace_maps', 'idx_pptm_mqtt_wip_lineid_stageid')) {
                $table->dropIndex('idx_pptm_mqtt_wip_lineid_stageid');
            }

            if (Schema::hasIndex('production_planning_trace_maps', 'idx_pptm_mqtt_wip_line_stage')) {
                $table->dropIndex('idx_pptm_mqtt_wip_line_stage');
            }
        });

        Schema::table('wip_labels', function (Blueprint $table) {
            if (Schema::hasIndex('wip_labels', 'wip_labels_planning_stage_seq_idx')) {
                $table->dropIndex('wip_labels_planning_stage_seq_idx');
            }
        });
    }
};
