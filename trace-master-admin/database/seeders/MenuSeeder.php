<?php
// ============================================================
// Author : Kiran-Designx
// Date : 2026-06-25
// Description : Seeds the menus master table with all 16 sidebar
// navigation items. Keys must match the 'key' field in AppSidebar.jsx.
// ============================================================

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\Menu;

class MenuSeeder extends Seeder
{
    public function run(): void
    {
        $menus = [
            ['key' => 'dashboard',             'label' => 'Dashboard',             'path' => '/',                          'sort_order' => 1],
            ['key' => 'users',                 'label' => 'Users',                 'path' => '/users',                     'sort_order' => 2],
            ['key' => 'brands',                'label' => 'Brands',                'path' => '/brands',                    'sort_order' => 3],
            ['key' => 'lines',                 'label' => 'Lines',                 'path' => '/lines',                     'sort_order' => 4],
            ['key' => 'printing_category',     'label' => 'Printing Category',     'path' => '/printing-category',         'sort_order' => 5],
            ['key' => 'parts',                 'label' => 'Parts',                 'path' => '/parts',                     'sort_order' => 6],
            ['key' => 'stages',                'label' => 'Stages',                'path' => '/stage-maker',               'sort_order' => 7],
            ['key' => 'models',                'label' => 'Models',                'path' => '/models_list',               'sort_order' => 8],
            ['key' => 'production_planning',   'label' => 'Production Planning',   'path' => '/production-planning',       'sort_order' => 9],
            ['key' => 'daily_production_logs', 'label' => 'Daily Production Logs', 'path' => '/traceability-reports',      'sort_order' => 10],
            ['key' => 'serial_no_report',      'label' => 'Serial No Report',      'path' => '/serial-no-report',          'sort_order' => 11],
            ['key' => 'issue_types',           'label' => 'Issue Types',           'path' => '/issue-types',               'sort_order' => 12],
            ['key' => 'repair_rework',         'label' => 'Repair/Rework',         'path' => '/repair-rework',             'sort_order' => 13],
            ['key' => 'quality',               'label' => 'Quality',               'path' => '/quality-oqc',               'sort_order' => 14],
            ['key' => 'quality_reports',       'label' => 'Quality Reports',       'path' => '/quality-reports/oqc', 'sort_order' => 15],
            ['key' => 'dispatch_orders',       'label' => 'Dispatch Orders',       'path' => '/dispatch-orders',           'sort_order' => 16],
            ['key' => 'profile',               'label' => 'Profile',               'path' => '/profile',                   'sort_order' => 17],
        ];

        foreach ($menus as $menu) {
            Menu::updateOrCreate(
                ['key' => $menu['key']],
                array_merge($menu, ['status' => 1])
            );
        }
    }
}
