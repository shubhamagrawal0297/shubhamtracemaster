<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::create('model_stage_print_configs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('model_stage_id')
                ->constrained('model_stages')
                ->cascadeOnDelete();
            $table->unsignedInteger('print_count')->default(1);
            $table->unsignedInteger('serial_start_number')->default(1)->nullable();
            $table->foreignId('printing_master_id')
                ->nullable()
                ->constrained('printing_masters')
                ->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('model_stage_print_configs');
    }
};
