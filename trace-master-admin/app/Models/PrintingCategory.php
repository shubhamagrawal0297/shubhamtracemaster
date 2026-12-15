<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Scopes\CompanyScope;
use App\Models\PrintingMaster;

class PrintingCategory extends Model
{
    use SoftDeletes;

    protected $table = 'printing_categories';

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

    public function printingMasters()
    {
        return $this->hasMany(PrintingMaster::class);
    }
}
