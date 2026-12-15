<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_label_quality_uploads', function (Blueprint $table) {
            $table->dropUnique('cl_quality_uploads_planning_hash_unique');
        });
    }

    public function down(): void
    {
        Schema::table('customer_label_quality_uploads', function (Blueprint $table) {
            $table->unique(
                ['type', 'production_planning_id', 'excel_file_hash'],
                'cl_quality_uploads_planning_hash_unique'
            );
        });
    }
};
