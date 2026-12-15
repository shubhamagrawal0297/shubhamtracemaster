<?php

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use App\Models\Company;

class CompanySeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        Company::firstOrCreate(
            ['company_email' => 'info@tracemaster.com'],
            [
                'name' => 'Trace Master Demo Company',
                'status' => 1
            ]
        );
    }
}
