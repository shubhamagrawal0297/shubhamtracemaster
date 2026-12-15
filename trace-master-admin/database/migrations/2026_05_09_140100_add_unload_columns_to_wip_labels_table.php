<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wip_labels', function (Blueprint $table) {
            $table->boolean('is_unloaded')->default(false)->after('is_printed');
            $table->timestamp('unloaded_at')->nullable()->after('printed_at');
        });
    }

    public function down(): void
    {
        Schema::table('wip_labels', function (Blueprint $table) {
            $table->dropColumn(['is_unloaded', 'unloaded_at']);
        });
    }
};

