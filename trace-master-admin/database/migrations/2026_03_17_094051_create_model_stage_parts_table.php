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
        Schema::create('model_stage_parts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('model_stage_id')->constrained('model_stages')->cascadeOnDelete();
            $table->foreignId('part_id')->constrained('parts')->cascadeOnDelete();
            $table->string('validation_pattern')->nullable()->comment('e.g., SF124 Match this number with scanned part QR-code');
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['company_id','model_stage_id','part_id','deleted_at'])->name('model_stage_parts_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('model_stage_parts');
    }
};
