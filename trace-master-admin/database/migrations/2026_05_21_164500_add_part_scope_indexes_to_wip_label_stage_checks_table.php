<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wip_label_stage_checks', function (Blueprint $table) {
            $table->index(
                ['wip_label_id', 'model_stage_id', 'check_type', 'part_id'],
                'wlsc_label_stage_type_part_idx'
            );

            $table->index(
                ['production_planning_id', 'model_stage_id', 'check_type', 'part_id', 'status', 'wip_label_id'],
                'wlsc_part_validation_scope_idx'
            );
        });
    }

    public function down(): void
    {
        Schema::table('wip_label_stage_checks', function (Blueprint $table) {
            $table->dropIndex('wlsc_label_stage_type_part_idx');
            $table->dropIndex('wlsc_part_validation_scope_idx');
        });
    }
};
