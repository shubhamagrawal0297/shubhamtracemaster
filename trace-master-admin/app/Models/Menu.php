<?php
// ============================================================
// Author : Kiran-Designx
// Date : 2026-06-25
// Description : Eloquent model for the menus master table —
// represents a single sidebar navigation menu item.
// ============================================================

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Menu extends Model
{
    protected $fillable = [
        'key',
        'label',
        'path',
        'sort_order',
        'status',
    ];

    public function userPermissions()
    {
        return $this->hasMany(UserMenuPermission::class);
    }
}
