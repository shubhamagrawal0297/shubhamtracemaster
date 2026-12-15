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
        Schema::create('external_machine_data', function (Blueprint $table) {
            $table->id();
            $table->string('wip_code', 245);
            $table->string('external_stage_name', 245)->nullable();
            $table->string('stage_code', 245)->nullable();
            $table->longText('machine_data')->nullable();
            $table->timestamps();
            $table->index('id');
            $table->index('wip_code');
            $table->index('stage_code');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('external_machine_data');
    }
};
