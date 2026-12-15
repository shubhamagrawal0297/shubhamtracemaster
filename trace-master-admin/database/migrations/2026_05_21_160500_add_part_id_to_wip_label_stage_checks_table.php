<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('wip_label_stage_checks', 'part_id')) {
            Schema::table('wip_label_stage_checks', function (Blueprint $table) {
                $table->unsignedBigInteger('part_id')->nullable()->after('trace_map_id');
            });
        }

    }

    public function down(): void
    {
        if (Schema::hasColumn('wip_label_stage_checks', 'part_id')) {
            Schema::table('wip_label_stage_checks', function (Blueprint $table) {
                $table->dropColumn('part_id');
            });
        }
    }
};
