<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Models\Brand;
use App\Models\PrintingCategory;
use App\Scopes\CompanyScope;
use Illuminate\Support\Collection;

class PrintingMaster extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'company_id',
        'printing_category_id',
        'brand_id',
        'name',
        'factory_code',
        'location_code',
        'year',
        'year_alphabet',
        'month',
        'month_alphabet',
        'week',
        'week_alphabet',
        'day',
        'serial_limit',
        'reset_serial',
        'special_character',
        'nomenclature',
        'nomenclature_config_json',
        'status'
    ];

    protected $casts = [
        'nomenclature_config_json' => 'array',
    ];

    protected $appends = ['status_name'];

    public function getStatusNameAttribute()
    {
        return $this->status == 1 ? 'Active' : 'In-Active';
    }

    public function printingCategory()
    {
        return $this->belongsTo(PrintingCategory::class);
    }

    public function brand()
    {
        return $this->belongsTo(Brand::class);
    }

    public function nomenclatureRule()
    {
        return $this->hasOne(PrintingMasterNomenclatureRule::class, 'printing_master_id');
    }

    /**
     * Names keyed by printing_master id (respects {@see CompanyScope}).
     *
     * @param  iterable<int|string|null>  $printingMasterIds
     * @return Collection<int, string|null>
     */
    public static function namesKeyedById(iterable $printingMasterIds): Collection
    {
        $unique = [];
        foreach ($printingMasterIds as $id) {
            $id = (int) $id;
            if ($id > 0) {
                $unique[$id] = true;
            }
        }
        $idList = array_keys($unique);
        if ($idList === []) {
            return collect();
        }

        return static::query()->whereIn('id', $idList)->pluck('name', 'id');
    }

    // apply company scope to all queries company_id = Login user company_id
    protected static function booted()
    {
        static::addGlobalScope(new CompanyScope);
    }
}