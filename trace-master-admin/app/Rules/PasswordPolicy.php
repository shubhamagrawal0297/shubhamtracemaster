<?php
// ============================================================
// Author : Kiran-Designx
// Date : 2026-09-01
// Description : Shared password validation rules and messages
// for user create, update, and change-password flows.
// ============================================================

namespace App\Rules;

class PasswordPolicy
{
    /**
     * @return list<string>
     */
    public static function rules(bool $required = true): array
    {
        $rules = [
            'min:8',
            'regex:/[a-z]/',
            'regex:/[A-Z]/',
            'regex:/[0-9]/',
        ];

        array_unshift($rules, $required ? 'required' : 'nullable');

        return $rules;
    }

    /**
     * @return array<string, string>
     */
    public static function messages(): array
    {
        return [
            'password.min' => 'Password must be at least 8 characters.',
            'password.regex' => 'Password must include uppercase, lowercase, and a number.',
        ];
    }
}
