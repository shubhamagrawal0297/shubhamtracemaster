<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Models\Line;
use App\Models\User;

class UserLineMapping extends Model
{
    use SoftDeletes;

    protected $table = 'user_line_mappings';

    protected $fillable = [
        'user_id',
        'line_id',
    ];

    public function line()
    {
        return $this->belongsTo(Line::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
