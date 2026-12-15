<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WipLabelScanLog extends Model
{
    protected $fillable = [
        'company_id',
        'production_planning_id',
        'wip_label_id',
        'model_stage_id',
        'stage_id',
        'scan_type',
        'result',
        'request_payload',
        'response_payload',
        'scanned_by',
        'scanned_at',
    ];

    protected $casts = [
        'request_payload' => 'array',
        'response_payload' => 'array',
        'scanned_at' => 'datetime',
    ];
}
