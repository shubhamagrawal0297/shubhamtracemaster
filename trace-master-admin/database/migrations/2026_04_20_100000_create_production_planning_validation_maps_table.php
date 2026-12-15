<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('production_planning_trace_maps', function (Blueprint $table) {
            $table->id();

            // Core mapping references (stored as plain IDs, no foreign keys)
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('production_planning_id');
            $table->unsignedBigInteger('production_planning_stage_id')->nullable();
            $table->unsignedBigInteger('line_id');
            $table->unsignedBigInteger('production_model_id');
            $table->unsignedBigInteger('model_stage_id');
            $table->unsignedBigInteger('stage_id');

            // Snapshot from production_plannings
            $table->unsignedInteger('planning_quantity')->default(0);
            $table->string('planning_starting_sequence')->nullable();
            $table->tinyInteger('planning_status')->default(0);

            // Snapshot from production_models
            $table->string('production_model_name');
            $table->unsignedInteger('model_pallet_size')->default(0);
            $table->unsignedBigInteger('model_brand_id')->nullable();
            $table->tinyInteger('model_status')->default(1);
            $table->string('model_material_type')->nullable();
            $table->string('model_base_code')->nullable();
            $table->string('model_erp_code')->nullable();
            $table->string('model_kit_number')->nullable();
            $table->string('model_inverter_code')->nullable();
            $table->string('model_ac_type_code')->nullable();
            $table->string('model_code_rating')->nullable();
            $table->string('model_item_no')->nullable();
            $table->string('model_code')->nullable();

            // Snapshot from model_stages + stages
            $table->string('stage_name');
            $table->text('stage_description')->nullable();
            $table->unsignedInteger('stage_sequence')->default(0);
            $table->string('stage_url', 500)->nullable();
            $table->boolean('is_final_stage')->default(false);
            $table->tinyInteger('planning_stage_status')->default(1);
            $table->tinyInteger('stage_status')->default(1);
            $table->string('stage_dependency_type')->nullable();
            $table->string('stage_validation_type')->nullable();
            $table->string('stage_label_option')->nullable();
            $table->unsignedBigInteger('printing_category_id')->nullable();
            $table->unsignedBigInteger('printing_master_id')->nullable();
            $table->text('printing_master_nomenclature')->nullable();
            $table->string('btw_file_name')->nullable();
            $table->string('btw_file_path')->nullable();

            // Record type marker (part-level check or rule-level check)
            $table->enum('check_type', ['part', 'rule'])->comment('part = model stage part validation, rule = stage validation rule');

            // Snapshot from model_stage_parts + parts (for check_type = part)
            $table->unsignedBigInteger('model_stage_part_id')->nullable();
            $table->unsignedBigInteger('part_id')->nullable();
            $table->string('part_name')->nullable();
            $table->text('part_description')->nullable();
            $table->tinyInteger('part_status')->nullable();
            $table->string('validation_pattern')->nullable();
            $table->string('part_master_string')->nullable();
            $table->string('part_erp_code')->nullable();
            $table->unsignedInteger('part_string_count')->nullable();
            $table->string('part_model_number')->nullable();
            $table->string('part_serial_no_logic')->nullable();
            $table->boolean('part_is_serialize_rm')->nullable();
            $table->string('part_serial_start')->nullable();
            $table->string('part_serial_end')->nullable();
            $table->string('part_nomenclature')->nullable();
            $table->text('part_nomenclature_value')->nullable();

            // Snapshot from stage_validation_rules (for check_type = rule), as one JSON object
            $table->json('rules_json')->nullable();

            $table->timestamps();

            // Read-optimized indexes (planning_id is primary lookup)
            $table->index('production_planning_id', 'ppvm_ppid_idx');
            $table->index('company_id', 'ppvm_company_idx');
            $table->index('line_id', 'ppvm_line_idx');
            $table->index('production_model_id', 'ppvm_model_idx');
            $table->index('model_brand_id', 'ppvm_brand_idx');
            $table->index('model_stage_id', 'ppvm_mstage_idx');
            $table->index('stage_id', 'ppvm_stage_idx');
            $table->index('production_planning_stage_id', 'ppvm_ppstage_idx');
            $table->index('model_stage_part_id', 'ppvm_mspart_idx');
            $table->index('part_id', 'ppvm_part_idx');
            $table->index(['production_planning_id', 'stage_sequence'], 'ppvm_ppid_seq_idx');
            $table->index(['production_planning_id', 'check_type'], 'ppvm_ppid_check_idx');
            $table->index(['production_planning_id', 'line_id'], 'ppvm_ppid_line_idx');
            $table->index(['production_planning_id', 'model_stage_id'], 'ppvm_ppid_mstage_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('production_planning_trace_maps');
    }
};
