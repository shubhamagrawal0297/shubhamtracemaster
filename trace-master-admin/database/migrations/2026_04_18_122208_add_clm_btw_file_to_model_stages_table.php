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
            $table->string('btw_file_name')->nullable();
            $table->string('btw_file_path')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('model_stages', function (Blueprint $table) {
            $table->dropColumn('btw_file_name');
            $table->dropColumn('btw_file_path');
        });
    }
};
