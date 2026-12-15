<?php

use App\Helpers\RolePermission;

return [

    /*
    |--------------------------------------------------------------------------
    | Roles allowed to delete master data
    |--------------------------------------------------------------------------
    |
    | Role IDs that may call delete APIs (see routes/api.php → can_delete middleware).
    | 1 = Super Admin, 2 = Admin, 3 = User (operator)
    |
    | To allow admins to delete: add RolePermission::ADMIN_ROLE_ID to the array.
    |
    */
    'delete_role_ids' => [
        RolePermission::SUPER_ADMIN_ROLE_ID,
        // RolePermission::ADMIN_ROLE_ID,
    ],

];
