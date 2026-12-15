<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class WipLabelStageHistory extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'company_id',
        'production_planning_id',
        'wip_label_id',
        'model_stage_id',
        'stage_id',
        'stage_sequence',
        'status',
        'entered_at',
        'exited_at',
        'passed_at',
        'failed_at',
        'attempt_count',
        'last_scanned_by',
        'last_scan_station',
        'failure_reason',
    ];

    protected $casts = [
        'entered_at' => 'datetime',
        'exited_at' => 'datetime',
        'passed_at' => 'datetime',
        'failed_at' => 'datetime',
    ];

    public function wipLabel()
    {
        return $this->belongsTo(WipLabel::class, 'wip_label_id');
    }
}
