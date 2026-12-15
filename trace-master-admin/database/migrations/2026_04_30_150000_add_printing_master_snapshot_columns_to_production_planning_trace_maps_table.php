<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Snapshot columns from printing_masters onto trace maps (filled on sync).
     */
    public function up(): void
    {
        Schema::table('production_planning_trace_maps', function (Blueprint $table) {
            $table->string('name')->nullable()->after('printing_master_nomenclature');
            $table->string('factory_code')->nullable()->after('name');
            $table->string('location_code')->nullable()->after('factory_code');
            $table->string('year')->nullable()->after('location_code');
            $table->string('year_alphabet')->nullable()->after('year');
            $table->string('month')->nullable()->after('year_alphabet');
            $table->string('month_alphabet')->nullable()->after('month');
            $table->string('week')->nullable()->after('month_alphabet');
            $table->string('week_alphabet')->nullable()->after('week');
            $table->string('day')->nullable()->after('week_alphabet');
            $table->integer('serial_limit')->nullable()->after('day');
            $table->string('reset_serial')->nullable()->after('serial_limit');
            $table->string('special_character')->nullable()->after('reset_serial');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('production_planning_trace_maps', function (Blueprint $table) {
            $table->dropColumn([
                'name',
                'factory_code',
                'location_code',
                'year',
                'year_alphabet',
                'month',
                'month_alphabet',
                'week',
                'week_alphabet',
                'day',
                'serial_limit',
                'reset_serial',
                'special_character',
            ]);
        });
    }
};
