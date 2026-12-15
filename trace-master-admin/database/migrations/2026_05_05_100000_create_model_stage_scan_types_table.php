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
        Schema::create('model_stage_scan_types', function (Blueprint $table) {
            $table->id();
            $table->foreignId('model_stage_id')
                ->constrained('model_stages')
                ->cascadeOnDelete();
            $table->foreignId('printing_master_id')
                ->nullable()
                ->constrained('printing_masters')
                ->nullOnDelete();
            $table->foreignId('source_model_stage_id')
                ->nullable()
                ->constrained('model_stages')
                ->nullOnDelete();
            $table->string('scan_kind', 50)->default('no_scan');
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();

            $table->index(['model_stage_id', 'sort_order'], 'msst_model_stage_sort_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('model_stage_scan_types');
    }
};
