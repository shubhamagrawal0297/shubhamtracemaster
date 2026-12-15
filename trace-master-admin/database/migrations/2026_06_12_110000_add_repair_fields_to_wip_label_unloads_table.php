<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wip_label_unloads', function (Blueprint $table) {
            $table->unsignedBigInteger('reload_model_stage_id')
                ->nullable()
                ->after('from_smog_hours')
                ->comment('Model stage where WIP should be loaded back for re-scan');
            $table->text('remark')->nullable()->after('reload_model_stage_id');

            $table->index('reload_model_stage_id', 'wlu_reload_stage_idx');
        });
    }

    public function down(): void
    {
        Schema::table('wip_label_unloads', function (Blueprint $table) {
            $table->dropIndex('wlu_reload_stage_idx');
            $table->dropColumn(['reload_model_stage_id', 'remark']);
        });
    }
};
