<?php

// ============================================================
// Author : Kiran-Designx
// Date : 2026-07-02
// Description : Adds m_lot_number column to customer_labels so
//               Excel-upload generated labels carry the M LOT
//               NUMBER value from the uploaded Excel row.
// ============================================================

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_labels', function (Blueprint $table) {
            if (! Schema::hasColumn('customer_labels', 'm_lot_number')) {
                $table->string('m_lot_number', 255)
                    ->nullable()
                    ->after('sequence_serial_number')
                    ->comment('M LOT NUMBER from uploaded Excel — populated for excel_upload generation type only');
            }
        });
    }

    public function down(): void
    {
        Schema::table('customer_labels', function (Blueprint $table) {
            if (Schema::hasColumn('customer_labels', 'm_lot_number')) {
                $table->dropColumn('m_lot_number');
            }
        });
    }
};
