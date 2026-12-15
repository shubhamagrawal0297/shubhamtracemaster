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
            if (! Schema::hasColumn('wip_labels', 'production_model_id')) {
                $table->unsignedBigInteger('production_model_id')
                    ->nullable()
                    ->after('production_planning_id');
            }
        });

        Schema::table('customer_labels', function (Blueprint $table) {
            if (! Schema::hasColumn('customer_labels', 'production_model_id')) {
                $table->unsignedBigInteger('production_model_id')
                    ->nullable()
                    ->after('production_planning_id');
            }
        });

        DB::statement(
            'UPDATE wip_labels wl
             INNER JOIN production_plannings pp ON pp.id = wl.production_planning_id
             SET wl.production_model_id = pp.production_model_id
             WHERE wl.production_model_id IS NULL'
        );

        DB::statement(
            'UPDATE customer_labels cl
             INNER JOIN production_plannings pp ON pp.id = cl.production_planning_id
             SET cl.production_model_id = pp.production_model_id
             WHERE cl.production_model_id IS NULL'
        );

        Schema::table('wip_labels', function (Blueprint $table) {
            if (! Schema::hasIndex('wip_labels', 'wip_labels_production_model_id_idx')) {
                $table->index('production_model_id', 'wip_labels_production_model_id_idx');
            }

            if (! Schema::hasIndex('wip_labels', 'wip_labels_model_ssno_idx')) {
                $table->index(
                    ['production_model_id', 'sequence_serial_number'],
                    'wip_labels_model_ssno_idx'
                );
            }
        });

        Schema::table('customer_labels', function (Blueprint $table) {
            if (! Schema::hasIndex('customer_labels', 'customer_labels_model_printer_ssno_idx')) {
                $table->index(
                    ['production_model_id', 'printing_master_id', 'sequence_serial_number'],
                    'customer_labels_model_printer_ssno_idx'
                );
            }
        });
    }

    public function down(): void
    {
        Schema::table('customer_labels', function (Blueprint $table) {
            if (Schema::hasIndex('customer_labels', 'customer_labels_model_printer_ssno_idx')) {
                $table->dropIndex('customer_labels_model_printer_ssno_idx');
            }

            if (Schema::hasColumn('customer_labels', 'production_model_id')) {
                $table->dropColumn('production_model_id');
            }
        });

        Schema::table('wip_labels', function (Blueprint $table) {
            if (Schema::hasIndex('wip_labels', 'wip_labels_model_ssno_idx')) {
                $table->dropIndex('wip_labels_model_ssno_idx');
            }

            if (Schema::hasIndex('wip_labels', 'wip_labels_production_model_id_idx')) {
                $table->dropIndex('wip_labels_production_model_id_idx');
            }

            if (Schema::hasColumn('wip_labels', 'production_model_id')) {
                $table->dropColumn('production_model_id');
            }
        });
    }
};
