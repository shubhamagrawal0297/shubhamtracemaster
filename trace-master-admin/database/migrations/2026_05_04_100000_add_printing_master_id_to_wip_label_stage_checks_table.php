<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('wip_label_stage_checks', 'printing_master_id')) {
            Schema::table('wip_label_stage_checks', function (Blueprint $table) {
                $table->unsignedBigInteger('printing_master_id')
                    ->nullable()
                    ->after('trace_map_id');
            });
        }

        if (! Schema::hasIndex('wip_label_stage_checks', 'wlsc_stage_check_pm_idx')) {
            Schema::table('wip_label_stage_checks', function (Blueprint $table) {
                $table->index(['model_stage_id', 'check_type', 'printing_master_id'], 'wlsc_stage_check_pm_idx');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex('wip_label_stage_checks', 'wlsc_stage_check_pm_idx')) {
            Schema::table('wip_label_stage_checks', function (Blueprint $table) {
                $table->dropIndex('wlsc_stage_check_pm_idx');
            });
        }

        if (Schema::hasColumn('wip_label_stage_checks', 'printing_master_id')) {
            Schema::table('wip_label_stage_checks', function (Blueprint $table) {
                $table->dropColumn('printing_master_id');
            });
        }
    }
};
