<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('model_stage_print_configs', function (Blueprint $table) {
            if (! Schema::hasColumn('model_stage_print_configs', 'print_kind')) {
                $table->string('print_kind', 40)
                    ->default('new_label')
                    ->after('model_stage_id')
                    ->comment('new_label | previous_stage_label');
            }
            if (! Schema::hasColumn('model_stage_print_configs', 'source_model_stage_id')) {
                $table->foreignId('source_model_stage_id')
                    ->nullable()
                    ->after('printing_master_id')
                    ->constrained('model_stages')
                    ->nullOnDelete();
            }
            if (! Schema::hasColumn('model_stage_print_configs', 'source_printing_master_id')) {
                $table->foreignId('source_printing_master_id')
                    ->nullable()
                    ->after('source_model_stage_id')
                    ->constrained('printing_masters')
                    ->nullOnDelete();
            }
        });
    }

    public function down(): void
    {
        Schema::table('model_stage_print_configs', function (Blueprint $table) {
            if (Schema::hasColumn('model_stage_print_configs', 'source_printing_master_id')) {
                $table->dropForeign(['source_printing_master_id']);
            }
            if (Schema::hasColumn('model_stage_print_configs', 'source_model_stage_id')) {
                $table->dropForeign(['source_model_stage_id']);
            }
            if (Schema::hasColumn('model_stage_print_configs', 'print_kind')) {
                $table->dropColumn('print_kind');
            }
        });
    }
};
