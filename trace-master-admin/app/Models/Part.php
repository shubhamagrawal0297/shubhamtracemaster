<?php

namespace App\Models;

use App\Scopes\CompanyScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Models\PartCategory;

class Part extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'company_id',
        'name',
        'description',
        'part_category_id',
        'master_string',
        'erp_code',
        'string_count',
        'model_number',
        'serial_no_logic',
        'validation_type',
        'is_serialize_rm',
        'status',
        'serial_start',
        'serial_end',
        'nomenclature',
        'nomenclature_value',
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

    public function partCategory()
    {
        return $this->belongsTo(PartCategory::class, 'part_category_id');
    }

    // apply company scope to all queries company_id = Login user company_id
    protected static function booted()
    {
        static::addGlobalScope(new CompanyScope);
    }
}