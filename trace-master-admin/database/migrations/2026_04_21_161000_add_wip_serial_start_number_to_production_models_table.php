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
        Schema::table('production_models', function (Blueprint $table) {
            $table->unsignedBigInteger('wip_serial_start_number')
                ->nullable()
                ->after('pallet_serial_start_number');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('production_models', function (Blueprint $table) {
            $table->dropColumn('wip_serial_start_number');
        });
    }
};
