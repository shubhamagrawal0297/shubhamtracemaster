<?php

/**
 * Resume stage 54 for a label: prior-label + non-WIP prints (customer label) + MQTT.
 * Usage: php scripts/wip_validate/wip_journey_finish_stage54.php [wip_label_id]
 */

require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
require __DIR__ . '/wip_journey_helpers.php';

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

$station = app(\App\Http\Controllers\Api\StationValidationController::class);
$mqtt = app(\App\Http\Controllers\Api\MqttValidationController::class);
$planningId = (int) $label->production_planning_id;
$modelStageId = 54;

$prior = WipLabelStageCheck::query()
    ->where('wip_label_id', $wipLabelId)
    ->where('model_stage_id', $modelStageId)
    ->where('check_type', WipLabelStageCheck::CHECK_TYPE_PREVIOUS_LABEL_SCAN)
    ->whereNotIn('status', [2, 4])
    ->first();

if ($prior) {
    $labelCode = wip_journey_resolve_prior_label_code($label, $prior);
    $req = Request::create('/', 'POST', [
        'production_planning_id' => $planningId,
        'model_stage_id' => $modelStageId,
        'stage_id' => 41,
        'wip_label_id' => $wipLabelId,
        'station_id' => (int) $prior->id,
        'label_code' => $labelCode,
    ]);
    $res = $station->priorLabelScan($req);
    wip_journey_log('prior-label-scan', ['http' => $res->getStatusCode(), 'label_code' => $labelCode]);
}

foreach (WipLabelStageCheck::query()
    ->where('wip_label_id', $wipLabelId)
    ->where('model_stage_id', $modelStageId)
    ->where('check_type', 'print')
    ->whereNotIn('status', [2, 4])
    ->orderBy('id')
    ->get() as $printCheck) {
    $res = wip_journey_process_print_check($label, $printCheck, $planningId, $modelStageId, $station);
    wip_journey_log('print complete', ['station_id' => $printCheck->id, 'http' => $res->getStatusCode()]);
}

$rule = StageValidationRule::query()->where('model_stage_id', $modelStageId)->first();
if ($rule) {
    $req = Request::create('/', 'POST', [
        'payload_json' => [
            'production_planning_id' => $planningId,
            'model_stage_id' => $modelStageId,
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
foreach ($summary as $r) {
    echo "stage {$r->model_stage_id}: {$r->d}/{$r->t}\n";
}
