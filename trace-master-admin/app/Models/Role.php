<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Role extends Model
{
    use SoftDeletes;
    protected $fillable = [
        'name',
        'display_name',
        'description',
        'status',
    ];

    public function users()
    {
        return $this->hasMany(User::class);
    }
}
