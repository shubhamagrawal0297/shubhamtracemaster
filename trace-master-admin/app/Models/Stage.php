<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Scopes\CompanyScope;

class Stage extends Model
{
    use SoftDeletes;
    protected $fillable = [
        'name',
        'stage_code',
        'description',
        'label_option',
        'company_id',
        'status',
        'dependency_type',
        'validation_type',
        'printing_category_id',
    ];

    protected $appends = [
        'dependency_type_name',
        'validation_type_name',
        'status_name'
    ];

    public function getStatusNameAttribute()
    {
        return match($this->status) {
            0 => 'In-active',
            1 => 'Active',
            default => 'Unknown',
        };
    }

    //Validation Type and Depency Type are stored as string in database but we need to return as object
    public static function dependencyTypes()
    {
        $data = [
            ['id' => 'no_dependency', 'name' => 'No Dependency'],
            ['id' => 'previous_stage', 'name' => 'Previous Stage'],
            ['id' => 'all_stages', 'name' => 'All Stages'],
        ];
        return $data;
    }
    public static function validationTypes()
    {
        $data = [
            ['id' => 'manual', 'name' => 'Manual'],
            ['id' => 'mqtt', 'name' => 'MQTT'],
            ['id' => 'external_validation', 'name' => 'External Validation'],
        ];
        return $data;
    }
    public static function findById($list, $id)
    {
        foreach ($list as $item) {
            if ($item['id'] === $id) {
                return $item;
            }
        }
        return null;
    }
    public function getDependencyTypeNameAttribute()
    {
        $item = self::findById(
            self::dependencyTypes(),
            $this->dependency_type
        );

        return $item['name'] ?? null;
    }
    public function getValidationTypeNameAttribute()
    {
        $item = self::findById(
            self::validationTypes(),
            $this->validation_type
        );

        return $item['name'] ?? null;
    }
    //End Validation Type and Depency Type

    public function printingCategory(){
        return $this->belongsTo(PrintingCategory::class, 'printing_category_id');
    }

    public function printingTypes(){
        return $this->hasMany(PrintingMaster::class, 'printing_category_id', 'printing_category_id');
    }

    // apply company scope to all queries company_id = Login user company_id
    protected static function booted()
    {
        static::addGlobalScope(new CompanyScope);
    }

    public function getLabelOptionAttribute($value)
    {
        return ucfirst($value);
    }
}
