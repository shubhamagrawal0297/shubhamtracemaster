<?php

// ============================================================
// Author : Kiran-Designx
// Date : 2026-07-06
// Description : Replaces legacy single reload_model_stage_id with
// reload_model_stage_ids JSON for multi-stage Repair/Rework.
// ============================================================

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wip_label_unloads', function (Blueprint $table) {
            if (Schema::hasColumn('wip_label_unloads', 'reload_model_stage_id')) {
                if (Schema::hasIndex('wip_label_unloads', 'wlu_reload_stage_idx')) {
                    $table->dropIndex('wlu_reload_stage_idx');
                }
                $table->dropColumn('reload_model_stage_id');
            }

            if (! Schema::hasColumn('wip_label_unloads', 'reload_model_stage_ids')) {
                $table->json('reload_model_stage_ids')
                    ->nullable()
                    ->comment('Model stages selected for re-scan in Repair/Rework');
            }
        });
    }

    public function down(): void
    {
        Schema::table('wip_label_unloads', function (Blueprint $table) {
            if (Schema::hasColumn('wip_label_unloads', 'reload_model_stage_ids')) {
                $table->dropColumn('reload_model_stage_ids');
            }

            if (! Schema::hasColumn('wip_label_unloads', 'reload_model_stage_id')) {
                $table->unsignedBigInteger('reload_model_stage_id')
                    ->nullable()
                    ->after('from_smog_hours')
                    ->comment('Model stage where WIP should be loaded back for re-scan');

                $table->index('reload_model_stage_id', 'wlu_reload_stage_idx');
            }
        });
    }
};
