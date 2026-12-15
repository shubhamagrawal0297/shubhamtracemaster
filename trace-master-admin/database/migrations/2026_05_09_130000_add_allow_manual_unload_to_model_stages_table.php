<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('model_stages', function (Blueprint $table) {
            $table->boolean('allow_manual_unload')->default(false)->after('is_wip_stage');
        });
    }

    public function down(): void
    {
        Schema::table('model_stages', function (Blueprint $table) {
            $table->dropColumn('allow_manual_unload');
        });
    }
};
