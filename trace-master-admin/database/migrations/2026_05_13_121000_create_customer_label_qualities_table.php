<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_label_qualities', function (Blueprint $table) {
            $table->id();

            $table->foreignId('customer_label_id')->unique()->constrained('customer_labels')->cascadeOnDelete();
            $table->foreignId('production_planning_id')->constrained('production_plannings')->restrictOnDelete();
            $table->unsignedBigInteger('sequence_serial_number')->nullable();

            $table->enum('status_oqc', ['OK', 'NG'])->nullable();
            $table->foreignId('status_oqc_upload_id')->nullable()->constrained('customer_label_quality_uploads')->nullOnDelete();
            $table->timestamp('status_oqc_at')->nullable();

            $table->enum('status_elt', ['OK', 'NG'])->nullable();
            $table->foreignId('status_elt_upload_id')->nullable()->constrained('customer_label_quality_uploads')->nullOnDelete();
            $table->timestamp('status_elt_at')->nullable();

            $table->enum('status_smog_hours', ['OK', 'NG'])->nullable();
            $table->text('status_smog_hours_remarks')->nullable();
            $table->foreignId('status_smog_hours_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('status_smog_hours_at')->nullable();

            $table->timestamps();

            $table->index(['production_planning_id', 'status_oqc'], 'cl_qualities_planning_oqc_idx');
            $table->index(['production_planning_id', 'status_elt'], 'cl_qualities_planning_elt_idx');
            $table->index(['production_planning_id', 'status_smog_hours'], 'cl_qualities_planning_smog_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_label_qualities');
    }
};
