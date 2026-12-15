<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('wip_label_unloads', function (Blueprint $table) {
            $table->id();
            $table->bigInteger('wip_label_id');
            $table->string('scanned_number');
            $table->bigInteger('issue_type_id');
            $table->bigInteger('model_stage_id');
            $table->bigInteger('production_planning_id');
            $table->bigInteger('line_id');
            $table->bigInteger('model_id');
            $table->bigInteger('operator_id');
            $table->timestamp('unloaded_at');
            $table->timestamps();

            $table->index(['production_planning_id', 'model_stage_id'], 'wlu_plan_stage_idx');
            $table->index('wip_label_id', 'wlu_label_idx');
            $table->index('issue_type_id', 'wlu_issue_idx');
            $table->index('operator_id', 'wlu_operator_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wip_label_unloads');
    }
};

