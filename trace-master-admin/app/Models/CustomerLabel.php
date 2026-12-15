<?php

namespace App\Models;

use App\Models\Concerns\ArchivesCustomerLabelOnSoftDelete;
use App\Models\Scopes\ArchiveCustomerLabelOnSoftDeleteScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class CustomerLabel extends Model
{
    use ArchivesCustomerLabelOnSoftDelete, SoftDeletes {
        ArchivesCustomerLabelOnSoftDelete::runSoftDelete insteadof SoftDeletes;
    }

    protected $table = 'customer_labels';

    protected $fillable = [
        'company_id',
        'production_planning_id',
        'production_model_id',
        'wip_label_id',
        'model_stage_id',
        'stage_id',
        'station_id',
        'deleted_station_id',
        'printing_master_id',
        'customer_label',
        'deleted_customer_label',
        'sequence_no',
        'sequence_serial_number',
        // [Kiran-Designx | 2026-07-02] M LOT NUMBER from Excel — populated for excel_upload generation type
        'm_lot_number',
        'status',
        'is_printed',
        'printed_at',
        'print_count',
        'scanned_at',
        'scanned_at_model_stage_id',
        'scanned_by',
        'is_blocked',
        'blocked_at',
        'blocked_by',
        'blocked_reason',
        'unblocked_at',
        'unblocked_by',
        'unblocked_reason',
    ];

    protected $casts = [
        'is_printed' => 'boolean',
        'is_blocked' => 'boolean',
        'printed_at' => 'datetime',
        'scanned_at' => 'datetime',
        'blocked_at' => 'datetime',
        'unblocked_at' => 'datetime',
    ];

    protected $appends = ['status_name'];

    public const STATUS_GENERATED = 1;

    public const STATUS_SCANNED = 2;

    protected static function booted(): void
    {
        static::addGlobalScope(new ArchiveCustomerLabelOnSoftDeleteScope);

        static::creating(function (self $label): void {
            if ((int) ($label->production_model_id ?? 0) > 0) {
                return;
            }

            if (! empty($label->production_planning_id)) {
                $label->production_model_id = ProductionPlanning::query()
                    ->where('id', (int) $label->production_planning_id)
                    ->value('production_model_id');

                return;
            }

            if (! empty($label->wip_label_id)) {
                $label->production_model_id = WipLabel::query()
                    ->where('id', (int) $label->wip_label_id)
                    ->value('production_model_id');
            }
        });
    }

    public static function statusList(): array
    {
        return [
            self::STATUS_GENERATED => 'Generated',
            self::STATUS_SCANNED => 'Scanned',
        ];
    }

    public function getStatusNameAttribute(): string
    {
        return self::statusList()[(int) $this->status] ?? 'Unknown';
    }

    /*
    |--------------------------------------------------------------------------
    | Relationships
    |--------------------------------------------------------------------------
    */

    public function wipLabel()
    {
        return $this->belongsTo(WipLabel::class, 'wip_label_id');
    }

    public function stationCheck()
    {
        return $this->belongsTo(WipLabelStageCheck::class, 'station_id');
    }

    public function printingMaster()
    {
        return $this->belongsTo(PrintingMaster::class, 'printing_master_id');
    }

    public function productionPlanning()
    {
        return $this->belongsTo(ProductionPlanning::class, 'production_planning_id');
    }

    public function productionModel()
    {
        return $this->belongsTo(ProductionModel::class, 'production_model_id');
    }

    // [Kiran-Designx | 2026-07-22] Needed to resolve stage name for excel-upload duplicate validation messages
    public function modelStage()
    {
        return $this->belongsTo(ModelStage::class, 'model_stage_id');
    }

    public function company()
    {
        return $this->belongsTo(Company::class, 'company_id');
    }

    public function quality()
    {
        return $this->hasOne(CustomerLabelQuality::class, 'customer_label_id');
    }

    public function blockedByUser()
    {
        return $this->belongsTo(User::class, 'blocked_by');
    }

    public function unblockedByUser()
    {
        return $this->belongsTo(User::class, 'unblocked_by');
    }
}
