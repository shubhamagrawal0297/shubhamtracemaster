<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const RESET_SERIAL_VALUES = [
        'none',
        'weekly',
        'monthly',
        'yearly',
        'never',
    ];

    public function up(): void
    {
        $this->normalizeExistingValues('printing_masters');
        $this->normalizeExistingValues('production_planning_trace_maps');

        $enum = "'" . implode("','", self::RESET_SERIAL_VALUES) . "'";

        DB::statement("ALTER TABLE printing_masters MODIFY reset_serial ENUM({$enum}) NULL");
        DB::statement("ALTER TABLE production_planning_trace_maps MODIFY reset_serial ENUM({$enum}) NULL");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE printing_masters MODIFY reset_serial VARCHAR(255) NULL');
        DB::statement('ALTER TABLE production_planning_trace_maps MODIFY reset_serial VARCHAR(255) NULL');
    }

    private function normalizeExistingValues(string $table): void
    {
        $allowed = self::RESET_SERIAL_VALUES;

        DB::table($table)
            ->whereNull('reset_serial')
            ->orWhere('reset_serial', '')
            ->update(['reset_serial' => 'none']);

        DB::table($table)
            ->whereNotNull('reset_serial')
            ->whereNotIn('reset_serial', $allowed)
            ->update(['reset_serial' => 'none']);

        DB::table($table)
            ->update([
                'reset_serial' => DB::raw('LOWER(TRIM(reset_serial))'),
            ]);
    }
};
