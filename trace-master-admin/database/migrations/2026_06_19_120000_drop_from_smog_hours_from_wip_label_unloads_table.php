<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('wip_label_unloads', 'from_smog_hours')) {
            Schema::table('wip_label_unloads', function (Blueprint $table) {
                $table->dropColumn('from_smog_hours');
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasColumn('wip_label_unloads', 'from_smog_hours')) {
            Schema::table('wip_label_unloads', function (Blueprint $table) {
                $table->boolean('from_smog_hours')
                    ->default(false)
                    ->after('status')
                    ->comment('True when unload was created from Smog 6 Hours NG');
            });
        }
    }
};
