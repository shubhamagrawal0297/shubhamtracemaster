<?php

// ============================================================
// Author : Kiran-Designx
// Date : 2026-08-07
// Description : Validates an admin/super-admin password for
// gated operator actions (e.g. label reprint on scan page).
// ============================================================

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Hash;
use InvalidArgumentException;

class AdminActionPasswordService
{
    /** @var list<string> */
    public const ALLOWED_TYPES = ['reprint'];

    /**
     * Verify password against the first company admin for the actor
     * (falls back to first super-admin when no company admin exists).
     *
     * @return array{authorized: bool, type: string, admin_user_id: int}
     *
     * @throws InvalidArgumentException when type is unsupported or password is invalid
     */
    // [Kiran-Designx | 2026-08-07] Single company-admin lookup — one Hash::check, no email from client
    public function validate(User $actor, string $password, string $type): array
    {
        $type = strtolower(trim($type));

        if (! in_array($type, self::ALLOWED_TYPES, true)) {
            throw new InvalidArgumentException('Unsupported admin action type.', 422);
        }

        $admin = $this->resolveCompanyAdmin($actor);

        if ($admin === null || ! Hash::check($password, $admin->password)) {
            throw new InvalidArgumentException('Invalid admin password for reprint.', 403);
        }

        // Type-specific authorization hooks (extend as new gated actions are added).
        match ($type) {
            'reprint' => null,
            default => throw new InvalidArgumentException('Unsupported admin action type.', 422),
        };

        return [
            'authorized' => true,
            'type' => $type,
            'admin_user_id' => (int) $admin->id,
        ];
    }

    /**
     * Prefer first active company admin (role_id=2); else first active super admin (role_id=1).
     */
    private function resolveCompanyAdmin(User $actor): ?User
    {
        $columns = ['id', 'password', 'role_id', 'company_id'];

        if ($actor->company_id !== null) {
            $companyAdmin = User::query()
                ->where('role_id', 2)
                ->where('status', 1)
                ->where('company_id', $actor->company_id)
                ->orderBy('id')
                ->first($columns);

            if ($companyAdmin !== null) {
                return $companyAdmin;
            }
        }

        return User::query()
            ->where('role_id', 1)
            ->where('status', 1)
            ->orderBy('id')
            ->first($columns);
    }
}
