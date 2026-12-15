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
        Schema::create('wip_label_stage_histories', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->unsignedBigInteger('production_planning_id');
            $table->unsignedBigInteger('wip_label_id');
            $table->unsignedBigInteger('model_stage_id');
            $table->unsignedBigInteger('stage_id');
            $table->unsignedInteger('stage_sequence')->default(0);
            $table->tinyInteger('status')->default(0)->comment('0: pending, 1: in_progress, 2: passed, 3: failed, 4: skipped, 5: blocked');
            $table->timestamp('entered_at')->nullable();
            $table->timestamp('exited_at')->nullable();
            $table->timestamp('passed_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->unsignedInteger('attempt_count')->default(0);
            $table->unsignedBigInteger('last_scanned_by')->nullable();
            $table->string('last_scan_station')->nullable();
            $table->text('failure_reason')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['wip_label_id', 'model_stage_id', 'deleted_at'], 'wip_label_stage_unique');
            $table->index(['production_planning_id', 'model_stage_id', 'status'], 'wip_stage_progress_idx');
            $table->index(['wip_label_id', 'stage_sequence'], 'wip_stage_sequence_idx');
            $table->index(['production_planning_id', 'stage_sequence', 'status'], 'wip_stage_rollup_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('wip_label_stage_histories');
    }
};
