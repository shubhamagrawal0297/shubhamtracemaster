<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('wip_label_stage_checks', 'source_model_stage_id')) {
            Schema::table('wip_label_stage_checks', function (Blueprint $table) {
                $table->foreignId('source_model_stage_id')
                    ->nullable()
                    ->after('printing_master_id')
                    ->constrained('model_stages')
                    ->nullOnDelete();
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasColumn('wip_label_stage_checks', 'source_model_stage_id')) {
            Schema::table('wip_label_stage_checks', function (Blueprint $table) {
                $table->dropForeign(['source_model_stage_id']);
            });
        }
    }
};
