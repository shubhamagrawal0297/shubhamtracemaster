<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_labels', function (Blueprint $table) {
            if (! Schema::hasColumn('customer_labels', 'sequence_serial_number')) {
                $table->unsignedBigInteger('sequence_serial_number')
                    ->nullable()
                    ->after('customer_label')
                    ->comment('Numeric SSNO serial portion extracted from customer_label');
            }
        });

        Schema::table('customer_labels', function (Blueprint $table) {
            if (
                Schema::hasColumn('customer_labels', 'sequence_serial_number')
                && ! Schema::hasIndex('customer_labels', 'customer_labels_planning_ssno_idx')
            ) {
                $table->index(
                    ['production_planning_id', 'sequence_serial_number'],
                    'customer_labels_planning_ssno_idx'
                );
            }
        });
    }

    public function down(): void
    {
        Schema::table('customer_labels', function (Blueprint $table) {
            if (Schema::hasIndex('customer_labels', 'customer_labels_planning_ssno_idx')) {
                $table->dropIndex('customer_labels_planning_ssno_idx');
            }

            if (Schema::hasColumn('customer_labels', 'sequence_serial_number')) {
                $table->dropColumn('sequence_serial_number');
            }
        });
    }
};
