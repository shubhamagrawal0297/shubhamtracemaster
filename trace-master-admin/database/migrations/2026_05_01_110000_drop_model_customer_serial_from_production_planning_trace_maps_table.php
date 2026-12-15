<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        if (! Schema::hasTable('production_planning_trace_maps')) {
            return;
        }

        Schema::table('production_planning_trace_maps', function (Blueprint $table) {
            if (Schema::hasColumn('production_planning_trace_maps', 'model_customer_serial_start_number')) {
                $table->dropColumn('model_customer_serial_start_number');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('production_planning_trace_maps')) {
            return;
        }

        Schema::table('production_planning_trace_maps', function (Blueprint $table) {
            if (! Schema::hasColumn('production_planning_trace_maps', 'model_customer_serial_start_number')) {
                $table->string('model_customer_serial_start_number')->nullable();
            }
        });
    }
};
