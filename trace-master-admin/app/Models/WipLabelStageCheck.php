<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class WipLabelStageCheck extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'production_planning_id',
        'wip_label_id',
        'model_stage_id',
        'stage_id',
        'trace_map_id',
        'part_id',
        'alternate_part_id',
        'printing_master_id',
        'source_model_stage_id',
        'check_type',
        'reference_key',
        'parameter_key',
        'status',
        'expected_value',
        'actual_value',
        'reason',
        'validated_by',
        'validated_at',
        'mqtt_print_sent',
        'mqtt_print_sent_at'
    ];

    protected $casts = [
        'validated_at' => 'datetime',
        'mqtt_print_sent' => 'boolean',
        'mqtt_print_sent_at' => 'datetime',
        'printing_master_id' => 'integer',
        'part_id' => 'integer',
        'alternate_part_id' => 'integer',
        'source_model_stage_id' => 'integer',
    ];

    /** Stored on wip_label_stage_checks when scanning a label from a non-WIP prior stage. */
    public const CHECK_TYPE_PREVIOUS_LABEL_SCAN = 'previous_label_scan';

    public const STATUS_PENDING = 0;

    public const STATUS_IN_PROGRESS = 1;

    public const STATUS_PASSED = 2;

    public const STATUS_FAILED = 3;

    public const STATUS_BYPASS = 4;

    /** Passed (2) and bypass (4) both satisfy stage / production completion rules. */
    public static function isPassEquivalent(?int $status): bool
    {
        return in_array((int) $status, [self::STATUS_PASSED, self::STATUS_BYPASS], true);
    }

    /**
     * Non-WIP customer label generated for this print station row, if any.
     * Only populated for rows where {@see WipLabelStageCheck::$check_type} is `print`
     * on non-WIP stages (CSSNO etc.).
     */
    public function customerLabel()
    {
        return $this->hasOne(CustomerLabel::class, 'station_id');
    }
}
