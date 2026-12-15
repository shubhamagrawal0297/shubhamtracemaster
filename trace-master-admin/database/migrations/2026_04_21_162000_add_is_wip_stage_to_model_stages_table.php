<?php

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
        Schema::table('model_stages', function (Blueprint $table) {
            $table->boolean('is_wip_stage')->default(false)->after('is_final_stage');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('model_stages', function (Blueprint $table) {
            $table->dropColumn('is_wip_stage');
        });
    }
};
