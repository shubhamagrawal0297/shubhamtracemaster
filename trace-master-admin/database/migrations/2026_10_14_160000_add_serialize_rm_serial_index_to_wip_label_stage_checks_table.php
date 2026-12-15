<?php

// ============================================================
// Author : Kiran-Designx
// Date : 2026-10-14
// Description : Index serialized RM part scans so uniqueness
// checks do not scan the full wip_label_stage_checks table.
// ============================================================

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasIndex('wip_label_stage_checks', 'wlsc_serialize_rm_serial_idx')) {
            return;
        }

        // Prefix length is required because actual_value is TEXT. 191 stays inside the InnoDB key limit.
        DB::statement(
            'ALTER TABLE `wip_label_stage_checks` ADD INDEX `wlsc_serialize_rm_serial_idx` (`check_type`, `part_id`, `alternate_part_id`, `actual_value`(191)), ALGORITHM=INPLACE, LOCK=NONE'
        );
    }

    public function down(): void
    {
        if (! Schema::hasIndex('wip_label_stage_checks', 'wlsc_serialize_rm_serial_idx')) {
            return;
        }

        DB::statement(
            'ALTER TABLE `wip_label_stage_checks` DROP INDEX `wlsc_serialize_rm_serial_idx`'
        );
    }
};
