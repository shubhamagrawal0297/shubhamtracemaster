<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ModelStageScanType extends Model
{
    public const KIND_NO_SCAN = 'no_scan';

    public const KIND_PREVIOUS_STAGE_LABEL = 'previous_stage_label';

    protected $table = 'model_stage_scan_types';

    protected $fillable = [
        'model_stage_id',
        'printing_master_id',
        'source_model_stage_id',
        'scan_kind',
        'sort_order',
    ];

    protected $casts = [
        'model_stage_id' => 'integer',
        'printing_master_id' => 'integer',
        'source_model_stage_id' => 'integer',
        'sort_order' => 'integer',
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
}
