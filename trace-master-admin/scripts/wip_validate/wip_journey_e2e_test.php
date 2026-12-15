<?php

/**
 * Manual E2E: MQTT WIP generate + pass all stages (stage-wise across labels).
 *
 * Generates N WIP codes, then for each stage completes all labels before moving on.
 *
 * Usage:
 *   php scripts/wip_validate/wip_journey_e2e_test.php
 *   php scripts/wip_validate/wip_journey_e2e_test.php <production_planning_id> [company_id] [line_code] [stage_code] [wip_count]
 *
 * Example:
 *   php scripts/wip_validate/wip_journey_e2e_test.php 3 1 5 1 5
 */

use App\Models\ProductionPlanningTraceMap;
use App\Models\StageValidationRule;
use App\Models\WipLabel;
use App\Models\WipLabelStageCheck;
use App\Services\WipLabelService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

require __DIR__ . '/../../vendor/autoload.php';

$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

require __DIR__ . '/wip_journey_helpers.php';

$planningId = (int) ($argv[1] ?? 2);
$companyId = (int) ($argv[2] ?? 1);
$lineCode = trim((string) ($argv[3] ?? '1'));
$stageCode = trim((string) ($argv[4] ?? '1'));
$wipCount = max(1, (int) ($argv[5] ?? 1));

if ($planningId <= 0) {
    fwrite(STDERR, "production_planning_id must be a positive integer.\n");
    exit(1);
}

$log = static fn (string $msg, array $ctx = []) => wip_journey_log($msg, $ctx);

