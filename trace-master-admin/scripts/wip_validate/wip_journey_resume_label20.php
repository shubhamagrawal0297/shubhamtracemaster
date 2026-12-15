<?php

/**
 * Resume part scans (and optional stage fixes) for a WIP label.
 * Usage: php scripts/wip_validate/wip_journey_resume_label20.php [wip_label_id]
 */

require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
require __DIR__ . '/wip_journey_helpers.php';

use App\Models\ProductionPlanningTraceMap;
use App\Models\StageValidationRule;
use App\Models\WipLabel;
use App\Models\WipLabelStageCheck;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

$wipLabelId = (int) ($argv[1] ?? 20);
$label = WipLabel::find($wipLabelId);
if (! $label) {
    exit("Label {$wipLabelId} not found\n");
}

$planningId = (int) $label->production_planning_id;
$station = app(\App\Http\Controllers\Api\StationValidationController::class);
$mqtt = app(\App\Http\Controllers\Api\MqttValidationController::class);

// Re-run non-WIP prints on stage 22 (customer labels) if still pending
foreach (WipLabelStageCheck::query()
    ->where('wip_label_id', $wipLabelId)
    ->where('model_stage_id', 22)
    ->where('check_type', 'print')
    ->whereNotIn('status', [2, 4])
    ->orderBy('id')
    ->get() as $printCheck) {
    $res = wip_journey_process_print_check($label, $printCheck, $planningId, 22, $station);
    wip_journey_log('stage 22 print', ['station_id' => $printCheck->id, 'http' => $res->getStatusCode()]);
}

$partChecks = WipLabelStageCheck::query()
    ->where('wip_label_id', $wipLabelId)
    ->where('model_stage_id', 22)
    ->where('check_type', 'part')
    ->whereNotIn('status', [2, 4])
    ->orderBy('id')
    ->get();

foreach ($partChecks as $check) {
    $tm = $check->trace_map_id
        ? ProductionPlanningTraceMap::query()->find($check->trace_map_id)
        : null;
    if (! $tm) {
        wip_journey_log("part-scan skip: no trace map for check #{$check->id}");
        continue;
    }
    $partId = (int) ($check->part_id ?? ($tm->part_id ?? 0));
    $partCode = wip_journey_build_part_code($tm, $planningId, $wipLabelId, 22, $partId);
    $preValidate = wip_journey_validate_part_scan_for_test($tm, $partCode, $planningId, $wipLabelId, 22, $partId);
    $req = Request::create('/', 'POST', [
        'production_planning_id' => $planningId,
        'model_stage_id' => 22,
        'stage_id' => 27,
        'wip_label_id' => $wipLabelId,
        'part_code' => $partCode,
    ]);
    $res = $station->partScan($req);
    wip_journey_log("part-scan part:{$partId}", [
        'http' => $res->getStatusCode(),
        'part_code' => $partCode,
        'pre_validate' => $preValidate,
    ]);
}

$mqttChecks = WipLabelStageCheck::query()
    ->where('wip_label_id', $wipLabelId)
    ->where('model_stage_id', 54)
    ->where('check_type', 'mqtt')
    ->whereNotIn('status', [2, 4])
    ->get();

foreach ($mqttChecks as $check) {
    $rule = StageValidationRule::query()->where('model_stage_id', 54)->first();
    if (! $rule) {
        continue;
    }
    $req = Request::create('/', 'POST', [
        'payload_json' => [
            'production_planning_id' => $planningId,
            'model_stage_id' => 54,
            'wip_label_id' => $wipLabelId,
            'rules' => [[
                'id' => (int) $rule->id,
                'rule_name' => wip_journey_mqtt_rule_name($rule),
                'actual_value' => $rule->rule_value ?? '1',
            ]],
        ],
    ]);
    $res = $mqtt->mqttValidation($req);
    wip_journey_log('mqtt-validation', ['http' => $res->getStatusCode()]);
}

$summary = DB::table('wip_label_stage_checks')
    ->where('wip_label_id', $wipLabelId)
    ->select('model_stage_id', DB::raw('COUNT(*) t'), DB::raw('SUM(status IN (2,4)) d'))
    ->groupBy('model_stage_id')->orderBy('model_stage_id')->get();
echo "Summary:\n";
foreach ($summary as $r) {
    echo "  stage {$r->model_stage_id}: {$r->d}/{$r->t}\n";
}
