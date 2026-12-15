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
        Schema::create('wip_label_stage_checks', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->unsignedBigInteger('production_planning_id');
            $table->unsignedBigInteger('wip_label_id');
            $table->unsignedBigInteger('model_stage_id');
            $table->unsignedBigInteger('stage_id');
            $table->unsignedBigInteger('trace_map_id')->nullable();
            $table->unsignedBigInteger('printing_master_id')->nullable();
            $table->string('check_type', 20)->comment('wip_label,part,mqtt');
            $table->string('reference_key', 120)->nullable();
            $table->string('parameter_key')->nullable();
            $table->tinyInteger('status')->default(0)->comment('0:pending,1:in_progress,2:passed,3:failed,4:by_pass');
            $table->text('expected_value')->nullable();
            $table->text('actual_value')->nullable();
            $table->text('reason')->nullable();
            $table->unsignedBigInteger('validated_by')->nullable();
            $table->timestamp('validated_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(
                ['wip_label_id', 'model_stage_id', 'check_type', 'reference_key'],
                'wip_label_stage_checks_unique'
            );
            $table->index(['production_planning_id', 'model_stage_id', 'status'], 'wip_stage_checks_progress_idx');
            $table->index(['wip_label_id', 'model_stage_id', 'status'], 'wip_stage_checks_label_idx');
            $table->index(['model_stage_id', 'check_type', 'printing_master_id'], 'wlsc_stage_check_pm_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('wip_label_stage_checks');
    }
};
