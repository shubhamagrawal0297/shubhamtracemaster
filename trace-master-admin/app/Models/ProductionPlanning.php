<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Models\Company;
use App\Models\Line;
use App\Models\ProductionModel;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Scopes\CompanyScope;

class ProductionPlanning extends Model
{
    use SoftDeletes;

    protected $table = 'production_plannings';

    protected $fillable = [
        'company_id',
        'line_id',
        'production_model_id',
        'quantity',
        'pallet_size',
        'starting_sequence',
        'smog_hours_duration',
        'status',
    ];

    protected $appends = [
        'status_name'
    ];

    public static function statuslist() 
    {
        return [
            0 => 'In-active',
            1 => 'Active',
            2 => 'Completed',
            3 => 'Paused',
            //4 => 'Stop',
        ];
    }

    public function getStatusNameAttribute()
    {
        return self::statuslist()[$this->status] ?? 'Unknown';
    }

    public function company()
    {
        return $this->belongsTo(Company::class);
    }

    public function line()
    {
        return $this->belongsTo(Line::class);
    }

    public function production_model()
    {
        return $this->belongsTo(ProductionModel::class, 'production_model_id');
    }

    public function wipLabels()
    {
        return $this->hasMany(WipLabel::class);
    }

    public function stages()
    {
        return $this->hasMany(ProductionPlanningStage::class, 'production_planning_id');
    }

    // apply company scope to all queries company_id = Login user company_id
    protected static function booted()
    {
        static::addGlobalScope(new CompanyScope);
    }
}
