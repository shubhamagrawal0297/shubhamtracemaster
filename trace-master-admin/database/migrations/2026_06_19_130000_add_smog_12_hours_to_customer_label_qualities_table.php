<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_label_qualities', function (Blueprint $table) {
            $table->enum('status_smog_12_hours', ['OK', 'NG', 'BYPASS'])->nullable()->after('status_smog_hours_at');
            $table->text('status_smog_12_hours_remarks')->nullable()->after('status_smog_12_hours');
            $table->foreignId('status_smog_12_hours_by')->nullable()->after('status_smog_12_hours_remarks')->constrained('users')->nullOnDelete();
            $table->timestamp('status_smog_12_hours_at')->nullable()->after('status_smog_12_hours_by');

            $table->index(
                ['production_planning_id', 'status_smog_12_hours'],
                'cl_qualities_planning_smog_12_idx'
            );
        });
    }

    public function down(): void
    {
        Schema::table('customer_label_qualities', function (Blueprint $table) {
            $table->dropIndex('cl_qualities_planning_smog_12_idx');
            $table->dropConstrainedForeignId('status_smog_12_hours_by');
            $table->dropColumn([
                'status_smog_12_hours',
                'status_smog_12_hours_remarks',
                'status_smog_12_hours_at',
            ]);
        });
    }
};
