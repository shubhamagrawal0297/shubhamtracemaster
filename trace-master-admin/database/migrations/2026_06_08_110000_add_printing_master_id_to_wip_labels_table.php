<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wip_labels', function (Blueprint $table) {
            if (! Schema::hasColumn('wip_labels', 'printing_master_id')) {
                $table->unsignedBigInteger('printing_master_id')
                    ->nullable()
                    ->after('production_model_id');
            }
        });

        DB::statement(
            'UPDATE wip_labels wl
             INNER JOIN production_planning_trace_maps pptm
               ON pptm.production_planning_id = wl.production_planning_id
              AND pptm.model_stage_id = wl.model_stage_id
              AND pptm.stage_id = wl.stage_id
              AND (pptm.deleted = 0 OR pptm.deleted IS NULL)
             SET wl.printing_master_id = pptm.printing_master_id
             WHERE wl.printing_master_id IS NULL
               AND pptm.printing_master_id IS NOT NULL'
        );

        Schema::table('wip_labels', function (Blueprint $table) {
            if (! Schema::hasIndex('wip_labels', 'wip_labels_printing_master_id_idx')) {
                $table->index('printing_master_id', 'wip_labels_printing_master_id_idx');
            }

            if (! Schema::hasIndex('wip_labels', 'wip_labels_model_printer_ssno_idx')) {
                $table->index(
                    ['production_model_id', 'printing_master_id', 'sequence_serial_number'],
                    'wip_labels_model_printer_ssno_idx'
                );
            }
        });
    }

    public function down(): void
    {
        Schema::table('wip_labels', function (Blueprint $table) {
            if (Schema::hasIndex('wip_labels', 'wip_labels_model_printer_ssno_idx')) {
                $table->dropIndex('wip_labels_model_printer_ssno_idx');
            }

            if (Schema::hasIndex('wip_labels', 'wip_labels_printing_master_id_idx')) {
                $table->dropIndex('wip_labels_printing_master_id_idx');
            }

            if (Schema::hasColumn('wip_labels', 'printing_master_id')) {
                $table->dropColumn('printing_master_id');
            }
        });
    }
};
