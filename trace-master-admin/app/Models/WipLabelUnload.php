<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WipLabelUnload extends Model
{
    protected $table = 'wip_label_unloads';

    protected $fillable = [
        'wip_label_id',
        'scanned_number',
        'issue_type_id',
        'model_stage_id',
        'production_planning_id',
        'line_id',
        'model_id',
        'operator_id',
        'status',
        'reload_model_stage_ids',
        'remark',
        'unloaded_at',
    ];

    protected $casts = [
        'status' => 'integer',
        'unloaded_at' => 'datetime',
        'reload_model_stage_ids' => 'array',
    ];

    public const STATUS_PENDING = 0;

    public const STATUS_REPAIRED = 1;
}
