<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('wip_labels', function (Blueprint $table) {
            $table->unsignedBigInteger('company_id')->nullable()->after('production_planning_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('wip_labels', function (Blueprint $table) {
            $table->dropColumn('company_id');
        });
    }
};
