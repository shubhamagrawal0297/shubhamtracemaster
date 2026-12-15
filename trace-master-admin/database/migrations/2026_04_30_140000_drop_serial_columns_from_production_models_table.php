<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('production_models', function (Blueprint $table) {
            if (Schema::hasColumn('production_models', 'customer_serial_start_number')) {
                $table->dropColumn('customer_serial_start_number');
            }
            if (Schema::hasColumn('production_models', 'pallet_serial_start_number')) {
                $table->dropColumn('pallet_serial_start_number');
            }
            if (Schema::hasColumn('production_models', 'wip_serial_start_number')) {
                $table->dropColumn('wip_serial_start_number');
            }
        });
    }

    public function down(): void
    {
        Schema::table('production_models', function (Blueprint $table) {
            $table->string('customer_serial_start_number')->nullable();
            $table->string('pallet_serial_start_number')->nullable();
            $table->unsignedBigInteger('wip_serial_start_number')->nullable();
        });
    }
};
