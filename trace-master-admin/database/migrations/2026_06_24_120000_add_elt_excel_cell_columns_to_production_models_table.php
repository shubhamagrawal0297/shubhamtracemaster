<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('production_models', function (Blueprint $table) {
            $table->string('elt_excel_serial_number_cell', 20)
                ->nullable()
                ->after('excel_defect_rate_cell');

            $table->string('elt_excel_defect_rate_cell', 20)
                ->nullable()
                ->after('elt_excel_serial_number_cell');
        });
    }

    public function down(): void
    {
        Schema::table('production_models', function (Blueprint $table) {
            $table->dropColumn(['elt_excel_serial_number_cell', 'elt_excel_defect_rate_cell']);
        });
    }
};
