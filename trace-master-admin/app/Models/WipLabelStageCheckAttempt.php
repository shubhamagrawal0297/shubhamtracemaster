<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Append-only audit row written each time a {@see WipLabelStageCheck} transitions
 * (passed / failed / skipped). Centralized writer:
 * {@see \App\Services\WipLabelStageCheckAttemptService::recordAttempt}.
 */
class WipLabelStageCheckAttempt extends Model
{
    public const RESULT_PASSED = 'passed';
    public const RESULT_FAILED = 'failed';
    public const RESULT_SKIPPED = 'skipped';

    protected $table = 'wip_label_stage_check_attempts';

    protected $fillable = [
        'wip_label_stage_check_id',
        'attempt_no',
        'production_planning_id',
        'wip_label_id',
        'model_stage_id',
        'stage_id',
        'check_type',
        'reference_key',
        'printing_master_id',
        'result',
        'actual_value',
        'expected_value_snapshot',
        'failure_reason',
        'payload_json',
        'station_identifier',
        'attempted_by',
        'attempted_at',
    ];

    protected $casts = [
        'attempted_at' => 'datetime',
        'payload_json' => 'array',
    ];

    public function stageCheck()
    {
        return $this->belongsTo(WipLabelStageCheck::class, 'wip_label_stage_check_id');
    }

    public function wipLabel()
    {
        return $this->belongsTo(WipLabel::class, 'wip_label_id');
    }
}
