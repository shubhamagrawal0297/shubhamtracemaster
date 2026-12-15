<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wip_labels', function (Blueprint $table) {
            if (! Schema::hasColumn('wip_labels', 'sequence_serial_number')) {
                $table->integer('sequence_serial_number')
                    ->nullable()
                    ->after('sequence_no');
            }
        });
    }

    public function down(): void
    {
        Schema::table('wip_labels', function (Blueprint $table) {
            if (Schema::hasColumn('wip_labels', 'sequence_serial_number')) {
                $table->dropColumn('sequence_serial_number');
            }
        });
    }
};
