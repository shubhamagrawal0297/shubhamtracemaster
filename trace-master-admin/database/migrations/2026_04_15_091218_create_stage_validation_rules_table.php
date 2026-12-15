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
        Schema::create('stage_validation_rules', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('model_stage_id');
            $table->string('parameter_key')->comment('Process parameter to validate at this stage');
            $table->string('rule_operator')->nullable()->comment('==, !=, >, >=, <, <=, between');
            $table->string('rule_value')->nullable();
            $table->string('rule_min_value')->nullable();
            $table->string('rule_max_value')->nullable();
            $table->timestamps();

            $table->foreign('model_stage_id')
                ->references('id')
                ->on('model_stages')
                ->onDelete('cascade');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('stage_validation_rules');
    }
};
