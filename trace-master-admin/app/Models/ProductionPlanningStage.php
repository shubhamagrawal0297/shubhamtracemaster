<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Scopes\CompanyScope;
use App\Models\ProductionPlanning;
use App\Models\ModelStage;

class ProductionPlanningStage extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'production_planning_id',
        'model_stage_id',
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
            3 => 'Paused'
        ];
    }
    
    public function getStatusNameAttribute()
    {
        return self::statuslist()[$this->status] ?? 'Unknown';
    }
    
    public function productionPlanning()
    {
        return $this->belongsTo(ProductionPlanning::class);
    }

    public function stage()
    {
        return $this->belongsTo(ModelStage::class, 'model_stage_id');
    }
}
