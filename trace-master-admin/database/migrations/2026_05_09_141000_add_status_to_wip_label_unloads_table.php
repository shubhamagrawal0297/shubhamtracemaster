<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wip_label_unloads', function (Blueprint $table) {
            $table->tinyInteger('status')
                ->default(0)
                ->comment('0: Pending, 1: Repaired')
                ->after('operator_id');
        });
    }

    public function down(): void
    {
        Schema::table('wip_label_unloads', function (Blueprint $table) {
            $table->dropColumn('status');
        });
    }
};

