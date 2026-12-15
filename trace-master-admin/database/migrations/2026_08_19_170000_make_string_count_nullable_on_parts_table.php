<?php

// ============================================================
// Author : Kiran-Designx
// Date : 2026-08-19
// Description : Allow NULL on parts.string_count so a cleared
// string count is stored as null and skipped in scan validation.
// ============================================================

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('parts', function (Blueprint $table) {
            $table->unsignedInteger('string_count')->nullable()->default(null)->change();
        });
    }

    public function down(): void
    {
        Schema::table('parts', function (Blueprint $table) {
            $table->unsignedInteger('string_count')->nullable(false)->default(0)->change();
        });
    }
};
