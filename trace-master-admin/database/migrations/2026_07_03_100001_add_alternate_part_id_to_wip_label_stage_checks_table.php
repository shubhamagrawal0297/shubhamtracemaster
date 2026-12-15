<?php

// ============================================================
// Author : Kiran-Designx
// Date : 2026-07-03
// Description : Records which alternate part matched on a part scan;
// null means the configured primary part rules were used.
// ============================================================

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('wip_label_stage_checks', 'alternate_part_id')) {
            Schema::table('wip_label_stage_checks', function (Blueprint $table) {
                $table->foreignId('alternate_part_id')
                    ->nullable()
                    ->after('part_id')
                    ->constrained('parts')
                    ->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('wip_label_stage_checks', 'alternate_part_id')) {
            Schema::table('wip_label_stage_checks', function (Blueprint $table) {
                $table->dropConstrainedForeignId('alternate_part_id');
            });
        }
    }
};
