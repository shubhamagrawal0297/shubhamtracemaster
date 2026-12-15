<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ExternalMachineData extends Model
{
    protected $table = 'external_machine_data';

    protected $fillable = [
        'wip_code',
        'external_stage_name',
        'stage_code',
        'machine_data',
    ];

    protected $casts = [
        'machine_data' => 'array',
    ];
}
