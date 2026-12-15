<?php

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use App\Models\Role;

class RoleSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $roles = [
            [
                'name' => 'super_admin',
                'display_name' => 'Super Admin',
                'description' => 'Super Admin',
                'status' => 1,
            ],
            [
                'name' => 'admin',
                'display_name' => 'Admin',
                'description' => 'Administrator',
                'status' => 1,
            ],
            [
                'name' => 'user',
                'display_name' => 'Operator',
                'description' => 'Operator',
                'status' => 1,
            ],
        ];

        foreach ($roles as $role) {
            Role::create($role);
        }
    }
}
