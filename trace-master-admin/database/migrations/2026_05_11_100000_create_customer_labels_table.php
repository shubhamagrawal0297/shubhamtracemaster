<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Stores non-WIP / customer-facing labels (CSSNO etc.) generated for a
     * print station. Sits alongside `wip_label_stage_checks` — the station check
     * row continues to keep `actual_value` for backward-compatible validation;
     * this table is the dedicated identity + lifecycle store for the printed code.
     */
    public function up(): void
    {
        Schema::create('customer_labels', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->unsignedBigInteger('production_planning_id');
            $table->unsignedBigInteger('wip_label_id');
            $table->unsignedBigInteger('model_stage_id');
            $table->unsignedBigInteger('stage_id');
            $table->unsignedBigInteger('station_id')->nullable()
                ->comment('FK -> wip_label_stage_checks.id (the print station check row)');
            $table->unsignedBigInteger('printing_master_id')->nullable();

            $table->string('customer_label')->nullable();
            $table->unsignedBigInteger('sequence_no')->nullable();

            $table->tinyInteger('status')->default(1)->comment('1: Generated, 2: Scanned');

            $table->boolean('is_printed')->default(false);
            $table->timestamp('printed_at')->nullable();
            $table->unsignedInteger('print_count')->default(0);

            $table->timestamp('scanned_at')->nullable();
            $table->unsignedBigInteger('scanned_at_model_stage_id')->nullable();
            $table->unsignedBigInteger('scanned_by')->nullable();

            $table->timestamps();
            $table->softDeletes();

            $table->unique(['customer_label', 'deleted_at'], 'customer_labels_label_unique');
            $table->unique(['station_id', 'deleted_at'], 'customer_labels_station_unique');
            $table->index('wip_label_id', 'customer_labels_wip_label_idx');
            $table->index(['production_planning_id', 'model_stage_id'], 'customer_labels_planning_stage_idx');
            $table->index('printing_master_id', 'customer_labels_printer_idx');
            $table->index('status', 'customer_labels_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_labels');
    }
};
