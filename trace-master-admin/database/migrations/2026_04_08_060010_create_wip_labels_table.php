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
        Schema::create('wip_labels', function (Blueprint $table) {
            $table->id();
            $table->foreignId('production_planning_id')->constrained()->cascadeOnDelete();

            $table->string('wip_code')->nullable();

            $table->string('sequence_no')->nullable();
            
            $table->tinyInteger('status')->default(1)->comment('1: Active, 2: Used, 3: Cancelled');

            $table->boolean('is_printed')->default(false);
            $table->timestamp('printed_at')->nullable();
            $table->integer('print_count')->default(0);

            $table->timestamps();
            $table->softDeletes();

            $table->index('production_planning_id');
            $table->index('wip_code');
            $table->index('status');
            $table->unique(['wip_code', 'deleted_at']);
            
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('wip_labels');
    }
};
