<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Models\ModelStage;
use App\Scopes\CompanyScope;

class ProductionModel extends Model
{
    use SoftDeletes;

    protected $table = 'production_models';
    
    protected $fillable = [
        'company_id',
        'name',
        'brand_id',
        'status',
        'material_type',
        'base_code',
        'erp_code',
        'kit_number',
        'inverter_code',
        'ac_type_code',
        'model_code_rating',
        'item_no',
        'model_code',
        'wip_prefix',
        'excel_serial_number_cell',
        'excel_defect_rate_cell',
        'elt_excel_serial_number_cell',
        'elt_excel_defect_rate_cell',
        // [Kiran-Designx | 2026-07-01] Added to support standard vs excel_upload serial generation mode
        'customer_serial_generation_type',
        'cloned_from_production_model_id',
        'cloned_at',
    ];

    protected $casts = [
        'cloned_at' => 'datetime',
    ];

    public function brand()
    {
        return $this->belongsTo(Brand::class);
    }

    public function stages()
    {
        return $this->hasMany(ModelStage::class, 'production_model_id')->orderBy('stage_sequence','asc');
    }

    public function clonedFrom()
    {
        return $this->belongsTo(ProductionModel::class, 'cloned_from_production_model_id');
    }

    // apply company scope to all queries company_id = Login user company_id
    protected static function booted()
    {
        static::addGlobalScope(new CompanyScope);
    }
}
