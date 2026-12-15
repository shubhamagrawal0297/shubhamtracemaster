<?php
// ============================================================
// Author : Kiran-Designx
// Date : 2026-08-31
// Description : Handles user-wise menu permission management —
// list all menus, fetch user's current menu keys, and save/replace
// a user's menu assignments (Operator role only).
// ============================================================

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Menu;
use App\Models\User;
use App\Models\UserMenuPermission;
use App\Models\UserSubmenuTabPermission;
use App\Helpers\ApiResponse;
use Illuminate\Support\Facades\Validator;

class MenuPermissionController extends Controller
{
    /**
     * GET /api/v1/menus
     * Returns all active menu items (for building the assignment checklist in admin UI).
     */
    public function index()
    {
        $menus = Menu::where('status', 1)
            ->orderBy('sort_order')
            ->get(['id', 'key', 'label', 'path', 'sort_order']);

        return ApiResponse::success($menus, "Menus fetched successfully");
    }

    /**
     * GET /api/v1/user/{id}/menu-permissions
     * Returns menu keys and sub-menu tab keys currently assigned to the user.
     */
    public function getUserMenuPermissions($id)
    {
        $user = User::findOrFail($id);

        if ($user->role_id != 3) {
            return ApiResponse::success([
                'menu_keys'    => [],
                'submenu_tabs' => (object) [],
            ], "Admin users have unrestricted access to all menus");
        }

        $menuKeys = UserMenuPermission::where('user_id', $id)
            ->with('menu:id,key')
            ->get()
            ->pluck('menu.key')
            ->filter()
            ->values()
            ->toArray();

        $submenuTabs = $this->resolveSubmenuTabsForUser($user, $menuKeys);

        return ApiResponse::success([
            'menu_keys'    => $menuKeys,
            'submenu_tabs' => $submenuTabs,
        ], "Menu permissions fetched successfully");
    }

    /**
     * POST /api/v1/user/{id}/menu-permissions
     * Replaces all menu and sub-menu tab assignments for the given user.
     */
    public function saveUserMenuPermissions(Request $request, $id)
    {
        $submenuConfig = config('submenu_tabs', []);
        $allTabKeys = collect($submenuConfig)->flatten()->unique()->values()->all();

        $validator = Validator::make($request->all(), [
            'menu_keys'                 => 'required|array',
            'menu_keys.*'               => 'string|exists:menus,key',
            'submenu_tabs'              => 'nullable|array',
            'submenu_tabs.*'            => 'nullable|array',
            'submenu_tabs.*.*'          => 'string|in:' . implode(',', $allTabKeys),
        ]);

        if ($validator->fails()) {
            return ApiResponse::error($validator->errors()->first(), 422, $validator->errors());
        }

        $user = User::findOrFail($id);

        if ($user->role_id != 3) {
            return ApiResponse::error("Menu permissions can only be assigned to Operator (role_id=3) users", 422);
        }

        $menuKeys = $request->menu_keys;
        $submenuTabsInput = $request->input('submenu_tabs', []);

        $menuIds = Menu::whereIn('key', $menuKeys)
            ->where('status', 1)
            ->pluck('id')
            ->toArray();

        UserMenuPermission::where('user_id', $id)->delete();
        UserSubmenuTabPermission::where('user_id', $id)->delete();

        $menuRows = array_map(fn($menuId) => [
            'user_id'    => $id,
            'menu_id'    => $menuId,
            'created_at' => now(),
            'updated_at' => now(),
        ], $menuIds);

        if (! empty($menuRows)) {
            UserMenuPermission::insert($menuRows);
        }

        $tabRows = [];
        foreach ($submenuConfig as $parentKey => $defaultTabKeys) {
            if (! in_array($parentKey, $menuKeys, true)) {
                continue;
            }

            $tabKeys = $submenuTabsInput[$parentKey] ?? $defaultTabKeys;
            $tabKeys = array_values(array_intersect($tabKeys, $defaultTabKeys));

            if (empty($tabKeys)) {
                $tabKeys = $defaultTabKeys;
            }

            foreach ($tabKeys as $tabKey) {
                $tabRows[] = [
                    'user_id'          => $id,
                    'parent_menu_key'  => $parentKey,
                    'tab_key'          => $tabKey,
                    'created_at'       => now(),
                    'updated_at'       => now(),
                ];
            }
        }

        if (! empty($tabRows)) {
            UserSubmenuTabPermission::insert($tabRows);
        }

        return ApiResponse::success([], "Menu permissions saved successfully");
    }

    /**
     * Build submenu_tabs payload for admin UI — defaults to all tabs when none stored.
     */
    private function resolveSubmenuTabsForUser(User $user, array $menuKeys): array
    {
        $submenuConfig = config('submenu_tabs', []);
        $storedByParent = UserSubmenuTabPermission::where('user_id', $user->id)
            ->get()
            ->groupBy('parent_menu_key')
            ->map(fn($rows) => $rows->pluck('tab_key')->values()->toArray());

        $result = [];

        foreach ($submenuConfig as $parentKey => $allTabKeys) {
            if (! in_array($parentKey, $menuKeys, true)) {
                continue;
            }

            $stored = $storedByParent->get($parentKey, []);
            $result[$parentKey] = ! empty($stored)
                ? array_values(array_intersect($stored, $allTabKeys))
                : $allTabKeys;
        }

        return $result;
    }
}
