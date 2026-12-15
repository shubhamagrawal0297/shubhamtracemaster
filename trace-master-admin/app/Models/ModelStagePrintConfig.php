<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ModelStagePrintConfig extends Model
{
    public const PRINT_KIND_NEW_LABEL = 'new_label';

    public const PRINT_KIND_PREVIOUS_STAGE_LABEL = 'previous_stage_label';

    protected $table = 'model_stage_print_configs';

    protected $fillable = [
        'model_stage_id',
        'print_kind',
        'serial_start_number',
        'printing_master_id',
        'source_model_stage_id',
        'source_printing_master_id',
    ];

    protected $casts = [
        'model_stage_id' => 'integer',
        'printing_master_id' => 'integer',
        'source_model_stage_id' => 'integer',
        'source_printing_master_id' => 'integer',
    ];

    public function modelStage()
    {
        return $this->belongsTo(ModelStage::class, 'model_stage_id');
    }

    public function printingMaster()
    {
        return $this->belongsTo(PrintingMaster::class, 'printing_master_id');
    }

    public function sourceModelStage()
    {
        return $this->belongsTo(ModelStage::class, 'source_model_stage_id');
    }

    public function sourcePrintingMaster()
    {
        return $this->belongsTo(PrintingMaster::class, 'source_printing_master_id');
    }

    public function isReusePreviousStageLabel(): bool
    {
        return $this->print_kind === self::PRINT_KIND_PREVIOUS_STAGE_LABEL;
    }
}
