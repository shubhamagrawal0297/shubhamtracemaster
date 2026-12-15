<?php

// ============================================================
// Author : Kiran-Designx
// Date : 2026-07-22
// Description : Changes the uniqueness scope of serial_no on
//               customer_label_excel_serials from being unique
//               per production_model_id to unique across the
//               whole table, since the same serial must never
//               be reused for any model.
// ============================================================

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $duplicates = DB::table('customer_label_excel_serials')
            ->select('serial_no')
            ->groupBy('serial_no')
            ->havingRaw('COUNT(*) > 1')
            ->pluck('serial_no');

        if ($duplicates->isNotEmpty()) {
            throw new \RuntimeException(
                'Cannot add UNIQUE(serial_no) on customer_label_excel_serials: duplicate serial_no values exist across models: '
                . $duplicates->implode(', ')
            );
        }

        if (Schema::hasIndex('customer_label_excel_serials', 'cles_model_serial_unique')) {
            Schema::table('customer_label_excel_serials', function (Blueprint $table) {
                $table->dropUnique('cles_model_serial_unique');
            });
        }

        if (! Schema::hasIndex('customer_label_excel_serials', 'cles_serial_unique')) {
            Schema::table('customer_label_excel_serials', function (Blueprint $table) {
                $table->unique('serial_no', 'cles_serial_unique');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex('customer_label_excel_serials', 'cles_serial_unique')) {
            Schema::table('customer_label_excel_serials', function (Blueprint $table) {
                $table->dropUnique('cles_serial_unique');
            });
        }

        if (! Schema::hasIndex('customer_label_excel_serials', 'cles_model_serial_unique')) {
            Schema::table('customer_label_excel_serials', function (Blueprint $table) {
                $table->unique(['production_model_id', 'serial_no'], 'cles_model_serial_unique');
            });
        }
    }
};
