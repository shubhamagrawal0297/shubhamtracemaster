<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wip_labels', function (Blueprint $table) {
            $table->dropUnique('uq_wip_labels_wip_code');
            $table->unique(['wip_code', 'deleted_at'], 'uq_wip_labels_wip_code_deleted_at');
        });
    }

    public function down(): void
    {
        Schema::table('wip_labels', function (Blueprint $table) {
            $table->dropUnique('uq_wip_labels_wip_code_deleted_at');
            $table->unique('wip_code', 'uq_wip_labels_wip_code');
        });
    }
};

