<?php

namespace App\Models;

use App\Models\Concerns\ArchivesWipCodeOnSoftDelete;
use App\Models\Scopes\ArchiveWipCodeOnSoftDeleteScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Models\Company;
use App\Models\CustomerLabel;
use App\Models\PrintingMaster;
use App\Models\ProductionModel;
use App\Models\ProductionPlanning;
use App\Models\WipLabelStageHistory;
use App\Models\WipLabelScanLog;
use App\Models\WipLabelStageCheck;
use Illuminate\Database\Eloquent\Builder;

class WipLabel extends Model
{
    use ArchivesWipCodeOnSoftDelete, SoftDeletes {
        ArchivesWipCodeOnSoftDelete::runSoftDelete insteadof SoftDeletes;
    }

    protected $table = 'wip_labels';

    protected $fillable = [
        'company_id',
        'production_planning_id',
        'production_model_id',
        'printing_master_id',
        'model_stage_id',
        'stage_id',
        'wip_code',
        'deleted_wip_code',
        'sequence_no',
        'sequence_serial_number',
        'quantity',
        'status',
        'is_printed',
        'is_unloaded',
        'printed_at',
        'unloaded_at',
        'print_count',
    ];

    protected $casts = [
        'is_printed' => 'boolean',
        'is_unloaded' => 'boolean',
        'printed_at' => 'datetime',
        'unloaded_at' => 'datetime',
    ];

    protected $appends = ['status_name'];

    protected static function booted(): void
    {
        static::addGlobalScope(new ArchiveWipCodeOnSoftDeleteScope);

        static::creating(function (self $label): void {
            if ((int) ($label->production_model_id ?? 0) > 0 || empty($label->production_planning_id)) {
                return;
            }

            $label->production_model_id = ProductionPlanning::query()
                ->where('id', (int) $label->production_planning_id)
                ->value('production_model_id');
        });
    }

    public function scopeForProductionModel(Builder $query, int $productionModelId): Builder
    {
        return $query->where(function (Builder $scoped) use ($productionModelId): void {
            $scoped->where('production_model_id', $productionModelId)
                ->orWhere(function (Builder $legacy) use ($productionModelId): void {
                    $legacy->whereNull('production_model_id')
                        ->whereHas('production_planning', function (Builder $planning) use ($productionModelId): void {
                            $planning->where('production_model_id', $productionModelId);
                        });
                });
        });
    }

    /*
    |--------------------------------------------------------------------------
    | Relationships
    |--------------------------------------------------------------------------
    */

    public function production_planning()
    {
        return $this->belongsTo(ProductionPlanning::class);
    }

    public function productionModel()
    {
        return $this->belongsTo(ProductionModel::class, 'production_model_id');
    }

    public function printingMaster()
    {
        return $this->belongsTo(PrintingMaster::class, 'printing_master_id');
    }

    public function company()
    {
        return $this->belongsTo(Company::class);
    }

    public function stageHistories()
    {
        return $this->hasMany(WipLabelStageHistory::class, 'wip_label_id');
    }

    public function scanLogs()
    {
        return $this->hasMany(WipLabelScanLog::class, 'wip_label_id');
    }

    public function stageChecks()
    {
        return $this->hasMany(WipLabelStageCheck::class, 'wip_label_id');
    }

    public function customerLabels()
    {
        return $this->hasMany(CustomerLabel::class, 'wip_label_id');
    }

    /*
    |--------------------------------------------------------------------------
    | Status Helper
    |--------------------------------------------------------------------------
    */

    public static function statusList()
    {
        return [
            1 => 'Active',
            2 => 'Used',
            3 => 'Cancelled',
        ];
    }

    public function getStatusNameAttribute()
    {
        $list = self::statusList();
        return $list[$this->status] ?? 'Unknown';
    }
}