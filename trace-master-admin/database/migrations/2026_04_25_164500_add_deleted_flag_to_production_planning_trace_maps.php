<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('production_planning_trace_maps', function (Blueprint $table) {
            $table->boolean('deleted')
                ->default(false)
                ->after('rules_json');
            $table->index(['production_planning_id', 'deleted'], 'idx_pptm_ppid_deleted');
        });

        DB::table('production_planning_trace_maps')
            ->whereNull('deleted')
            ->update(['deleted' => false]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('production_planning_trace_maps', function (Blueprint $table) {
            $table->dropIndex('idx_pptm_ppid_deleted');
            $table->dropColumn('deleted');
        });
    }
};

