<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Append-only attempt log for `wip_label_stage_checks`.
 *
 * Every transition of a stage check (passed / failed / skipped) writes one row here so
 * stage-wise / station-wise / printer-wise success-vs-failure rollups can be computed
 * without losing history when the check row's status is later updated. The table is
 * deliberately denormalized — common scope keys (planning, label, stage, check_type,
 * reference_key, printing_master_id) are duplicated from the parent check row so reports
 * can group-by them without joining four tables.
 *
 * @see \App\Services\WipLabelStageCheckAttemptService::recordAttempt
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('wip_label_stage_check_attempts', function (Blueprint $table) {
            $table->id();

            $table->unsignedBigInteger('wip_label_stage_check_id')
                ->comment('FK -> wip_label_stage_checks.id');
            $table->unsignedInteger('attempt_no')->default(1)
                ->comment('1-based running counter per parent check row');

            // Denormalized scope keys (mirrors wip_label_stage_checks columns).
            $table->unsignedBigInteger('production_planning_id');
            $table->unsignedBigInteger('wip_label_id');
            $table->unsignedBigInteger('model_stage_id');
            $table->unsignedBigInteger('stage_id')->nullable();
            $table->string('check_type', 30)
                ->comment('wip_scan, wip_generate, previous_label_scan, part, mqtt, print');
            $table->string('reference_key', 120)->nullable();
            $table->unsignedBigInteger('printing_master_id')->nullable();

            // Outcome & values.
            $table->string('result', 12)
                ->comment('passed, failed, skipped');
            $table->text('actual_value')->nullable()
                ->comment('Scanned/attempted value (QR, part code, CSSNO, MQTT observed value, etc.)');
            $table->text('expected_value_snapshot')->nullable()
                ->comment('Expected value at the moment of the attempt (rules can change later)');
            $table->text('failure_reason')->nullable();
            $table->json('payload_json')->nullable()
                ->comment('Full attempt payload (rule eval, MQTT publish ack, print job ack, etc.)');
            $table->string('station_identifier', 120)->nullable()
                ->comment('Physical station tag, e.g. line_code/stage_code or printer name');

            $table->unsignedBigInteger('attempted_by')->nullable();
            $table->timestamp('attempted_at')->nullable();

            $table->timestamps();

            $table->unique(
                ['wip_label_stage_check_id', 'attempt_no'],
                'wlsca_check_attempt_no_unique'
            );
            $table->index(
                ['production_planning_id', 'model_stage_id', 'check_type', 'result'],
                'wlsca_planning_stage_type_result_idx'
            );
            $table->index(
                ['printing_master_id', 'result', 'attempted_at'],
                'wlsca_printer_result_time_idx'
            );
            $table->index(
                ['wip_label_id', 'attempted_at'],
                'wlsca_label_time_idx'
            );
            $table->index(
                ['attempted_by', 'result', 'attempted_at'],
                'wlsca_user_result_time_idx'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wip_label_stage_check_attempts');
    }
};
