<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_labels', function (Blueprint $table) {
            $table->text('blocked_reason')->nullable()->after('blocked_by');
        });
    }

    public function down(): void
    {
        Schema::table('customer_labels', function (Blueprint $table) {
            $table->dropColumn('blocked_reason');
        });
    }
};
