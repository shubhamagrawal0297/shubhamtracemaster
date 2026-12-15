<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_label_quality_uploads', function (Blueprint $table) {
            $table->id();
            $table->enum('type', ['oqc', 'elt']);

            $table->foreignId('production_planning_id')->constrained('production_plannings')->restrictOnDelete();
            $table->foreignId('production_line_id')->nullable()->constrained('lines')->nullOnDelete();
            $table->foreignId('production_model_id')->nullable()->constrained('production_models')->nullOnDelete();

            $table->foreignId('anchor_customer_label_id')->constrained('customer_labels')->restrictOnDelete();
            $table->string('anchor_customer_label');
            $table->unsignedBigInteger('anchor_sequence_serial_number')->nullable();

            $table->unsignedBigInteger('lot_start_serial');
            $table->unsignedBigInteger('lot_end_serial');
            $table->unsignedInteger('pallet_size')->default(0);

            $table->string('excel_serial_number_cell', 20)->nullable();
            $table->string('excel_defect_rate_cell', 20)->nullable();
            $table->text('excel_serial_value')->nullable();
            $table->text('excel_defect_rate_value')->nullable();
            $table->string('excel_lot_qty', 64)->nullable();
            $table->string('excel_sample_qty', 64)->nullable();

            $table->enum('summary_status', ['OK', 'NG']);
            $table->enum('derived_status', ['OK', 'NG'])->nullable();
            $table->enum('final_status', ['OK', 'NG']);

            $table->string('excel_original_name');
            $table->string('excel_stored_path', 512);
            $table->char('excel_file_hash', 64);

            $table->text('remarks')->nullable();
            $table->foreignId('submitted_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('submitted_at')->useCurrent();

            $table->timestamps();

            $table->unique(['type', 'production_planning_id', 'excel_file_hash'], 'cl_quality_uploads_planning_hash_unique');
            $table->index(['type', 'production_planning_id'], 'cl_quality_uploads_type_planning_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_label_quality_uploads');
    }
};
