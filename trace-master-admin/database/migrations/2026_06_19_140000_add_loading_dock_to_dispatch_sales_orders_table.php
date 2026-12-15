<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dispatch_sales_orders', function (Blueprint $table) {
            $table->unsignedTinyInteger('loading_dock')
                ->nullable()
                ->after('delivery_location')
                ->comment('Loading dock number (1-5)');
        });
    }

    public function down(): void
    {
        Schema::table('dispatch_sales_orders', function (Blueprint $table) {
            $table->dropColumn('loading_dock');
        });
    }
};
