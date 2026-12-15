<?php

// ============================================================
// Author : Kiran-Designx
// Date : 2026-07-01
// Description : Audit/batch table for Excel serial uploads.
//               One row per uploaded file; individual serials
//               are stored in customer_label_excel_serials.
// ============================================================

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_label_excel_uploads', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('production_model_id');
            $table->unsignedBigInteger('model_stage_id');
            $table->unsignedInteger('total_rows')->default(0);
            $table->string('excel_original_name')->nullable();
            $table->string('excel_stored_path')->nullable();
            $table->string('excel_file_hash', 64)->nullable();
            $table->unsignedBigInteger('uploaded_by');
            $table->timestamp('uploaded_at')->nullable();
            $table->timestamps();

            $table->index(['production_model_id', 'model_stage_id'], 'cleu_model_stage_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_label_excel_uploads');
    }
};
