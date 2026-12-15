<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CustomerLabelQualityUpload extends Model
{
    public const TYPE_OQC = 'oqc';

    public const TYPE_ELT = 'elt';

    protected $fillable = [
        'type',
        'production_planning_id',
        'production_line_id',
        'production_model_id',
        'anchor_customer_label_id',
        'anchor_customer_label',
        'anchor_sequence_serial_number',
        'lot_start_serial',
        'lot_end_serial',
        'pallet_size',
        'excel_serial_number_cell',
        'excel_defect_rate_cell',
        'excel_serial_value',
        'excel_defect_rate_value',
        'excel_lot_qty',
        'excel_sample_qty',
        'summary_status',
        'derived_status',
        'final_status',
        'excel_original_name',
        'excel_stored_path',
        'excel_file_hash',
        'remarks',
        'submitted_by',
        'submitted_at',
    ];

    protected $casts = [
        'anchor_sequence_serial_number' => 'integer',
        'lot_start_serial' => 'integer',
        'lot_end_serial' => 'integer',
        'pallet_size' => 'integer',
        'submitted_at' => 'datetime',
    ];

    public function productionPlanning(): BelongsTo
    {
        return $this->belongsTo(ProductionPlanning::class, 'production_planning_id');
    }

    public function productionModel(): BelongsTo
    {
        return $this->belongsTo(ProductionModel::class, 'production_model_id');
    }

    public function anchorCustomerLabel(): BelongsTo
    {
        return $this->belongsTo(CustomerLabel::class, 'anchor_customer_label_id');
    }

    public function submittedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }
}
