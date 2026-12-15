<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE wip_labels MODIFY sequence_serial_number VARCHAR(64) NULL');
        DB::statement('ALTER TABLE customer_labels MODIFY sequence_serial_number VARCHAR(64) NULL');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE wip_labels MODIFY sequence_serial_number INT NULL');
        DB::statement('ALTER TABLE customer_labels MODIFY sequence_serial_number BIGINT UNSIGNED NULL');
    }
};