try {
    $log('Config', [
        'production_planning_id' => $planningId,
        'company_id' => $companyId,
        'line_code' => $lineCode,
        'stage_code' => $stageCode,
        'wip_count' => $wipCount,
    ]);

    $lineCodeCandidates = array_values(array_unique(array_filter([
        $lineCode,
        strtoupper($lineCode),
        strtolower($lineCode),
    ])));
    $stageCodeCandidates = array_values(array_unique(array_filter([
        $stageCode,
        strtoupper($stageCode),
        strtolower($stageCode),
    ])));
    $numericLineId = ctype_digit($lineCode) ? (int) $lineCode : null;
    $numericStageId = ctype_digit($stageCode) ? (int) $stageCode : null;
    $normalizedLineCode = strtolower($lineCode);
    $normalizedStageCode = strtolower($stageCode);

    $log('Resolving trace context…');
    $rows = ProductionPlanningTraceMap::query()
        ->where('company_id', $companyId)
        ->where('production_planning_id', $planningId)
        ->where('is_wip_stage', true)
        ->whereIn('stage_validation_type', ['mqtt', 'manual'])
        ->where(function ($q) {
            $q->where('planning_status', 1)->orWhereNull('planning_status');
        })
        ->where(function ($q) {
            $q->where('planning_stage_status', '!=', 2)->orWhereNull('planning_stage_status');
        })
        ->where(function ($q) use ($lineCodeCandidates, $normalizedLineCode, $numericLineId) {
            $q->whereIn('line_code', $lineCodeCandidates)
                ->orWhereRaw('LOWER(COALESCE(line_code, "")) = ?', [$normalizedLineCode]);
            if ($numericLineId !== null) {
                $q->orWhere('line_id', $numericLineId);
            }
        })
        ->where(function ($q) use ($stageCodeCandidates, $normalizedStageCode, $numericStageId) {
            $q->whereIn('stage_code', $stageCodeCandidates)
                ->orWhereRaw('LOWER(COALESCE(stage_code, "")) = ?', [$normalizedStageCode]);
            if ($numericStageId !== null) {
                $q->orWhere('stage_id', $numericStageId)
                    ->orWhere('model_stage_id', $numericStageId);
            }
        })
        ->orderBy('stage_sequence')
        ->orderBy('id')
        ->get();

    if ($rows->isEmpty()) {
        throw new RuntimeException(
            "No active MQTT WIP trace map for planning {$planningId}, line {$lineCode}, stage {$stageCode}"
        );
    }

    $primary = $rows->first();
    $stageRows = $rows
        ->where('production_planning_id', $primary->production_planning_id)
        ->where('model_stage_id', $primary->model_stage_id)
        ->values();

    /** @var WipLabelService $wipService */
    $wipService = app(WipLabelService::class);
    $postGeneratePrintService = app(\App\Services\MqttWipPostGeneratePrintService::class);
    $journeyService = app(\App\Services\WipLabelJourneyService::class);

    $labels = [];
    for ($wipIndex = 1; $wipIndex <= $wipCount; $wipIndex++) {
        $log("Generating WIP {$wipIndex}/{$wipCount}…", [
            'model_stage_id' => $primary->model_stage_id,
            'stage_id' => $primary->stage_id,
        ]);
        if ($wipIndex === 1) {
            wip_journey_log_serial_context('WIP serial context (before MQTT generate)', $primary);
        }

        $gen = $wipService->generateSingleLabelForMqttStation($primary, $stageRows);
        $label = $gen['generated_records'][0] ?? null;
        if (! $label instanceof WipLabel) {
            throw new RuntimeException("WIP generation did not return a label (index {$wipIndex})");
        }

        $log('WIP created', [
            'index' => $wipIndex,
            'wip_label_id' => $label->id,
            'wip_code' => $label->wip_code,
            'sequence_serial_number' => $label->sequence_serial_number,
        ]);

        // Run deferred post-generate work synchronously for test visibility
        $postGeneratePrintService->dispatchForMqttWipLabel($label, $stageRows);
        $journeyService->recordWipGenerationAttemptsAfterBulkInsert($label, (int) $label->model_stage_id);

        $labels[] = $label;
    }

    wip_journey_log_serial_context('WIP serial context (after MQTT generate)', $primary);
    $log('All WIPs generated — starting stage-wise scanning', [
        'count' => count($labels),
        'wip_codes' => array_map(static fn (WipLabel $l) => $l->wip_code, $labels),
    ]);

    $orderedStages = ProductionPlanningTraceMap::query()
        ->where('production_planning_id', $planningId)
        ->orderBy('stage_sequence')
        ->orderBy('id')
        ->get()
        ->unique('model_stage_id')
        ->values();

    $stationController = app(\App\Http\Controllers\Api\StationValidationController::class);
    $mqttController = app(\App\Http\Controllers\Api\MqttValidationController::class);

    foreach ($orderedStages as $stageMap) {
        $modelStageId = (int) $stageMap->model_stage_id;
        $stageId = (int) $stageMap->stage_id;
        $log('=== Stage (all labels)', [
            'sequence' => $stageMap->stage_sequence,
            'model_stage_id' => $modelStageId,
            'stage_code' => $stageMap->stage_code,
            'validation' => $stageMap->stage_validation_type,
            'label_count' => count($labels),
        ]);

        foreach ($labels as $labelIndex => $label) {
            $log('--- Label at stage', [
                'label_index' => $labelIndex + 1,
                'wip_label_id' => $label->id,
                'wip_code' => $label->wip_code,
                'model_stage_id' => $modelStageId,
            ]);

            $maxRounds = 30;
            for ($round = 0; $round < $maxRounds; $round++) {
                $checks = WipLabelStageCheck::query()
                    ->where('wip_label_id', $label->id)
                    ->where('production_planning_id', $planningId)
                    ->where('model_stage_id', $modelStageId)
                    ->orderBy('id')
                    ->get();

                if ($checks->isEmpty()) {
                    if ($round === ($maxRounds - 1)) {
                        $log('  No checks yet for this stage after waiting — giving up for this stage', [
                            'waited_seconds' => $maxRounds,
                        ]);
                        break;
                    }
                    $log('  No checks yet for this stage — waiting for materialization from prior stage completion', [
                        'attempt' => $round + 1,
                        'max_attempts' => $maxRounds,
                    ]);
                    sleep(1);
                    continue;
                }

                $pending = $checks->filter(fn ($c) => ! in_array((int) $c->status, [2, 4], true));
                if ($pending->isEmpty()) {
                    $log('  Stage complete for label (all checks passed/bypass)');
                    break;
                }

                foreach ($pending as $check) {
                    $type = (string) $check->check_type;
                    $log("  Processing check #{$check->id}", ['type' => $type, 'ref' => $check->reference_key]);

                    if ($type === 'print') {
                        $res = wip_journey_process_print_check(
                            $label,
                            $check,
                            $planningId,
                            $modelStageId,
                            $stationController
                        );
                        $log('    print-action', ['http' => $res->getStatusCode(), 'body' => json_decode($res->getContent(), true)]);
                    } elseif ($type === 'wip_scan' || $type === 'wip_generate') {
                        $req = Request::create('/api/v1/planning-scan/wip-scan', 'POST', [
                            'production_planning_id' => $planningId,
                            'model_stage_id' => $modelStageId,
                            'stage_id' => $stageId,
                            'wip_code' => $label->wip_code,
                        ]);
                        $res = $stationController->wipScan($req);
                        $log('    wip-scan', ['http' => $res->getStatusCode()]);
                    } elseif ($type === 'mqtt') {
                        $ruleId = (int) str_replace('mqtt:', '', (string) $check->reference_key);
                        if ($ruleId <= 0) {
                            $ruleId = (int) ($check->trace_map_id ?? 0);
                        }
                        $rule = StageValidationRule::query()->find($ruleId);
                        if (! $rule) {
                            $rule = StageValidationRule::query()->where('model_stage_id', $modelStageId)->first();
                        }
                        if (! $rule) {
                            throw new RuntimeException("No stage_validation_rule for mqtt check {$check->id}");
                        }
                        $actual = $rule->rule_value ?? $rule->rule_min_value ?? '1';
                        $req = Request::create('/api/v1/planning-scan/mqtt-validation', 'POST', [
                            'payload_json' => [
                                'production_planning_id' => $planningId,
                                'model_stage_id' => $modelStageId,
                                'wip_label_id' => $label->id,
                                'rules' => [[
                                    'id' => (int) $rule->id,
                                    'rule_name' => wip_journey_mqtt_rule_name($rule),
                                    'actual_value' => $actual,
                                ]],
                            ],
                        ]);
                        $res = $mqttController->mqttValidation($req);
                        $log('    mqtt-validation', ['http' => $res->getStatusCode(), 'rule' => $rule->rule_name]);
                    } elseif ($type === 'part') {
                        $tm = $check->trace_map_id
                            ? ProductionPlanningTraceMap::query()->find($check->trace_map_id)
                            : null;
                        if (! $tm) {
                            throw new RuntimeException("Missing trace map for part check #{$check->id}");
                        }
                        $partId = (int) ($check->part_id ?? ($tm->part_id ?? 0));
                        $partCode = wip_journey_build_part_code(
                            $tm,
                            $planningId,
                            (int) $label->id,
                            $modelStageId,
                            $partId
                        );
                        $preValidate = wip_journey_validate_part_scan_for_test(
                            $tm,
                            $partCode,
                            $planningId,
                            (int) $label->id,
                            $modelStageId,
                            $partId
                        );
                        $log('    part-scan (trace-map rules)', [
                            'part_code' => $partCode,
                            'trace_map_id' => $tm->id,
                            'part_string_count' => $tm->part_string_count,
                            'part_serial_no_logic' => $tm->part_serial_no_logic,
                            'part_serial_start' => $tm->part_serial_start,
                            'part_serial_end' => $tm->part_serial_end,
                            'part_is_serialize_rm' => $tm->part_is_serialize_rm,
                            'pre_validate' => $preValidate,
                        ]);
                        $req = Request::create('/api/v1/planning-scan/part-scan', 'POST', [
                            'production_planning_id' => $planningId,
                            'model_stage_id' => $modelStageId,
                            'stage_id' => $stageId,
                            'wip_label_id' => $label->id,
                            'part_code' => $partCode,
                        ]);
                        $res = $stationController->partScan($req);
                        $body = json_decode($res->getContent(), true);
                        $log('    part-scan', [
                            'http' => $res->getStatusCode(),
                            'part_code' => $partCode,
                            'message' => $body['message'] ?? null,
                        ]);
                    } elseif ($type === 'previous_label_scan') {
                        $labelCode = wip_journey_resolve_prior_label_code($label, $check);
                        $stationId = (int) $check->id;
                        $req = Request::create('/api/v1/planning-scan/prior-label-scan', 'POST', [
                            'production_planning_id' => $planningId,
                            'model_stage_id' => $modelStageId,
                            'stage_id' => $stageId,
                            'wip_label_id' => $label->id,
                            'station_id' => $stationId,
                            'label_code' => $labelCode,
                        ]);
                        $res = $stationController->priorLabelScan($req);
                        $log('    prior-label-scan', ['http' => $res->getStatusCode(), 'station_id' => $stationId]);
                    } else {
                        $log('    SKIP unknown check type', ['type' => $type]);
                        $check->update(['status' => 2, 'validated_at' => now()]);
                    }
                }
            }

            $stillPending = WipLabelStageCheck::query()
                ->where('wip_label_id', $label->id)
                ->where('model_stage_id', $modelStageId)
                ->whereNotIn('status', [2, 4])
                ->exists();

            if ($stillPending) {
                $log('WARNING: label still has pending checks at stage', [
                    'wip_code' => $label->wip_code,
                    'model_stage_id' => $modelStageId,
                ]);
            }
        }

        $log('Stage settled for all labels, waiting 1 second before next stage');
        sleep(1);
    }

    $log('Final check summary by label and stage:');
    foreach ($labels as $labelIndex => $label) {
        $log("Label {$labelIndex}/" . count($labels), [
            'wip_label_id' => $label->id,
            'wip_code' => $label->wip_code,
        ]);
        $summary = DB::table('wip_label_stage_checks')
            ->where('wip_label_id', $label->id)
            ->select('model_stage_id', DB::raw('COUNT(*) as total'), DB::raw('SUM(CASE WHEN status IN (2,4) THEN 1 ELSE 0 END) as done'))
            ->groupBy('model_stage_id')
            ->orderBy('model_stage_id')
            ->get();
        foreach ($summary as $row) {
            $log("  model_stage_id={$row->model_stage_id} done={$row->done}/{$row->total}");
        }
    }

    $log('DONE', [
        'wip_count' => count($labels),
        'wip_codes' => array_map(static fn (WipLabel $l) => $l->wip_code, $labels),
    ]);
} catch (Throwable $e) {
    echo 'ERROR: ' . $e->getMessage() . PHP_EOL;
    echo $e->getTraceAsString() . PHP_EOL;
    exit(1);
}
