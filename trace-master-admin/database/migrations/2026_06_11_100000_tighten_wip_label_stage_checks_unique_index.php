<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wip_label_stage_checks', function (Blueprint $table) {
            $table->dropUnique('wip_label_stage_checks_unique');
            $table->unique(
                ['wip_label_id', 'model_stage_id', 'check_type', 'reference_key'],
                'wip_label_stage_checks_unique'
            );
        });
    }

    public function down(): void
    {
        Schema::table('wip_label_stage_checks', function (Blueprint $table) {
            $table->dropUnique('wip_label_stage_checks_unique');
            $table->unique(
                ['wip_label_id', 'model_stage_id', 'check_type', 'reference_key', 'deleted_at'],
                'wip_label_stage_checks_unique'
            );
        });
    }
};
