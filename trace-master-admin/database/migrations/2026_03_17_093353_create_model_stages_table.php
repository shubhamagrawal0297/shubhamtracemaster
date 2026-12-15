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
        Schema::create('model_stages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('production_model_id')->constrained('production_models')->cascadeOnDelete();
            $table->foreignId('stage_id')->constrained('stages')->cascadeOnDelete();
            $table->integer('stage_sequence')->default(0);
            $table->string('stage_url', 500)->default(null)->nullable();
            $table->boolean('is_final_stage')->default(false);
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['company_id','production_model_id','stage_id','deleted_at'])->name('model_stages_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('model_stages');
    }
};
