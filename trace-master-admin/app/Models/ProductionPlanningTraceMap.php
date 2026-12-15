<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Schema;

class ProductionPlanningTraceMap extends Model
{
    protected $table = 'production_planning_trace_maps';
    private static ?bool $hasDeletedColumn = null;

    protected static function booted(): void
    {
        static::addGlobalScope('active_trace_maps', function (Builder $builder) {
            if (self::$hasDeletedColumn === null) {
                self::$hasDeletedColumn = Schema::hasColumn('production_planning_trace_maps', 'deleted');
            }

            if (self::$hasDeletedColumn) {
                $builder->where('deleted', false);
            }
        });
    }

    protected $fillable = [
        'company_id',
        'production_planning_id',
        'production_planning_stage_id',
        'line_id',
        'line_code',
        'line_name',
        'production_model_id',
        'model_stage_id',
        'stage_id',
        'planning_quantity',
        'planning_starting_sequence',
        'planning_status',
        'production_model_name',
        'planning_pallet_size',
        'model_brand_id',
        'model_status',
        'model_material_type',
        'model_base_code',
        'model_erp_code',
        'model_kit_number',
        'model_inverter_code',
        'model_ac_type_code',
        'model_code_rating',
        'model_item_no',
        'model_code',
        'wip_prefix',
        'stage_name',
        'stage_code',
        'stage_description',
        'stage_sequence',
        'stage_url',
        'is_final_stage',
        'is_wip_stage',
        'allow_manual_unload',
        'scan_type',
        'planning_stage_status',
        'stage_status',
        'stage_dependency_type',
        'stage_validation_type',
        'stage_label_option',
        'printing_category_id',
        'printing_master_id',
        'model_stage_print_config_id',
        'print_kind',
        'source_model_stage_id',
        'source_printing_master_id',
        'serial_start_number',
        'printing_master_nomenclature',
        'name',
        'factory_code',
        'location_code',
        'year',
        'year_alphabet',
        'month',
        'month_alphabet',
        'week',
        'week_alphabet',
        'day',
        'serial_limit',
        'reset_serial',
        'special_character',
        'btw_file_name',
        'btw_file_path',
        'check_type',
        'model_stage_part_id',
        'part_id',
        'part_category_id',
        'part_category_name',
        'part_name',
        'part_description',
        'part_status',
        'validation_pattern',
        'part_master_string',
        'part_erp_code',
        'part_string_count',
        'part_model_number',
        'part_serial_no_logic',
        'part_is_serialize_rm',
        'part_serial_start',
        'part_serial_end',
        'part_nomenclature',
        'part_nomenclature_value',
        'rules_json',
        'deleted',
    ];

    protected $casts = [
        'is_final_stage' => 'boolean',
        'is_wip_stage' => 'boolean',
        'allow_manual_unload' => 'boolean',
        'rules_json' => 'array',
        'deleted' => 'boolean',
        'serial_limit' => 'integer',
        'model_stage_print_config_id' => 'integer',
    ];
}
