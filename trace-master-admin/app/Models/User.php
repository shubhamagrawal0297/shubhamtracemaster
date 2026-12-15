<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Models\Company;
use App\Models\Role;
use App\Models\Line;
use App\Models\Stage;
use App\Models\Menu;
use App\Models\UserMenuPermission;
use App\Models\UserSubmenuTabPermission;

class User extends Authenticatable
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasFactory, Notifiable, HasApiTokens, SoftDeletes;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'profile_pic',
        'password',
        'role_id',
        'line_id',
        'stage_id',
        'status',
        'company_id',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'role'
    ];

    protected $appends = [
        'status_name',
        'role_name',
        'profile_pic_url',
    ];

    public function getStatusNameAttribute()
    {
        return match($this->status) {
            0 => 'In-active',
            1 => 'Active',
            default => 'Unknown',
        };
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    public function role()
    {
        return $this->belongsTo(Role::class);
    }

    public function company()
    {
        return $this->belongsTo(Company::class);
    }

    public function line()
    {
        return $this->belongsTo(Line::class, 'line_id');
    }

    public function stage()
    {
        return $this->belongsTo(Stage::class, 'stage_id');
    }

    public function getRoleNameAttribute()
    {
        return $this->role ? $this->role->display_name : null;
    }

    public function getProfilePicUrlAttribute()
    {
        //return $this->profile_pic ? 'storage/' . $this->profile_pic : null; // commented by Kiran-Designx | 2026-06-25
        return $this->profile_pic 
            ? config('app.url') . '/storage/' . $this->profile_pic 
            : null; // added by Kiran-Designx | 2026-06-25 to resolve profile picture URL issue
    }

    // [Kiran-Designx | 2026-06-25] Added for user-wise menu assignment — returns allowed menu keys for login response
    public function menuPermissions()
    {
        return $this->hasMany(UserMenuPermission::class);
    }

    // [Kiran-Designx | 2026-08-31] Sub-menu tab permissions (e.g. Quality OQC, ELT, …)
    public function submenuTabPermissions()
    {
        return $this->hasMany(UserSubmenuTabPermission::class);
    }

    /**
     * Returns the list of allowed menu keys for this user.
     * - role_id 1 (Super Admin) and 2 (Admin): returns null → frontend shows all menus.
     * - role_id 3 (Operator): returns array of assigned menu key strings (may be empty).
     */
    public function getAllowedMenuKeys(): ?array
    {
        if (in_array($this->role_id, [1, 2])) {
            return null;
        }

        if (!$this->relationLoaded('menuPermissions')) {
            $this->load('menuPermissions.menu');
        }

        return $this->menuPermissions
            ->map(fn($p) => $p->menu?->key)
            ->filter()
            ->values()
            ->toArray();
    }

    /**
     * Returns allowed sub-menu tabs grouped by parent menu key.
     * - Admins: null → frontend shows all tabs.
     * - Operator with parent menu but no tab rows: all tabs for that parent (backward compatible).
     */
    public function getAllowedSubmenuTabs(): ?array
    {
        if (in_array($this->role_id, [1, 2])) {
            return null;
        }

        $menuKeys = $this->getAllowedMenuKeys() ?? [];
        $submenuConfig = config('submenu_tabs', []);
        $result = [];

        if (!$this->relationLoaded('submenuTabPermissions')) {
            $this->load('submenuTabPermissions');
        }

        $storedByParent = $this->submenuTabPermissions
            ->groupBy('parent_menu_key')
            ->map(fn($rows) => $rows->pluck('tab_key')->values()->toArray());

        foreach ($submenuConfig as $parentKey => $allTabKeys) {
            if (! in_array($parentKey, $menuKeys, true)) {
                continue;
            }

            $stored = $storedByParent->get($parentKey);
            $result[$parentKey] = ! empty($stored)
                ? array_values(array_intersect($stored, $allTabKeys))
                : $allTabKeys;
        }

        return $result;
    }

}
