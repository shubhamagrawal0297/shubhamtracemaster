<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_label_qualities', function (Blueprint $table) {
            if (! Schema::hasColumn('customer_label_qualities', 'wip_label_id')) {
                $table->foreignId('wip_label_id')
                    ->nullable()
                    ->after('customer_label_id')
                    ->constrained('wip_labels')
                    ->nullOnDelete();
                $table->index('wip_label_id', 'cl_qualities_wip_label_idx');
            }

            if (! Schema::hasColumn('customer_label_qualities', 'status_wip_journey')) {
                $table->enum('status_wip_journey', ['Completed'])
                    ->nullable()
                    ->after('sequence_serial_number')
                    ->comment('Set when linked WIP label has passed all required planning stages');
            }
        });
    }

    public function down(): void
    {
        Schema::table('customer_label_qualities', function (Blueprint $table) {
            if (Schema::hasColumn('customer_label_qualities', 'status_wip_journey')) {
                $table->dropColumn('status_wip_journey');
            }

            if (Schema::hasColumn('customer_label_qualities', 'wip_label_id')) {
                $table->dropForeign(['wip_label_id']);
                $table->dropIndex('cl_qualities_wip_label_idx');
                $table->dropColumn('wip_label_id');
            }
        });
    }
};
