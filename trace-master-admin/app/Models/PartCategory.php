<?php

namespace App\Models;

use App\Scopes\CompanyScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class PartCategory extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'company_id',
        'name',
        'description',
        'status',
    ];

    protected $appends = [
        'status_name'
    ];

    public function getStatusNameAttribute()
    {
        return match($this->status) {
            0 => 'In-active',
            1 => 'Active',
            default => 'Unknown',
        };
    }

    // apply company scope to all queries company_id = Login user company_id
    protected static function booted()
    {
        static::addGlobalScope(new CompanyScope);
    }
}
