<?php

// ============================================================
// Author : Kiran-Designx
// Date : 2026-09-16
// Description : Eloquent model for append-only user auth audit rows.
// ============================================================

namespace App\Models;

use App\Scopes\CompanyScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UserLoginLog extends Model
{
    public const UPDATED_AT = null;

    public const EVENT_LOGIN_SUCCESS = 'login_success';

    public const EVENT_LOGIN_FAILED = 'login_failed';

    public const EVENT_LOGOUT = 'logout';

    public const EVENT_PASSWORD_CHANGED = 'password_changed';

    public const FAILURE_INVALID_CREDENTIALS = 'invalid_credentials';

    public const FAILURE_ACCOUNT_INACTIVE = 'account_inactive';

    protected $table = 'user_login_logs';

    protected $fillable = [
        'company_id',
        'user_id',
        'email_attempted',
        'event_type',
        'ip_address',
        'user_agent',
        'failure_reason',
        'created_at',
    ];

    protected $casts = [
        'company_id' => 'integer',
        'user_id' => 'integer',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    protected static function booted(): void
    {
        static::addGlobalScope(new CompanyScope);
    }
}
