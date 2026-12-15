<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_labels', function (Blueprint $table) {
            $table->timestamp('unblocked_at')->nullable()->after('blocked_reason');
            $table->foreignId('unblocked_by')
                ->nullable()
                ->after('unblocked_at')
                ->constrained('users')
                ->nullOnDelete();
            $table->text('unblocked_reason')->nullable()->after('unblocked_by');
        });
    }

    public function down(): void
    {
        Schema::table('customer_labels', function (Blueprint $table) {
            $table->dropConstrainedForeignId('unblocked_by');
            $table->dropColumn(['unblocked_at', 'unblocked_reason']);
        });
    }
};
