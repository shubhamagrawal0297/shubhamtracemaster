<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('production_models', function (Blueprint $table) {
            if (! Schema::hasColumn('production_models', 'excel_serial_number_cell')) {
                $table->string('excel_serial_number_cell', 20)
                    ->nullable()
                    ->after('wip_prefix');
            }

            if (! Schema::hasColumn('production_models', 'excel_defect_rate_cell')) {
                $table->string('excel_defect_rate_cell', 20)
                    ->nullable()
                    ->after('excel_serial_number_cell');
            }
        });
    }

    public function down(): void
    {
        Schema::table('production_models', function (Blueprint $table) {
            if (Schema::hasColumn('production_models', 'excel_defect_rate_cell')) {
                $table->dropColumn('excel_defect_rate_cell');
            }

            if (Schema::hasColumn('production_models', 'excel_serial_number_cell')) {
                $table->dropColumn('excel_serial_number_cell');
            }
        });
    }
};
