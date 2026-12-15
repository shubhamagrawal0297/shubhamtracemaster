<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('printing_masters', function (Blueprint $table) {
            if (! Schema::hasColumn('printing_masters', 'nomenclature_config_json')) {
                $table->json('nomenclature_config_json')
                    ->nullable()
                    ->after('nomenclature');
            }
        });
    }

    public function down(): void
    {
        Schema::table('printing_masters', function (Blueprint $table) {
            if (Schema::hasColumn('printing_masters', 'nomenclature_config_json')) {
                $table->dropColumn('nomenclature_config_json');
            }
        });
    }
};
