<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Models\Stage;
use App\Models\ModelStagePart;
use App\Models\ModelStageScanType;
use App\Models\ProductionModel;
use App\Scopes\CompanyScope;
use App\Models\StageValidationRule;

class ModelStage extends Model
{
    use SoftDeletes;

    public const SCAN_TYPE_NO_SCAN = 'no_scan';
    public const SCAN_TYPE_WIP_SCAN = 'wip_scan';
    public const SCAN_TYPE_PREVIOUS_STAGE_LABEL = 'previous_stage_label';

    // [Kiran-Designx | 2026-07-14] MQTT machine validation mode on model stage config
    public const MQTT_VALIDATION_TYPE_MANUAL = 'manual';
    public const MQTT_VALIDATION_TYPE_AUTOMATIC = 'automatic';

    protected $table = 'model_stages';

    protected $fillable = [
        'company_id',
        'production_model_id',
        'stage_id',
        'stage_sequence',
        'is_final_stage',
        'is_wip_stage',
        'allow_manual_unload',
        'mqtt_validation_type',
        'scan_type',
        'btw_file_name',
        'btw_file_path',
        'stage_url'
    ];

    protected $casts = [
        'is_final_stage' => 'boolean',
        'is_wip_stage' => 'boolean',
        'allow_manual_unload' => 'boolean',
    ];

    protected $appends = ['btw_file_url'];

    public function getBtwFileUrlAttribute()
    {
        return $this->btw_file_path ? url('storage/' . $this->btw_file_path) : null;
    }

    public function productionModel()
    {
        return $this->belongsTo(ProductionModel::class, 'production_model_id');
    }

    public function stage()
    {
        return $this->belongsTo(Stage::class, 'stage_id');
    }

    public function parts()
    {
        return $this->hasMany(ModelStagePart::class, 'model_stage_id');
    }

    public function rules()
    {
        return $this->hasMany(StageValidationRule::class, 'model_stage_id');
    }

    public function printConfigs()
    {
        return $this->hasMany(ModelStagePrintConfig::class, 'model_stage_id')->orderBy('id');
    }

    public function stageScanTypes()
    {
        return $this->hasMany(ModelStageScanType::class, 'model_stage_id')->orderBy('sort_order');
    }

    // apply company scope to all queries company_id = Login user company_id
    protected static function booted()
    {
        static::addGlobalScope(new CompanyScope);
    }

    public static function scanTypes(): array
    {
        return [
            ['id' => self::SCAN_TYPE_NO_SCAN, 'name' => 'No Scan'],
            ['id' => self::SCAN_TYPE_WIP_SCAN, 'name' => 'WIP Scan'],
            ['id' => self::SCAN_TYPE_PREVIOUS_STAGE_LABEL, 'name' => 'Previous Stage Label'],
        ];
    }

    // [Kiran-Designx | 2026-07-14] Options for MQTT Validation Type on stage configuration
    public static function mqttValidationTypes(): array
    {
        return [
            ['id' => self::MQTT_VALIDATION_TYPE_MANUAL, 'name' => 'Manual'],
            ['id' => self::MQTT_VALIDATION_TYPE_AUTOMATIC, 'name' => 'Automatic'],
        ];
    }
}
