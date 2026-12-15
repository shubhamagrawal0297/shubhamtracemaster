<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class IssueType extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'name',
        'status',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'status' => 'integer',
        'created_by' => 'integer',
        'updated_by' => 'integer',
    ];

    protected $appends = [
        'status_name',
    ];

    public static function statusList(): array
    {
        return [
            0 => 'Inactive',
            1 => 'Active',
        ];
    }

    public function getStatusNameAttribute(): string
    {
        return self::statusList()[(int) $this->status] ?? 'Unknown';
    }
}
