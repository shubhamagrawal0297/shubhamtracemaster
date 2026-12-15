<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_labels', function (Blueprint $table) {
            $table->boolean('is_blocked')
                ->default(false)
                ->after('scanned_by');
            $table->timestamp('blocked_at')->nullable()->after('is_blocked');
            $table->foreignId('blocked_by')
                ->nullable()
                ->after('blocked_at')
                ->constrained('users')
                ->nullOnDelete();

            $table->index('is_blocked', 'customer_labels_is_blocked_idx');
        });
    }

    public function down(): void
    {
        Schema::table('customer_labels', function (Blueprint $table) {
            $table->dropIndex('customer_labels_is_blocked_idx');
            $table->dropConstrainedForeignId('blocked_by');
            $table->dropColumn(['is_blocked', 'blocked_at']);
        });
    }
};
