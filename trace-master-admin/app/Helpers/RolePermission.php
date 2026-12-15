<?php

namespace App\Helpers;

use Illuminate\Http\JsonResponse;

class RolePermission
{
    public const SUPER_ADMIN_ROLE_ID = 1;

    public const ADMIN_ROLE_ID = 2;

    public const USER_ROLE_ID = 3;

    /**
     * Role IDs allowed to delete master data (from config/role_permissions.php).
     *
     * @return int[]
     */
    public static function deleteAllowedRoleIds(): array
    {
        $ids = config('role_permissions.delete_role_ids', [self::SUPER_ADMIN_ROLE_ID]);

        return array_values(array_unique(array_map('intval', (array) $ids)));
    }

    public static function canDelete(?object $user): bool
    {
        if (! $user) {
            return false;
        }

        return in_array((int) $user->role_id, self::deleteAllowedRoleIds(), true);
    }

    public static function deleteForbiddenResponse(): JsonResponse
    {
        return ApiResponse::error(
            'You do not have permission to delete records',
            403
        );
    }
}
