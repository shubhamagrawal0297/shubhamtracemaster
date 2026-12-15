<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('production_planning_trace_maps', function (Blueprint $table) {
            $table->unsignedBigInteger('part_category_id')->nullable()->after('part_id');
            $table->string('part_category_name', 255)->nullable()->after('part_category_id');
        });
    }

    public function down(): void
    {
        Schema::table('production_planning_trace_maps', function (Blueprint $table) {
            $table->dropColumn(['part_category_id', 'part_category_name']);
        });
    }
};
