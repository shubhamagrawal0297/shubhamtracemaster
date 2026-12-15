<?php

// ============================================================
// Author : Kiran-Designx
// Date : 2026-07-03
// Description : Adds nullable alternate_part_id FK on model_stage_parts
// for optional single alternate part selection per stage part row.
// ============================================================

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
        Schema::table('model_stage_parts', function (Blueprint $table) {
            $table->foreignId('alternate_part_id')
                ->nullable()
                ->after('part_id')
                ->constrained('parts')
                ->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('model_stage_parts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('alternate_part_id');
        });
    }
};
