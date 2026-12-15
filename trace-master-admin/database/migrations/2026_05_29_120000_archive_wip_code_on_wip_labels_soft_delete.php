<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wip_labels', function (Blueprint $table) {
            $table->string('deleted_wip_code')->nullable()->after('wip_code');
        });

        DB::table('wip_labels')
            ->whereNotNull('deleted_at')
            ->whereNotNull('wip_code')
            ->update([
                'deleted_wip_code' => DB::raw('wip_code'),
                'wip_code' => null,
            ]);

        $duplicateCodes = DB::table('wip_labels')
            ->select('wip_code')
            ->whereNull('deleted_at')
            ->whereNotNull('wip_code')
            ->groupBy('wip_code')
            ->havingRaw('COUNT(*) > 1')
            ->pluck('wip_code');

        if ($duplicateCodes->isNotEmpty()) {
            throw new RuntimeException(
                'Cannot add UNIQUE(wip_code): duplicate active wip_codes exist: '
                . $duplicateCodes->implode(', ')
            );
        }

        if (Schema::hasIndex('wip_labels', 'uq_wip_labels_wip_code_deleted_at')) {
            Schema::table('wip_labels', function (Blueprint $table) {
                $table->dropUnique('uq_wip_labels_wip_code_deleted_at');
            });
        } elseif (Schema::hasIndex('wip_labels', 'wip_labels_wip_code_deleted_at_unique')) {
            Schema::table('wip_labels', function (Blueprint $table) {
                $table->dropUnique(['wip_code', 'deleted_at']);
            });
        }

        DB::statement('ALTER TABLE wip_labels MODIFY wip_code VARCHAR(255) NULL');

        if (! Schema::hasIndex('wip_labels', 'uq_wip_labels_wip_code')) {
            Schema::table('wip_labels', function (Blueprint $table) {
                $table->unique('wip_code', 'uq_wip_labels_wip_code');
            });
        }
    }

    public function down(): void
    {
        DB::table('wip_labels')
            ->whereNotNull('deleted_at')
            ->whereNull('wip_code')
            ->whereNotNull('deleted_wip_code')
            ->update([
                'wip_code' => DB::raw('deleted_wip_code'),
            ]);

        if (Schema::hasIndex('wip_labels', 'uq_wip_labels_wip_code')) {
            Schema::table('wip_labels', function (Blueprint $table) {
                $table->dropUnique('uq_wip_labels_wip_code');
            });
        }

        DB::statement('ALTER TABLE wip_labels MODIFY wip_code VARCHAR(255) NOT NULL');

        Schema::table('wip_labels', function (Blueprint $table) {
            $table->unique(['wip_code', 'deleted_at'], 'uq_wip_labels_wip_code_deleted_at');
            $table->dropColumn('deleted_wip_code');
        });
    }
};
