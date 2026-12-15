<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wip_label_unloads', function (Blueprint $table) {
            $table->boolean('from_smog_hours')
                ->default(false)
                ->after('status')
                ->comment('True when unload was created from Smog 6 Hours NG');
        });

        Schema::table('wip_label_unloads', function (Blueprint $table) {
            $table->bigInteger('model_stage_id')->nullable()->change();
        });

        $exists = DB::table('issue_types')
            ->where('name', 'Smog 6 Hours')
            ->whereNull('deleted_at')
            ->exists();

        if (! $exists) {
            DB::table('issue_types')->insert([
                'name' => 'Smog 6 Hours',
                'status' => 1,
                'created_by' => null,
                'updated_by' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('wip_label_unloads', function (Blueprint $table) {
            $table->dropColumn('from_smog_hours');
        });

        Schema::table('wip_label_unloads', function (Blueprint $table) {
            $table->bigInteger('model_stage_id')->nullable(false)->change();
        });

        DB::table('issue_types')
            ->where('name', 'Smog 6 Hours')
            ->delete();
    }
};
