<?php

use App\Models\ModelStage;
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
            $table->string('scan_type', 50)
                ->default(ModelStage::SCAN_TYPE_NO_SCAN)
                ->after('is_wip_stage');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('production_planning_trace_maps', function (Blueprint $table) {
            $table->dropColumn('scan_type');
        });
    }
};
