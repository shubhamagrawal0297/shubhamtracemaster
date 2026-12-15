<?php

// ============================================================
// Author : Kiran-Designx
// Date : 2026-07-01
// Description : Stores individual serial numbers uploaded via
//               Excel for the excel_upload generation type.
//               Each row is consumed once during MQTT print to
//               create a customer_labels record.
// ============================================================

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_label_excel_serials', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('production_model_id');
            $table->unsignedBigInteger('model_stage_id');
            $table->unsignedBigInteger('upload_batch_id')
                ->comment('FK → customer_label_excel_uploads.id');

            $table->unsignedInteger('sno')
                ->comment('Row number from the Excel SNO column');
            $table->string('serial_no', 255)
                ->comment('SerialNo from Excel — becomes customer_label when consumed');
            $table->string('m_lot_number', 100)->nullable()
                ->comment('M LOT NUMBER from Excel — stored as-is, no validation');
            $table->string('sequence_serial_number', 64)->nullable()
                ->comment('Pre-assigned SSNO continuing from last customer_labels value');

            $table->boolean('is_consumed')->default(false)
                ->comment('True once this serial has been assigned to a customer_labels row');
            $table->unsignedBigInteger('consumed_customer_label_id')->nullable();
            $table->timestamp('consumed_at')->nullable();

            $table->timestamps();

            $table->unique(
                ['production_model_id', 'serial_no'],
                'cles_model_serial_unique'
            );
            $table->index(
                ['production_model_id', 'model_stage_id', 'is_consumed'],
                'cles_model_stage_consumed_idx'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_label_excel_serials');
    }
};
