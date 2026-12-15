<?php

// ============================================================
// Author : Kiran-Designx
// Date : 2026-10-15
// Description : HTTP E2E of the operator scan screen. Every
// generate, checklist read, and scan is a real API call.
// mqtt-print only queues the job; print-action is always
// posted next so the checklist can leave in_progress.
// Machine mqtt-validation stays off unless --with-hardware-ack.
// ============================================================

/**
 * Same routes the operator screen uses (see tracemaster apiInstances.js):
 *   POST /api/v1/login
 *   GET  /api/v1/production-planning/{id}/operator-stages
 *   GET  /api/v1/planning-scan/context/{id}?model_stage_id=
 *   POST /api/v1/mqtt-wip-station/generate
 *   GET  /api/v1/planning-scan/station-checks/{id}?model_stage_id=&wip_code=
 *   POST /api/v1/planning-scan/wip-scan
 *   POST /api/v1/planning-scan/part-scan
 *   POST /api/v1/planning-scan/prior-label-scan
 *   POST /api/v1/planning-scan/send-mqtt-rules
 *   POST /api/v1/planning-scan/mqtt-print
 *
 * Usage:
 *   php scripts/wip_validate/wip_journey_e2e_http_test.php <planning_id> <wip_count> <email> <password> [--with-hardware-ack]
 *
 * Email and password may instead come from WIP_E2E_EMAIL and WIP_E2E_PASSWORD.
 *
 * Calls go through this process's Laravel HTTP kernel (same routes, middleware,
 * and afterResponse work as Apache). Apache on this machine sometimes boots
 * with the default database name "laravel" and returns HTTP 500.
 *
 * Print always continues with POST /planning-scan/print-action. mqtt-print
 * returns "already sent" while the row stays in_progress until that callback.
 * --with-hardware-ack also posts POST /planning-scan/mqtt-validation when
 * send-mqtt-rules does not close a manual MQTT step.
 */

use App\Models\ProductionPlanningTraceMap;
use App\Models\StageValidationRule;
use App\Models\WipLabel;
use App\Models\WipLabelStageCheck;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

require __DIR__ . '/../../vendor/autoload.php';

$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

require __DIR__ . '/wip_journey_helpers.php';

$planningId = (int) ($argv[1] ?? 0);
$wipCount = max(1, (int) ($argv[2] ?? 1));
$email = trim((string) ($argv[3] ?? getenv('WIP_E2E_EMAIL') ?: ''));
$password = (string) ($argv[4] ?? getenv('WIP_E2E_PASSWORD') ?: '');
$withHardwareAck = in_array('--with-hardware-ack', $argv, true);

if ($planningId <= 0 || $email === '' || $password === '') {
    fwrite(STDERR, "Usage: php scripts/wip_validate/wip_journey_e2e_http_test.php <planning_id> <wip_count> <email> <password> [--with-hardware-ack]\n");
    exit(1);
}

$log = static fn (string $msg, array $ctx = []) => wip_journey_log($msg, $ctx);
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);

/**
 * Same /api/v1 routes the operator screen calls, inside this process.
 *
 * @return array{http: int, body: array<string, mixed>}
 */
