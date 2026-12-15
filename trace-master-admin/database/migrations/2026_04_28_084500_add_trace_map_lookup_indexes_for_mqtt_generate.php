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
        Schema::table('production_planning_trace_maps', function (Blueprint $table) {
            $table->index(
                ['company_id', 'line_id', 'stage_code', 'planning_status'],
                'idx_pptm_company_line_stage_plan'
            );
            $table->index(
                ['production_planning_id', 'model_stage_id', 'stage_id'],
                'idx_pptm_planning_model_stage'
            );
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('production_planning_trace_maps', function (Blueprint $table) {
            $table->dropIndex('idx_pptm_planning_model_stage');
            $table->dropIndex('idx_pptm_company_line_stage_plan');
        });
    }
};
