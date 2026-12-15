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
        Schema::create('production_planning_stages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('production_planning_id')->constrained()->cascadeOnDelete();
            $table->foreignId('model_stage_id')->constrained()->cascadeOnDelete();
            $table->tinyInteger('status')->default(1)->comment('1: Active, 0: Inactive , 2 : Completed , 3 : Paused');
            $table->timestamps();
            $table->softDeletes();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('production_planning_stages');
    }
};
