<?php
// ============================================================
// Author : Kiran-Designx
// Date : 2026-09-01
// Description : Email uniqueness among active (non-deleted) users
// only — allows reusing email after soft delete.
// ============================================================

namespace App\Rules;

use Illuminate\Validation\Rule;

class ActiveUserEmail
{
    public static function rule(?int $ignoreUserId = null): \Illuminate\Validation\Rules\Unique
    {
        $rule = Rule::unique('users', 'email')->whereNull('deleted_at');

        if ($ignoreUserId !== null) {
            $rule->ignore($ignoreUserId);
        }

        return $rule;
    }
}
