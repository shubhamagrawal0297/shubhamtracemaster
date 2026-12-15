<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wip_label_stage_checks', function (Blueprint $table) {
            if (Schema::hasColumn('wip_label_stage_checks', 'sequence_serial_number')) {
                $table->dropColumn('sequence_serial_number');
            }
        });
    }

    public function down(): void
    {
        Schema::table('wip_label_stage_checks', function (Blueprint $table) {
            if (! Schema::hasColumn('wip_label_stage_checks', 'sequence_serial_number')) {
                $table->integer('sequence_serial_number')
                    ->nullable()
                    ->after('actual_value');
            }
        });
    }
};
