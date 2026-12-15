<?php
// ============================================================
// Author : Kiran-Designx
// Date : 2026-06-25
// Description : Eloquent model for the user_menu_permissions pivot
// table — links an Operator user to their allowed menu items.
// ============================================================

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class UserMenuPermission extends Model
{
    protected $fillable = [
        'user_id',
        'menu_id',
    ];

    public function menu()
    {
        return $this->belongsTo(Menu::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
