<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CustomerLabelQuality extends Model
{
    protected $table = 'customer_label_qualities';

    public const STATUS_WIP_JOURNEY_COMPLETED = 'Completed';

    protected $fillable = [
        'customer_label_id',
        'wip_label_id',
        'production_planning_id',
        'sequence_serial_number',
        'status_wip_journey',
        'status_oqc',
        'status_oqc_upload_id',
        'status_oqc_at',
        'status_elt',
        'status_elt_upload_id',
        'status_elt_at',
        'status_smog_hours',
        'status_smog_hours_remarks',
        'status_smog_hours_by',
        'status_smog_hours_at',
        'status_smog_12_hours',
        'status_smog_12_hours_remarks',
        'status_smog_12_hours_by',
        'status_smog_12_hours_at',
    ];

    protected $casts = [
        'sequence_serial_number' => 'integer',
        'status_oqc_at' => 'datetime',
        'status_elt_at' => 'datetime',
        'status_smog_hours_at' => 'datetime',
        'status_smog_12_hours_at' => 'datetime',
    ];

    public function customerLabel(): BelongsTo
    {
        return $this->belongsTo(CustomerLabel::class);
    }

    public function wipLabel(): BelongsTo
    {
        return $this->belongsTo(WipLabel::class, 'wip_label_id');
    }

    public function productionPlanning(): BelongsTo
    {
        return $this->belongsTo(ProductionPlanning::class, 'production_planning_id');
    }

    public function oqcUpload(): BelongsTo
    {
        return $this->belongsTo(CustomerLabelQualityUpload::class, 'status_oqc_upload_id');
    }

    public function eltUpload(): BelongsTo
    {
        return $this->belongsTo(CustomerLabelQualityUpload::class, 'status_elt_upload_id');
    }

    // [Kiran-Designx | 2026-09-01] Operator who recorded Smog 6/12 Hours result
    public function smogHoursByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'status_smog_hours_by');
    }

    public function smog12HoursByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'status_smog_12_hours_by');
    }
}
