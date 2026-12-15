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
            if (! Schema::hasColumn('production_planning_trace_maps', 'wip_prefix')) {
                $table->string('wip_prefix')->nullable()->after('model_code');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('production_planning_trace_maps')) {
            return;
        }

        Schema::table('production_planning_trace_maps', function (Blueprint $table) {
            if (Schema::hasColumn('production_planning_trace_maps', 'wip_prefix')) {
                $table->dropColumn('wip_prefix');
            }
        });
    }
};
