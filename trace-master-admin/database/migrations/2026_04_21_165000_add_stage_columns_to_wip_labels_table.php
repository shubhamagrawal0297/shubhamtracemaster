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
            $table->unsignedBigInteger('model_stage_id')->nullable()->after('production_planning_id');
            $table->unsignedBigInteger('stage_id')->nullable()->after('model_stage_id');

            $table->index(['production_planning_id', 'model_stage_id'], 'wip_labels_planning_stage_idx');
            $table->index('stage_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('wip_labels', function (Blueprint $table) {
            $table->dropIndex('wip_labels_planning_stage_idx');
            $table->dropIndex(['stage_id']);
            $table->dropColumn(['model_stage_id', 'stage_id']);
        });
    }
};
