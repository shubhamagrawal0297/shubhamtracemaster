<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_labels', function (Blueprint $table) {
            $table->string('deleted_customer_label')->nullable()->after('customer_label');
            $table->unsignedBigInteger('deleted_station_id')->nullable()->after('station_id');
        });

        DB::table('customer_labels')
            ->whereNotNull('deleted_at')
            ->update([
                'deleted_customer_label' => DB::raw('COALESCE(deleted_customer_label, customer_label)'),
                'customer_label' => null,
                'deleted_station_id' => DB::raw('COALESCE(deleted_station_id, station_id)'),
                'station_id' => null,
            ]);

        $duplicateLabels = DB::table('customer_labels')
            ->select('customer_label')
            ->whereNull('deleted_at')
            ->whereNotNull('customer_label')
            ->groupBy('customer_label')
            ->havingRaw('COUNT(*) > 1')
            ->pluck('customer_label');

        if ($duplicateLabels->isNotEmpty()) {
            throw new RuntimeException(
                'Cannot add UNIQUE(customer_label): duplicate active customer_labels exist: '
                . $duplicateLabels->implode(', ')
            );
        }

        $duplicateStations = DB::table('customer_labels')
            ->select('station_id')
            ->whereNull('deleted_at')
            ->whereNotNull('station_id')
            ->groupBy('station_id')
            ->havingRaw('COUNT(*) > 1')
            ->pluck('station_id');

        if ($duplicateStations->isNotEmpty()) {
            throw new RuntimeException(
                'Cannot add UNIQUE(station_id): duplicate active station_id values exist: '
                . $duplicateStations->implode(', ')
            );
        }

        if (Schema::hasIndex('customer_labels', 'customer_labels_label_unique')) {
            Schema::table('customer_labels', function (Blueprint $table) {
                $table->dropUnique('customer_labels_label_unique');
            });
        }

        if (Schema::hasIndex('customer_labels', 'customer_labels_station_unique')) {
            Schema::table('customer_labels', function (Blueprint $table) {
                $table->dropUnique('customer_labels_station_unique');
            });
        }

        DB::statement('ALTER TABLE customer_labels MODIFY customer_label VARCHAR(255) NULL');
        DB::statement('ALTER TABLE customer_labels MODIFY station_id BIGINT UNSIGNED NULL');

        if (! Schema::hasIndex('customer_labels', 'uq_customer_labels_customer_label')) {
            Schema::table('customer_labels', function (Blueprint $table) {
                $table->unique('customer_label', 'uq_customer_labels_customer_label');
            });
        }

        if (! Schema::hasIndex('customer_labels', 'uq_customer_labels_station_id')) {
            Schema::table('customer_labels', function (Blueprint $table) {
                $table->unique('station_id', 'uq_customer_labels_station_id');
            });
        }
    }

    public function down(): void
    {
        DB::table('customer_labels')
            ->whereNotNull('deleted_at')
            ->update([
                'customer_label' => DB::raw('COALESCE(customer_label, deleted_customer_label)'),
                'station_id' => DB::raw('COALESCE(station_id, deleted_station_id)'),
            ]);

        if (Schema::hasIndex('customer_labels', 'uq_customer_labels_station_id')) {
            Schema::table('customer_labels', function (Blueprint $table) {
                $table->dropUnique('uq_customer_labels_station_id');
            });
        }

        if (Schema::hasIndex('customer_labels', 'uq_customer_labels_customer_label')) {
            Schema::table('customer_labels', function (Blueprint $table) {
                $table->dropUnique('uq_customer_labels_customer_label');
            });
        }

        DB::statement('ALTER TABLE customer_labels MODIFY customer_label VARCHAR(255) NOT NULL');
        DB::statement('ALTER TABLE customer_labels MODIFY station_id BIGINT UNSIGNED NOT NULL');

        Schema::table('customer_labels', function (Blueprint $table) {
            $table->unique(['customer_label', 'deleted_at'], 'customer_labels_label_unique');
            $table->unique(['station_id', 'deleted_at'], 'customer_labels_station_unique');
            $table->dropColumn(['deleted_customer_label', 'deleted_station_id']);
        });
    }
};
