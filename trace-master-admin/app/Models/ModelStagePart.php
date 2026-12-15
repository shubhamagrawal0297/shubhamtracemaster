<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Models\Part;
use App\Scopes\CompanyScope;

class ModelStagePart extends Model
{
    use SoftDeletes;

    protected $table = 'model_stage_parts';
    
    protected $fillable = [
        'company_id',
        'model_stage_id',
        'part_id',
        'alternate_part_id',
        'validation_pattern',
    ];

    public function part()
    {
        return $this->belongsTo(Part::class);
    }

    // [Kiran-Designx | 2026-07-03] Optional single alternate part FK for admin parts configuration
    public function alternatePart()
    {
        return $this->belongsTo(Part::class, 'alternate_part_id');
    }

    // apply company scope to all queries company_id = Login user company_id
    protected static function booted()
    {
        static::addGlobalScope(new CompanyScope);
    }
}
