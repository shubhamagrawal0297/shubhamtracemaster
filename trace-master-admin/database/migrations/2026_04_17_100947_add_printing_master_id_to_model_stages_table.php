<?php

use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // Printing master is stored on `model_stage_print_configs` only; this column is no longer added.
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // no-op — see 2026_05_02_100000_drop_printing_master_id_from_model_stages_table
    }
};
