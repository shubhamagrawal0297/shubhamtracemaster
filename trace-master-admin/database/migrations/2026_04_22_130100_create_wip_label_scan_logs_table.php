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
        Schema::create('wip_label_scan_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->unsignedBigInteger('production_planning_id')->nullable();
            $table->unsignedBigInteger('wip_label_id')->nullable();
            $table->unsignedBigInteger('model_stage_id')->nullable();
            $table->unsignedBigInteger('stage_id')->nullable();
            $table->string('scan_type', 50)->default('validation_scan');
            $table->string('result', 20)->default('pass');
            $table->json('request_payload')->nullable();
            $table->json('response_payload')->nullable();
            $table->unsignedBigInteger('scanned_by')->nullable();
            $table->timestamp('scanned_at')->nullable();
            $table->timestamps();

            $table->index(['wip_label_id', 'scanned_at'], 'wip_scan_label_time_idx');
            $table->index(['production_planning_id', 'model_stage_id', 'scanned_at'], 'wip_scan_planning_stage_time_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('wip_label_scan_logs');
    }
};
