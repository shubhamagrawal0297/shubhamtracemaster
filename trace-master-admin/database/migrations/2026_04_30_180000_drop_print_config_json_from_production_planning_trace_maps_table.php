<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('production_planning_trace_maps')) {
            return;
        }
        Schema::table('production_planning_trace_maps', function (Blueprint $table) {
            if (Schema::hasColumn('production_planning_trace_maps', 'print_config_json')) {
                $table->dropColumn('print_config_json');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('production_planning_trace_maps')) {
            return;
        }
        Schema::table('production_planning_trace_maps', function (Blueprint $table) {
            if (! Schema::hasColumn('production_planning_trace_maps', 'print_config_json')) {
                $table->json('print_config_json')->nullable()->after('rules_json');
            }
        });
    }
};
