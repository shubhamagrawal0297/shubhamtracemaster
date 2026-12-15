<?php
// ============================================================
// Author : Kiran-Designx
// Date : 2026-08-31
// Description : Eloquent model for user_submenu_tab_permissions —
// links an Operator user to allowed sub-tabs under a parent menu.
// ============================================================

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class UserSubmenuTabPermission extends Model
{
    protected $fillable = [
        'user_id',
        'parent_menu_key',
        'tab_key',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
