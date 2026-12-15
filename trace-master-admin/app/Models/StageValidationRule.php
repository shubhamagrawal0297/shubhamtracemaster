<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Models\ModelStage;

class StageValidationRule extends Model
{
    protected $fillable = [
        'model_stage_id',
        'parameter_key',
        'rule_operator',
        'rule_value',
        'rule_min_value',
        'rule_max_value',
    ];

    public static function validationOperators()
    {
        return [
            '==' => 'Equal',
            '!=' => 'Not Equal',
            '>' => 'Greater Than',
            '<' => 'Less Than',
            '>=' => 'Greater Than or Equal To',
            '<=' => 'Less Than or Equal To',
            'between' => 'Between'
        ];
    }

    public function modelStage()
    {
        return $this->belongsTo(ModelStage::class);
    }
}
