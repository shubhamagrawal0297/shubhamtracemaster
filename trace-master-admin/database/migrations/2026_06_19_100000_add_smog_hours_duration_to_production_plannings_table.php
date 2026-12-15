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
        Schema::table('production_plannings', function (Blueprint $table) {
            $table->time('smog_hours_duration')
                ->default('06:00:00')
                ->after('pallet_size')
                ->comment('Smog 6 Hours wait duration (HH:MM:SS), max 06:00:00');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('production_plannings', function (Blueprint $table) {
            $table->dropColumn('smog_hours_duration');
        });
    }
};
