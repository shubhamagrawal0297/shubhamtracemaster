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
        Schema::table('stages', function (Blueprint $table) {
            $table->string('stage_code')->nullable()->after('name');
            $table->index('stage_code', 'stages_stage_code_idx');
        });

        Schema::table('production_planning_trace_maps', function (Blueprint $table) {
            $table->string('stage_code')->nullable()->after('stage_name');
            $table->index(['production_planning_id', 'stage_code'], 'ppvm_ppid_stage_code_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('production_planning_trace_maps', function (Blueprint $table) {
            $table->dropIndex('ppvm_ppid_stage_code_idx');
            $table->dropColumn('stage_code');
        });

        Schema::table('stages', function (Blueprint $table) {
            $table->dropIndex('stages_stage_code_idx');
            $table->dropColumn('stage_code');
        });
    }
};

