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
        Schema::table('lines', function (Blueprint $table) {
            $table->index(['company_id', 'line_code'], 'idx_lines_company_line_code');
        });

        Schema::table('production_plannings', function (Blueprint $table) {
            $table->index(['company_id', 'line_id', 'status', 'id'], 'idx_pp_company_line_status_id');
            $table->index('production_model_id', 'idx_pp_model_id');
        });

        Schema::table('wip_labels', function (Blueprint $table) {
            $table->index(['model_stage_id', 'wip_code'], 'idx_wl_model_stage_wip_code');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('wip_labels', function (Blueprint $table) {
            $table->dropIndex('idx_wl_model_stage_wip_code');
        });

        Schema::table('production_plannings', function (Blueprint $table) {
            $table->dropIndex('idx_pp_model_id');
            $table->dropIndex('idx_pp_company_line_status_id');
        });

        Schema::table('lines', function (Blueprint $table) {
            $table->dropIndex('idx_lines_company_line_code');
        });
    }
};