$http = static function (string $method, string $path, ?array $body, ?string $token) use ($app, $kernel, $log): array {
    $uri = '/api/v1/' . ltrim($path, '/');
    $verb = strtoupper($method);
    $server = ['HTTP_ACCEPT' => 'application/json'];
    if ($token !== null && $token !== '') {
        $server['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;
    }

    // [Kiran-Designx | 2026-10-15] JSON content-type makes Laravel ignore the parameter array, so POST bodies must be raw JSON. GET keeps the query string.
    $content = null;
    if ($body !== null && ! in_array($verb, ['GET', 'HEAD'], true)) {
        $server['CONTENT_TYPE'] = 'application/json';
        $content = json_encode($body);
        $body = [];
    }

    Auth::forgetGuards();
    $request = Request::create($uri, $verb, $body ?? [], [], [], $server, $content);
    $response = $kernel->handle($request);
    try {
        $kernel->terminate($request, $response);
    } catch (Throwable $e) {
        // [Kiran-Designx | 2026-10-15] Generation attempt logging can throw on a reused check id; keep the API result
        $log('  after-response callback failed', ['error' => $e->getMessage()]);
    } finally {
        // afterResponse callbacks stay registered and would run again on the next terminate
        $callbacks = new ReflectionProperty($app, 'terminatingCallbacks');
        $callbacks->setValue($app, []);
    }

    $raw = $response->getContent();
    $decoded = json_decode($raw, true);

    return [
        'http' => $response->getStatusCode(),
        'body' => is_array($decoded) ? $decoded : ['raw' => $raw],
    ];
};

$mustOk = static function (array $response, string $action): array {
    if ($response['http'] >= 400) {
        $message = (string) ($response['body']['message'] ?? 'request failed');
        throw new RuntimeException("{$action} HTTP {$response['http']}: {$message}");
    }

    return is_array($response['body']['data'] ?? null) ? $response['body']['data'] : [];
};

try {
    $log('Config', [
        'transport' => 'laravel-http-kernel',
        'database' => (string) config('database.connections.mysql.database'),
        'production_planning_id' => $planningId,
        'wip_count' => $wipCount,
        'email' => $email,
        'with_hardware_ack' => $withHardwareAck,
    ]);

    $login = $http('POST', '/login', [
        'email' => $email,
        'password' => $password,
    ], null);
    $loginData = $mustOk($login, 'login');
    $token = (string) ($loginData['token'] ?? '');
    if ($token === '') {
        throw new RuntimeException('Login response did not include a token');
    }
    $log('Logged in', ['user_id' => $loginData['user']['id'] ?? null]);

    $stagesPayload = $mustOk(
        $http('GET', '/production-planning/' . $planningId . '/operator-stages', null, $token),
        'operator-stages'
    );
    $operatorStages = $stagesPayload['stages'] ?? [];
    if (! is_array($operatorStages) || $operatorStages === []) {
        throw new RuntimeException('operator-stages returned no stages for this user. Use an admin account to walk every stage.');
    }

    $stages = [];
    foreach ($operatorStages as $row) {
        $modelStageId = (int) ($row['model_stage_id'] ?? 0);
        if ($modelStageId <= 0) {
            continue;
        }
        $context = $mustOk($http(
            'GET',
            '/planning-scan/context/' . $planningId . '?' . http_build_query([
                'model_stage_id' => $modelStageId,
            ]),
            null,
            $token
        ), 'planning-scan context');
        $active = is_array($context['active_stage'] ?? null) ? $context['active_stage'] : [];
        $line = is_array($context['line'] ?? null) ? $context['line'] : [];
        $stages[] = [
            'model_stage_id' => (int) ($active['model_stage_id'] ?? $modelStageId),
            'stage_id' => (int) ($active['stage_id'] ?? 0),
            'stage_code' => trim((string) ($active['stage_code'] ?? '')),
            'stage_name' => (string) ($active['name'] ?? $row['stage_name'] ?? ''),
            'sequence' => (int) ($active['stage_sequence'] ?? $row['sequence'] ?? 0),
            'is_wip_stage' => (bool) ($active['is_wip_stage'] ?? false),
            'line_code' => trim((string) ($line['line_code'] ?? '')),
            'company_id' => (int) ($line['company_id'] ?? 0),
        ];
    }

    $wipStage = null;
    foreach ($stages as $stage) {
        if ($stage['is_wip_stage']) {
            $wipStage = $stage;
            break;
        }
    }
    if ($wipStage === null) {
        throw new RuntimeException('No WIP stage in the operator stage list');
    }
    if ($wipStage['line_code'] === '' || $wipStage['stage_code'] === '' || $wipStage['company_id'] <= 0) {
        throw new RuntimeException('Scan context is missing company_id, line_code, or stage_code for the WIP stage');
    }

    $log('Operator stages', [
        'count' => count($stages),
        'wip_model_stage_id' => $wipStage['model_stage_id'],
        'line_code' => $wipStage['line_code'],
        'stage_code' => $wipStage['stage_code'],
    ]);

    $labels = [];
    for ($index = 1; $index <= $wipCount; $index++) {
        $log("Generating WIP {$index}/{$wipCount} via mqtt-wip-station/generate");
        $generated = $mustOk($http('POST', '/mqtt-wip-station/generate', [
            'company_id' => $wipStage['company_id'],
            'line_code' => $wipStage['line_code'],
            'stage_code' => $wipStage['stage_code'],
            'production_planning_id' => $planningId,
        ], $token), 'mqtt-wip-station/generate');

        $wipCode = trim((string) ($generated['wip_code'] ?? ''));
        $wipLabelId = (int) ($generated['wip_label_id'] ?? 0);
        if ($wipCode === '' || $wipLabelId <= 0) {
            throw new RuntimeException("Generate did not return a WIP label (index {$index})");
        }
        $labels[] = ['id' => $wipLabelId, 'wip_code' => $wipCode];
        $log('WIP created', ['index' => $index, 'wip_label_id' => $wipLabelId, 'wip_code' => $wipCode]);
        sleep(1);
    }

    $hadPending = false;
    foreach ($stages as $stage) {
        $log('=== Stage', [
            'sequence' => $stage['sequence'],
            'name' => $stage['stage_name'],
            'model_stage_id' => $stage['model_stage_id'],
            'stage_code' => $stage['stage_code'],
        ]);

        foreach ($labels as $labelIndex => $label) {
            $log('--- Label at stage', [
                'label_index' => $labelIndex + 1,
                'wip_label_id' => $label['id'],
                'wip_code' => $label['wip_code'],
            ]);

            $operatorSent = [];
            $hardwareSent = [];
            $settled = false;
            for ($round = 0; $round < 20; $round++) {
                $checks = $http(
                    'GET',
                    '/planning-scan/station-checks/' . $planningId . '?' . http_build_query([
                        'model_stage_id' => $stage['model_stage_id'],
                        'wip_code' => $label['wip_code'],
                    ]),
                    null,
                    $token
                );
                if ($checks['http'] >= 400) {
                    $log('  station-checks not ready', [
                        'http' => $checks['http'],
                        'message' => $checks['body']['message'] ?? null,
                        'attempt' => $round + 1,
                    ]);
                    sleep(1);
                    continue;
                }

                $data = is_array($checks['body']['data'] ?? null) ? $checks['body']['data'] : [];
                $processList = is_array($data['process_list'] ?? null) ? $data['process_list'] : [];
                $open = null;
                foreach ($processList as $step) {
                    if (! is_array($step)) {
                        continue;
                    }
                    if (($step['status'] ?? '') !== 'passed') {
                        $open = $step;
                        break;
                    }
                }

                if ($open === null) {
                    if ($processList === []) {
                        $log('  No checklist yet — waiting for the next stage to materialize', [
                            'attempt' => $round + 1,
                        ]);
                        sleep(1);
                        continue;
                    }
                    $log('  Stage complete for label', [
                        'is_stage_completed' => (bool) ($data['is_stage_completed'] ?? false),
                    ]);
                    $settled = true;
                    break;
                }

                $processType = (string) ($open['process_type'] ?? '');
                $stationId = isset($open['station_id']) ? (int) $open['station_id'] : 0;
                $stepKey = $processType . ':' . ($stationId > 0 ? $stationId : (string) ($open['reference_key'] ?? $open['step_no'] ?? ''));

                if ($stationId <= 0 && $processType !== 'wip_label') {
                    $log('  Checklist row has no station yet', ['type' => $processType, 'attempt' => $round + 1]);
                    sleep(1);
                    continue;
                }

                if ($processType === 'wip_label' && str_contains(strtolower((string) ($open['label'] ?? '')), 'generate')) {
                    $log('  WIP generate row still open — waiting for generate to settle', ['attempt' => $round + 1]);
                    sleep(1);
                    continue;
                }

                if (isset($operatorSent[$stepKey]) && (! $withHardwareAck || isset($hardwareSent[$stepKey]))) {
                    $log('  Step stayed open after the operator call', [
                        'type' => $processType,
                        'label' => $open['label'] ?? null,
                        'status' => $open['status'] ?? null,
                        'reason' => $open['reason'] ?? null,
                    ]);
                    break;
                }

                $base = [
                    'production_planning_id' => $planningId,
                    'model_stage_id' => $stage['model_stage_id'],
                    'stage_id' => $stage['stage_id'],
                ];

                if (! isset($operatorSent[$stepKey])) {
                    $operatorSent[$stepKey] = true;
                    if ($processType === 'wip_label') {
                        $res = $http('POST', '/planning-scan/wip-scan', $base + [
                            'wip_code' => $label['wip_code'],
                        ], $token);
                        $log('  wip-scan', ['http' => $res['http'], 'message' => $res['body']['message'] ?? null]);
                    } elseif ($processType === 'part') {
                        $partId = (int) ($open['part_id'] ?? 0);
                        $traceMap = ProductionPlanningTraceMap::query()
                            ->where('production_planning_id', $planningId)
                            ->where('model_stage_id', $stage['model_stage_id'])
                            ->where('part_id', $partId)
                            ->orderBy('id')
                            ->first();
                        if (! $traceMap) {
                            throw new RuntimeException("No trace map for part {$partId} at model stage {$stage['model_stage_id']}");
                        }
                        $partCode = wip_journey_build_part_code(
                            $traceMap,
                            $planningId,
                            (int) $label['id'],
                            $stage['model_stage_id'],
                            $partId
                        );
                        $res = $http('POST', '/planning-scan/part-scan', $base + [
                            'wip_label_id' => $label['id'],
                            'part_code' => $partCode,
                        ], $token);
                        $log('  part-scan', [
                            'http' => $res['http'],
                            'part_code' => $partCode,
                            'message' => $res['body']['message'] ?? null,
                        ]);
                    } elseif ($processType === 'previous_label_scan') {
                        $check = $stationId > 0 ? WipLabelStageCheck::query()->find($stationId) : null;
                        $wipLabel = WipLabel::query()->find((int) $label['id']);
                        if (! $check || ! $wipLabel) {
                            throw new RuntimeException("Cannot resolve prior label for station {$stationId}");
                        }
                        $labelCode = wip_journey_resolve_prior_label_code($wipLabel, $check);
                        $res = $http('POST', '/planning-scan/prior-label-scan', $base + [
                            'label_code' => $labelCode,
                            'station_id' => $stationId,
                        ], $token);
                        $log('  prior-label-scan', [
                            'http' => $res['http'],
                            'station_id' => $stationId,
                            'message' => $res['body']['message'] ?? null,
                        ]);
                    } elseif ($processType === 'mqtt') {
                        $res = $http('POST', '/planning-scan/send-mqtt-rules', $base + [
                            'wip_label_id' => $label['id'],
                            'is_mqtt_validation' => true,
                        ], $token);
                        $log('  send-mqtt-rules', ['http' => $res['http'], 'message' => $res['body']['message'] ?? null]);
                    } elseif ($processType === 'print') {
                        // [Kiran-Designx | 2026-10-15] mqtt-print leaves the row in_progress ("already sent"); print-action is what marks it passed
                        $res = $http('POST', '/planning-scan/mqtt-print', [
                            'production_planning_id' => $planningId,
                            'model_stage_id' => $stage['model_stage_id'],
                            'wip_label_id' => $label['id'],
                            'station_id' => $stationId,
                        ], $token);
                        $log('  mqtt-print', ['http' => $res['http'], 'station_id' => $stationId, 'message' => $res['body']['message'] ?? null]);
                        $ack = $http('POST', '/planning-scan/print-action', [
                            'wip_label_id' => $label['id'],
                            'model_stage_id' => $stage['model_stage_id'],
                            'station_id' => $stationId,
                            'status' => 'success',
                        ], $token);
                        $hardwareSent[$stepKey] = true;
                        $log('  print-action', ['http' => $ack['http'], 'station_id' => $stationId, 'message' => $ack['body']['message'] ?? null]);
                    } else {
                        $log('  Operator screen has no action for this step', ['type' => $processType]);
                        break;
                    }
                    continue;
                }

                if ($withHardwareAck && ! isset($hardwareSent[$stepKey])) {
                    $hardwareSent[$stepKey] = true;
                    if ($processType === 'mqtt') {
                        $rules = StageValidationRule::query()
                            ->where('model_stage_id', $stage['model_stage_id'])
                            ->orderBy('id')
                            ->get();
                        $rulePayload = [];
                        foreach ($rules as $rule) {
                            $rulePayload[] = [
                                'id' => (int) $rule->id,
                                'rule_name' => wip_journey_mqtt_rule_name($rule),
                                'actual_value' => $rule->rule_value ?? $rule->rule_min_value ?? '1',
                            ];
                        }
                        if ($rulePayload === []) {
                            $log('  No stage_validation_rules to post for mqtt-validation');
                            break;
                        }
                        $res = $http('POST', '/planning-scan/mqtt-validation', [
                            'payload_json' => [
                                'production_planning_id' => $planningId,
                                'model_stage_id' => $stage['model_stage_id'],
                                'wip_label_id' => $label['id'],
                                'rules' => $rulePayload,
                            ],
                        ], $token);
                        $log('  mqtt-validation (machine callback)', ['http' => $res['http'], 'message' => $res['body']['message'] ?? null]);
                        continue;
                    }
                }
            }

            if (! $settled) {
                $hadPending = true;
                $log('WARNING: label still open at stage', [
                    'wip_code' => $label['wip_code'],
                    'model_stage_id' => $stage['model_stage_id'],
                ]);
            }
        }

        sleep(1);
    }

    $log($hadPending ? 'DONE with open steps' : 'DONE', [
        'wip_count' => count($labels),
        'wip_codes' => array_column($labels, 'wip_code'),
    ]);
    exit($hadPending ? 1 : 0);
} catch (Throwable $e) {
    fwrite(STDERR, 'ERROR: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
