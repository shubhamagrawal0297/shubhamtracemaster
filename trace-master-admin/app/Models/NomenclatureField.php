<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class NomenclatureField extends Model
{
    use SoftDeletes;
    protected $fillable = [
        'name',
        'code',
        'column_key',
        'status',
    ];
}
