<?php

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use App\Models\NomenclatureField;

class NomenclatureFieldSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $fields = [
            ['name' => 'Printing Category', 'code' => 'PC', 'column_key' => 'printing_category'],
            ['name' => 'Factory Code', 'code' => 'F', 'column_key' => 'factory_code'],
            ['name' => 'Location Code', 'code' => 'L', 'column_key' => 'location_code'],
            ['name' => 'Year', 'code' => 'Y', 'column_key' => 'year'],
            ['name' => 'Month', 'code' => 'M', 'column_key' => 'month'],
            ['name' => 'Week', 'code' => 'W', 'column_key' => 'week'],
            ['name' => 'Day', 'code' => 'D', 'column_key' => 'day'],
            ['name' => 'Special Character', 'code' => 'CH', 'column_key' => 'special_character'],
            ['name' => 'Name', 'code' => 'N', 'column_key' => 'name'],
            ['name' => 'Brand', 'code' => 'B', 'column_key' => 'brand'],
            ['name' => 'Model Code', 'code' => 'MC', 'column_key' => 'model_code'],
            ['name' => 'Model Code Rating', 'code' => 'MCR', 'column_key' => 'model_code_rating'],
            ['name' => 'Inverter Code', 'code' => 'INC', 'column_key' => 'inverter_code'],
            ['name' => 'AC Type Code', 'code' => 'DTC', 'column_key' => 'ac_type_code'],
            ['name' => 'Is Kit (KIT)', 'code' => 'KIT', 'column_key' => 'kit_number'],
            ['name' => 'WIP Prefix', 'code' => 'WIP', 'column_key' => 'wip_prefix'],
            ['name' => 'Line Code', 'code' => 'LC', 'column_key' => 'line_code'],
            ['name' => 'Serial Start Number', 'code' => 'SSNO', 'column_key' => 'serial_start_number'],
        ];

        foreach ($fields as $field) {
            $existingField = NomenclatureField::where('column_key', $field['column_key'])->first();
            if (!$existingField) {
                $field['status'] = 1;
                NomenclatureField::create($field);
            }
            else {
                $existingField->update($field);
            }
        }
    }
}
