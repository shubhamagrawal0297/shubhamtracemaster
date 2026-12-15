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
            if (Schema::hasColumn('production_planning_trace_maps', 'print_config_json')) {
                return;
            }
            $table->json('print_config_json')
                ->nullable()
                ->after('rules_json');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('production_planning_trace_maps', function (Blueprint $table) {
            if (Schema::hasColumn('production_planning_trace_maps', 'print_config_json')) {
                $table->dropColumn('print_config_json');
            }
        });
    }
};
