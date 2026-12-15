<?php

namespace App\Http\Controllers\Api;

use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\ExternalMachineData;
use App\Models\ModelStage;
use App\Models\ProductionPlanning;
use App\Models\ProductionPlanningTraceMap;
use App\Models\StageValidationRule;
use App\Models\WipLabel;
use App\Models\WipLabelStageCheck;
use App\Models\WipLabelStageCheckAttempt;
use App\Services\MqttPendingPrintDispatchService;
use App\Services\MqttStageChecksService;
use App\Services\PlanningStageCompletionService;
use App\Services\WipLabelChecklistReadinessService;
use App\Services\WipLabelStageCheckAttemptService;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;

class MqttValidationController extends Controller
{
    // [Kiran-Designx | 2026-07-14] Shown on Scan page when automatic MQTT lookup finds no external_machine_data row
    private const MACHINE_DATA_NOT_FOUND_MESSAGE =
        'Machine data not found for the scanned WIP and stage. Please ensure the machine has published its data and try again.';

    public function __construct(
        private readonly MqttStageChecksService $mqttStageChecksService,
        private readonly WipLabelStageCheckAttemptService $stageCheckAttemptService,
        private readonly PlanningStageCompletionService $planningStageCompletionService,
        private readonly WipLabelChecklistReadinessService $checklistReadinessService,
        // [Kiran-Designx | 2026-07-17] Backend auto-print when print is next (like WIP post-generate)
        private readonly MqttPendingPrintDispatchService $pendingPrintDispatchService
    ) {
    }

    public function sendMqttRules(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'production_planning_id' => 'required|exists:production_plannings,id',
                'model_stage_id' => 'required|integer',
                'stage_id' => 'required|integer',
                'wip_label_id' => 'required|integer|exists:wip_labels,id',
            ]);

            if ($validator->fails()) {
                return ApiResponse::error(
                    $validator->errors()->first(),
                    422,
                    $validator->errors()
                );
            }

            $traceMaps = $this->getTraceMapsForStageContext(
                (int) $request->production_planning_id,
                $request->model_stage_id,
                $request->stage_id
            );
            if ($traceMaps->isEmpty()) {
                return ApiResponse::error("No checks found for provided stage context", 404);
            }
            if (! $this->stageUsesMqttValidation($traceMaps)) {
                return ApiResponse::error(
                    'send-mqtt-rules is only valid when the stage validation type is MQTT',
                    422
                );
            }

            $orderedMqttRules = $this->orderedMqttRules($traceMaps);
            if ($orderedMqttRules === []) {
                return ApiResponse::error('No MQTT rules found for this stage', 404);
            }

            $wipLabel = WipLabel::query()->find((int) $request->wip_label_id);
            if (! $wipLabel) {
                return ApiResponse::error('WIP label not found', 404);
            }
            $checklistGuard = $this->respondIfChecklistNotReadyForScan(
                $wipLabel,
                (int) $request->model_stage_id
            );
            if ($checklistGuard !== null) {
                return $checklistGuard;
            }

            // [Kiran-Designx | 2026-07-14] Automatic MQTT validation uses external_machine_data; manual keeps MQTT publish flow
            $modelStage = ModelStage::query()->find((int) $request->model_stage_id);
            $mqttValidationType = strtolower(trim((string) (
                $modelStage?->mqtt_validation_type ?? ModelStage::MQTT_VALIDATION_TYPE_MANUAL
            )));
            if ($mqttValidationType === ModelStage::MQTT_VALIDATION_TYPE_AUTOMATIC) {
                return $this->validateMqttFromExternalMachineData(
                    $request,
                    $traceMaps,
                    $wipLabel
                );
            }

            $publishContext = $this->buildMqttPublishContext($request, $traceMaps, $orderedMqttRules);
            $publishResult = $this->mqttStageChecksService->publishRulesOnly($publishContext);

            if (!($publishResult['connected'] ?? false) || !empty($publishResult['error'])) {
                return ApiResponse::error(
                    $publishResult['error'] ?? 'Failed to publish MQTT rules',
                    422,
                    ['mqtt_publish' => $this->mqttPublishDebug($publishResult)]
                );
            }

            return ApiResponse::success([
                'mqtt_publish' => $this->mqttPublishDebug($publishResult),
                'rules' => array_values(array_map(fn (array $r) => [
                    'id' => $r['id'],
                    'rule_name' => $r['rule_name'],
                    'actual_value' => '',
                ], $orderedMqttRules)),
            ], 'MQTT rules sent successfully');
        } catch (\Exception $e) {
            return ApiResponse::error($e->getMessage(), 500);
        }
    }

    public function mqttValidation(Request $request)
    {
        try {
            $rawPayload = $request->input('payload_json');
            $normalizedPayload = $this->normalizePayloadJson($rawPayload);
            $requestData = array_merge($request->all(), ['payload_json' => $normalizedPayload]);

            $validator = Validator::make($requestData, [
                'topic' => 'nullable|string',
                'payload_json' => 'required|array',
                'payload_json.production_planning_id' => 'required|exists:production_plannings,id',
                'payload_json.model_stage_id' => 'required|integer',
                'payload_json.wip_label_id' => 'required|integer|exists:wip_labels,id',
                'payload_json.rules' => 'required|array|min:1',
                'payload_json.rules.*.id' => 'required|integer|exists:stage_validation_rules,id',
                'payload_json.rules.*.rule_name' => 'required|string',
                'payload_json.rules.*.actual_value' => 'required',
            ]);

            if ($validator->fails()) {
                return ApiResponse::error(
                    $validator->errors()->first(),
                    422,
                    $validator->errors()
                );
            }

            $payload = $normalizedPayload ?? [];
            $productionPlanningId = (int) ($payload['production_planning_id'] ?? 0);
            $modelStageId = (int) ($payload['model_stage_id'] ?? 0);
            $wipLabelId = (int) ($payload['wip_label_id'] ?? 0);
            $wipLabel = WipLabel::query()->find($wipLabelId);
            if (! $wipLabel) {
                return ApiResponse::error('WIP label not found', 404);
            }
            $checklistGuard = $this->respondIfChecklistNotReadyForScan($wipLabel, $modelStageId);
            if ($checklistGuard !== null) {
                return $checklistGuard;
            }
            $wipCode = (string) $wipLabel->wip_code;
            $incomingRules = collect($payload['rules'] ?? [])->values();

            $definedRules = StageValidationRule::query()
                ->where('model_stage_id', $modelStageId)
                ->get();
            $traceMaps = $this->getTraceMapsForStageContext($productionPlanningId, $modelStageId, null);
            $ruleMetaById = $this->traceMapRuleMetaById($traceMaps);

            if ($definedRules->isEmpty()) {
                return response()->json([
                    'status' => 'failed',
                    'message' => 'MQTT validation failed for rule rule_config',
                    'failed_rule' => [
                        'rule_name' => 'rule_config',
                        'expected_value' => null,
                        'actual_value' => null,
                    ],
                ], 422);
            }

            foreach ($incomingRules as $incomingRule) {
                $ruleName = trim((string) ($incomingRule['rule_name'] ?? ''));
                $actualValue = $incomingRule['actual_value'] ?? null;
                $incomingRuleId = (int) ($incomingRule['id'] ?? 0);

                $definedRule = $definedRules->first(function (StageValidationRule $row) use ($incomingRuleId) {
                    return (int) $row->id === $incomingRuleId;
                });

                if (! $definedRule) {
                    $this->persistMqttValidationCheck(
                        $wipLabelId,
                        $productionPlanningId,
                        $modelStageId,
                        $ruleMetaById[$incomingRuleId]['stage_id'] ?? null,
                        $ruleMetaById[$incomingRuleId]['trace_map_id'] ?? null,
                        $incomingRuleId,
                        $ruleName,
                        false,
                        $actualValue,
                        'No matching rule found in stage_validation_rules'
                    );

                    return response()->json([
                        'status' => 'failed',
                        'message' => 'MQTT validation failed for rule ' . $ruleName,
                        'failed_rule' => [
                            'rule_name' => $ruleName,
                            'expected_value' => null,
                            'actual_value' => $actualValue,
                        ],
                    ], 422);
                }

                $passed = $this->evaluateRule(
                    (string) ($definedRule->rule_operator ?? '=='),
                    $actualValue,
                    $definedRule->rule_value,
                    $definedRule->rule_min_value,
                    $definedRule->rule_max_value
                );

                $failureReason = $passed ? null : 'MQTT value does not match expected rule value';
                $this->persistMqttValidationCheck(
                    $wipLabelId,
                    $productionPlanningId,
                    $modelStageId,
                    $ruleMetaById[$incomingRuleId]['stage_id'] ?? null,
                    $ruleMetaById[$incomingRuleId]['trace_map_id'] ?? null,
                    $incomingRuleId,
                    $ruleName,
                    $passed,
                    $actualValue,
                    $failureReason
                );

                if (! $passed) {
                    return response()->json([
                        'status' => 'failed',
                        'message' => 'MQTT validation failed for rule ' . $ruleName,
                        'failed_rule' => [
                            'rule_name' => $ruleName,
                            'expected_value' => $definedRule->rule_operator === 'between'
                                ? [
                                    'min' => $definedRule->rule_min_value,
                                    'max' => $definedRule->rule_max_value,
                                ]
                                : $definedRule->rule_value,
                            'actual_value' => $actualValue,
                        ],
                    ], 422);
                }
            }

            $isPlanningStageCompleted = $this->planningStageCompletionService->syncStageCompletionStatus(
                $productionPlanningId,
                $modelStageId,
                $wipLabelId
            );

            // [Kiran-Designx | 2026-07-17] Backend auto MQTT print when print is next pending station
            $this->pendingPrintDispatchService->dispatchIfPrintIsNext($wipLabel, $modelStageId);

            return response()->json([
                'status' => 'success',
                'message' => 'All MQTT validations passed successfully',
                'is_stage_completed' => $isPlanningStageCompleted,
            ], 200);
        } catch (\Exception $e) {
            return ApiResponse::error($e->getMessage(), 500);
        }
    }

    // Print action handler moved to StationValidationController.

    /**
     * Accepts either:
     * - payload_json: { ... }
     * - payload_json: [{ ... }]
     *
     * @return array<string, mixed>|null
     */
    private function normalizePayloadJson(mixed $rawPayload): ?array
    {
        if (is_string($rawPayload)) {
            $decoded = json_decode($rawPayload, true);
            if (json_last_error() === JSON_ERROR_NONE) {
                $rawPayload = $decoded;
            } else {
                return null;
            }
        }

        if (!is_array($rawPayload)) {
            return null;
        }

        if (array_key_exists('production_planning_id', $rawPayload)) {
            return $rawPayload;
        }

        // If frontend posts payload_json as an array with a single object,
        // normalize it to that first object for validation/processing.
        if (isset($rawPayload[0]) && is_array($rawPayload[0])) {
            return $rawPayload[0];
        }

        return null;
    }

    private function evaluateRule($operator, $actual, $ruleValue, $minValue, $maxValue): bool
    {
        if ($operator === 'between') {
            if (is_null($actual) || is_null($minValue) || is_null($maxValue)) {
                return false;
            }
            return (float) $actual >= (float) $minValue && (float) $actual <= (float) $maxValue;
        }

        if (is_null($actual)) {
            return false;
        }

        return match ($operator) {
            '==' => (string) $actual === (string) $ruleValue,
            '!=' => (string) $actual !== (string) $ruleValue,
            '>' => (float) $actual > (float) $ruleValue,
            '>=' => (float) $actual >= (float) $ruleValue,
            '<' => (float) $actual < (float) $ruleValue,
            '<=' => (float) $actual <= (float) $ruleValue,
            default => false,
        };
    }

    private function getTraceMapsForStageContext(int $productionPlanningId, mixed $modelStageId, mixed $stageId): Collection
    {
        $query = ProductionPlanningTraceMap::query()
            ->where('production_planning_id', $productionPlanningId);

        if (!empty($modelStageId)) {
            $query->where('model_stage_id', (int) $modelStageId);
        } elseif (!empty($stageId)) {
            $query->where('stage_id', (int) $stageId);
        } else {
            return collect();
        }

        return $query->orderBy('id')->get();
    }

    private function stageUsesMqttValidation(Collection $records): bool
    {
        $first = $records->first();

        return $first !== null
            && strtolower((string) ($first->stage_validation_type ?? '')) === 'mqtt';
    }

    private function orderedMqttRules(Collection $traceMaps): array
    {
        $ordered = [];
        foreach ($traceMaps->sortBy('id')->values() as $traceMap) {
            if (!in_array((string) ($traceMap->check_type ?? ''), ['mqtt', 'rule'], true)) {
                continue;
            }
            $decoded = $traceMap->rules_json;
            if (is_string($decoded)) {
                $decoded = json_decode($decoded, true);
            }
            $rules = is_array($decoded) ? ($decoded['rules'] ?? []) : [];
            foreach ($rules as $rule) {
                if (!is_array($rule)) {
                    continue;
                }
                $parameterKey = (string) ($rule['parameter_key'] ?? '');
                if ($parameterKey === '') {
                    continue;
                }
                $ordered[] = [
                    'id' => isset($rule['id']) ? (int) $rule['id'] : null,
                    'rule_name' => (string) ($rule['name'] ?? $parameterKey),
                ];
            }
        }

        return $ordered;
    }

    private function buildMqttPublishContext(Request $request, Collection $records, array $orderedMqttRules): array
    {
        $planningId = (int) $request->production_planning_id;
        $planning = ProductionPlanning::with('line:id,line_code')->find($planningId);

        $first = $records->first();
        $modelStageId = (int) ($first->model_stage_id ?? $request->model_stage_id ?? 0);
        $lineId = (int) ($first->line_id ?? $planning?->line_id ?? 0);
        $lineCode = (string) ($first->line_code ?? $planning?->line?->line_code ?? $lineId);
        $stageCode = trim((string) ($first->stage_code ?? ''));

        $wipLabelId = (int) ($request->wip_label_id ?? 0);
        $wipCode = '';
        if ($wipLabelId > 0) {
            $wipCode = (string) (WipLabel::query()->whereKey($wipLabelId)->value('wip_code') ?? '');
        }
        $productionModelData = null;
        if ((int) ($first->production_model_id ?? 0) > 0) {
            $productionModelData = [
                'id' => (int) $first->production_model_id,
                'material_type' => $first->model_material_type,
                'base_code' => $first->model_base_code,
                'erp_code' => $first->model_erp_code,
                'kit_number' => $first->model_kit_number,
                'inverter_code' => $first->model_inverter_code,
                'ac_type_code' => $first->model_ac_type_code,
                'model_code_rating' => $first->model_code_rating,
                'item_no' => $first->model_item_no,
                'model_code' => $first->model_code,
                'wip_prefix' => $first->wip_prefix,
                'brand_id' => $first->model_brand_id !== null ? (int) $first->model_brand_id : null,
                'brand_name' => null,
            ];
        }

        // planning-scan/send-mqtt-rules: topic must be trace/validate/{line_code}/{stage_code},
        // never trace/{stage_name}/... (hardware subscribes on fixed "validate" segment).
        $mqttTopicStageSegment = 'validate';

        return [
            'prefix' => (string) config('mqtt.topic_prefix', 'trace'),
            'stage' => $mqttTopicStageSegment,
            'stage_name' => $mqttTopicStageSegment,
            'line_code' => trim($lineCode) !== '' ? trim($lineCode) : (string) $lineId,
            'stage_code' => $stageCode,
            'line_id' => $lineId,
            'production_planning_id' => $planningId,
            'model_stage_id' => $modelStageId,
            'wip_code' => $wipCode,
            'id' => $planningId,
            'wip_label_id' => $wipLabelId,
            'production_model_data' => $productionModelData,
            'rules' => array_values(array_map(fn (array $r) => [
                'id' => $r['id'],
                'rule_name' => $r['rule_name'],
                'actual_value' => '',
            ], $orderedMqttRules)),
        ];
    }

    private function mqttPublishDebug(array $mqttResult): array
    {
        $publish = is_array($mqttResult['publish'] ?? null) ? $mqttResult['publish'] : [];

        return [
            'topic' => isset($publish['topic']) && $publish['topic'] !== '' ? (string) $publish['topic'] : null,
            'payload_json' => isset($publish['payload_json']) && $publish['payload_json'] !== '' ? (string) $publish['payload_json'] : null,
            'qos' => isset($publish['qos']) ? (int) $publish['qos'] : null,
            'skipped' => (bool) ($publish['skipped'] ?? true),
            'skip_reason' => isset($publish['skip_reason']) && $publish['skip_reason'] !== ''
                ? (string) $publish['skip_reason']
                : null,
        ];
    }

    private function persistMqttValidationCheck(
        int $wipLabelId,
        int $productionPlanningId,
        int $modelStageId,
        ?int $stageId,
        ?int $traceMapId,
        int $ruleId,
        string $ruleName,
        bool $passed,
        mixed $actualValue,
        ?string $reason
    ): void {
        $referenceKey = $ruleId > 0
            ? 'mqtt:' . $ruleId
            : 'mqtt:' . $modelStageId . ':' . strtolower(trim($ruleName));

        $attributes = [
            'production_planning_id' => $productionPlanningId,
            'stage_id' => $stageId,
            'trace_map_id' => $traceMapId,
            'parameter_key' => $ruleName,
            'status' => $passed
                ? WipLabelStageCheck::STATUS_PASSED
                : WipLabelStageCheck::STATUS_FAILED,
            'actual_value' => is_scalar($actualValue) || $actualValue instanceof \Stringable
                ? (string) $actualValue
                : json_encode($actualValue),
            // [Kiran-Designx | 2026-07-23] Always store failure reason on mqtt stage-check row
            'reason' => $passed ? null : $reason,
            'validated_by' => auth()->id(),
            'validated_at' => now(),
        ];

        $check = WipLabelStageCheck::query()
            ->where('wip_label_id', $wipLabelId)
            ->where('model_stage_id', $modelStageId)
            ->where('check_type', 'mqtt')
            ->where('reference_key', $referenceKey)
            ->first();

        // [Kiran-Designx | 2026-07-23] Update existing mqtt row only — never create a new stage-check here
        if (! $check) {
            return;
        }

        $check->update($attributes);

        $this->stageCheckAttemptService->recordAttempt(
            $check,
            $passed
                ? WipLabelStageCheckAttempt::RESULT_PASSED
                : WipLabelStageCheckAttempt::RESULT_FAILED,
            [
                'actual_value' => $actualValue,
                'expected_value_snapshot' => $check->expected_value,
                'failure_reason' => $passed ? null : $reason,
                'payload_json' => [
                    'rule_id' => $ruleId,
                    'rule_name' => $ruleName,
                    'parameter_key' => $ruleName,
                ],
            ]
        );
    }

    // [Kiran-Designx | 2026-07-23] Automatic MQTT machine-data-not-found: update existing mqtt rows only
    private function markExistingMqttChecksFailed(
        int $wipLabelId,
        int $productionPlanningId,
        int $modelStageId,
        string $reason
    ): void {
        $checks = WipLabelStageCheck::query()
            ->where('wip_label_id', $wipLabelId)
            ->where('production_planning_id', $productionPlanningId)
            ->where('model_stage_id', $modelStageId)
            ->where('check_type', 'mqtt')
            ->get();

        foreach ($checks as $check) {
            $check->forceFill([
                'status' => WipLabelStageCheck::STATUS_FAILED,
                'reason' => $reason,
                'validated_at' => now(),
                'validated_by' => auth()->id(),
            ])->save();

            // [Kiran-Designx | 2026-07-23] Attempt row so Daily Production Logs Reason column has failure_reason
            $this->stageCheckAttemptService->recordAttempt(
                $check->fresh() ?? $check,
                WipLabelStageCheckAttempt::RESULT_FAILED,
                [
                    'failure_reason' => $reason,
                    'payload_json' => ['phase' => 'mqtt_validation_automatic'],
                ]
            );
        }
    }

    /**
     * @return array<int, array{trace_map_id:int|null, stage_id:int|null}>
     */
    private function traceMapRuleMetaById(Collection $traceMaps): array
    {
        $meta = [];

        foreach ($traceMaps as $traceMap) {
            $decoded = $traceMap->rules_json;
            if (is_string($decoded)) {
                $decoded = json_decode($decoded, true);
            }
            $rules = is_array($decoded) ? ($decoded['rules'] ?? []) : [];
            foreach ($rules as $rule) {
                $ruleId = (int) ($rule['id'] ?? 0);
                if ($ruleId <= 0) {
                    continue;
                }
                if (!array_key_exists($ruleId, $meta)) {
                    $meta[$ruleId] = [
                        'trace_map_id' => isset($traceMap->id) ? (int) $traceMap->id : null,
                        'stage_id' => isset($traceMap->stage_id) ? (int) $traceMap->stage_id : null,
                    ];
                }
            }
        }

        return $meta;
    }

    private function respondIfChecklistNotReadyForScan(WipLabel $wipLabel, int $modelStageId): ?\Illuminate\Http\JsonResponse
    {
        $result = $this->checklistReadinessService->ensureReadyForScan(
            (int) $wipLabel->production_planning_id,
            (int) $wipLabel->id,
            $modelStageId
        );

        if ($result['ready'] ?? true) {
            return null;
        }

        return ApiResponse::error(
            (string) ($result['message'] ?? WipLabelChecklistReadinessService::NOT_READY_MESSAGE),
            422,
            [
                'code' => $result['code'] ?? 'STATIONS_NOT_READY',
                'stations_ready' => false,
                'stations_generation_attempted' => (bool) ($result['stations_generation_attempted'] ?? true),
            ]
        );
    }

    // [Kiran-Designx | 2026-07-14] Automatic MQTT validation against external_machine_data (wip_code + stage_code)
    private function validateMqttFromExternalMachineData(
        Request $request,
        Collection $traceMaps,
        WipLabel $wipLabel
    ): \Illuminate\Http\JsonResponse {
        $productionPlanningId = (int) $request->production_planning_id;
        $modelStageId = (int) $request->model_stage_id;
        $wipLabelId = (int) $wipLabel->id;
        $wipCode = trim((string) ($wipLabel->wip_code ?? ''));
        $stageCode = trim((string) ($traceMaps->first()->stage_code ?? ''));

        if ($wipCode === '' || $stageCode === '') {
            // [Kiran-Designx | 2026-07-23] Automatic MQTT: persist machine-data-not-found on existing mqtt rows
            $this->markExistingMqttChecksFailed(
                $wipLabelId,
                $productionPlanningId,
                $modelStageId,
                self::MACHINE_DATA_NOT_FOUND_MESSAGE
            );

            return ApiResponse::error(self::MACHINE_DATA_NOT_FOUND_MESSAGE, 422, [
                'code' => 'MACHINE_DATA_NOT_FOUND',
                'validation_mode' => ModelStage::MQTT_VALIDATION_TYPE_AUTOMATIC,
            ]);
        }

        // [Kiran-Designx | 2026-07-22] Match stage_code as an exact value OR as one entry inside a
        // comma-separated list (e.g. stage_code stored as "9,10" must still match $stageCode = "9")
        $externalRecord = ExternalMachineData::query()
            ->where('wip_code', $wipCode)
            ->whereRaw('FIND_IN_SET(?, REPLACE(stage_code, " ", "")) > 0', [$stageCode])
            ->orderByDesc('id')
            ->first();

        if (! $externalRecord) {
            $this->markExistingMqttChecksFailed(
                $wipLabelId,
                $productionPlanningId,
                $modelStageId,
                self::MACHINE_DATA_NOT_FOUND_MESSAGE
            );

            return ApiResponse::error(self::MACHINE_DATA_NOT_FOUND_MESSAGE, 422, [
                'code' => 'MACHINE_DATA_NOT_FOUND',
                'validation_mode' => ModelStage::MQTT_VALIDATION_TYPE_AUTOMATIC,
                'wip_code' => $wipCode,
                'stage_code' => $stageCode,
            ]);
        }

        $machineData = $externalRecord->machine_data;
        if (is_string($machineData)) {
            $decoded = json_decode($machineData, true);
            $machineData = json_last_error() === JSON_ERROR_NONE ? $decoded : null;
        }
        if (! is_array($machineData) || $machineData === []) {
            $this->markExistingMqttChecksFailed(
                $wipLabelId,
                $productionPlanningId,
                $modelStageId,
                self::MACHINE_DATA_NOT_FOUND_MESSAGE
            );

            return ApiResponse::error(self::MACHINE_DATA_NOT_FOUND_MESSAGE, 422, [
                'code' => 'MACHINE_DATA_NOT_FOUND',
                'validation_mode' => ModelStage::MQTT_VALIDATION_TYPE_AUTOMATIC,
                'wip_code' => $wipCode,
                'stage_code' => $stageCode,
            ]);
        }

        $definedRules = StageValidationRule::query()
            ->where('model_stage_id', $modelStageId)
            ->orderBy('id')
            ->get();

        if ($definedRules->isEmpty()) {
            // [Kiran-Designx | 2026-07-23] Automatic MQTT: any machine-validation error → status=3 + reason
            $this->markExistingMqttChecksFailed(
                $wipLabelId,
                $productionPlanningId,
                $modelStageId,
                'No MQTT rules found for this stage'
            );

            return ApiResponse::error('No MQTT rules found for this stage', 404);
        }

        $ruleMetaById = $this->traceMapRuleMetaById($traceMaps);
        $validatedRules = [];

        foreach ($definedRules as $definedRule) {
            $ruleId = (int) $definedRule->id;
            $parameterKey = trim((string) ($definedRule->parameter_key ?? ''));
            $ruleName = $parameterKey !== '' ? $parameterKey : ('Rule ' . $ruleId);
            $extracted = $this->extractMachineDataParameter($machineData, $parameterKey);

            if ($parameterKey === '' || ! ($extracted['found'] ?? false)) {
                $errorMessage =
                    'MQTT validation failed for rule ' . $ruleName . ': parameter not found in machine data';
                $this->persistMqttValidationCheck(
                    $wipLabelId,
                    $productionPlanningId,
                    $modelStageId,
                    $ruleMetaById[$ruleId]['stage_id'] ?? null,
                    $ruleMetaById[$ruleId]['trace_map_id'] ?? null,
                    $ruleId,
                    $ruleName,
                    false,
                    null,
                    $errorMessage
                );

                return ApiResponse::error(
                    $errorMessage,
                    422,
                    [
                        'code' => 'MQTT_PARAMETER_NOT_FOUND',
                        'validation_mode' => ModelStage::MQTT_VALIDATION_TYPE_AUTOMATIC,
                        'failed_rule' => [
                            'rule_name' => $ruleName,
                            'expected_value' => $definedRule->rule_operator === 'between'
                                ? [
                                    'min' => $definedRule->rule_min_value,
                                    'max' => $definedRule->rule_max_value,
                                ]
                                : $definedRule->rule_value,
                            'actual_value' => null,
                        ],
                    ]
                );
            }

            $actualValue = $extracted['value'];
            $passed = $this->evaluateRule(
                (string) ($definedRule->rule_operator ?? '=='),
                $actualValue,
                $definedRule->rule_value,
                $definedRule->rule_min_value,
                $definedRule->rule_max_value
            );

            $errorMessage = 'MQTT validation failed for rule ' . $ruleName;
            $failureReason = $passed ? null : $errorMessage;
            $this->persistMqttValidationCheck(
                $wipLabelId,
                $productionPlanningId,
                $modelStageId,
                $ruleMetaById[$ruleId]['stage_id'] ?? null,
                $ruleMetaById[$ruleId]['trace_map_id'] ?? null,
                $ruleId,
                $ruleName,
                $passed,
                $actualValue,
                $failureReason
            );

            if (! $passed) {
                return ApiResponse::error(
                    $errorMessage,
                    422,
                    [
                        'code' => 'MQTT_VALIDATION_FAILED',
                        'validation_mode' => ModelStage::MQTT_VALIDATION_TYPE_AUTOMATIC,
                        'failed_rule' => [
                            'rule_name' => $ruleName,
                            'expected_value' => $definedRule->rule_operator === 'between'
                                ? [
                                    'min' => $definedRule->rule_min_value,
                                    'max' => $definedRule->rule_max_value,
                                ]
                                : $definedRule->rule_value,
                            'actual_value' => $actualValue,
                        ],
                    ]
                );
            }

            $validatedRules[] = [
                'id' => $ruleId,
                'rule_name' => $ruleName,
                'actual_value' => is_scalar($actualValue) || $actualValue instanceof \Stringable
                    ? (string) $actualValue
                    : json_encode($actualValue),
            ];
        }

        $isPlanningStageCompleted = $this->planningStageCompletionService->syncStageCompletionStatus(
            $productionPlanningId,
            $modelStageId,
            $wipLabelId
        );

        // [Kiran-Designx | 2026-07-17] Backend auto MQTT print when print is next pending station
        $this->pendingPrintDispatchService->dispatchIfPrintIsNext($wipLabel, $modelStageId);

        return ApiResponse::success([
            'validation_mode' => ModelStage::MQTT_VALIDATION_TYPE_AUTOMATIC,
            'wip_code' => $wipCode,
            'stage_code' => $stageCode,
            'is_stage_completed' => $isPlanningStageCompleted,
            'rules' => $validatedRules,
        ], 'All MQTT validations passed successfully');
    }

    /**
     * Locate a configured MQTT parameter inside machine_data JSON (top-level, case-insensitive, or nested).
     *
     * @param  array<string, mixed>  $machineData
     * @return array{found: bool, value: mixed}
     */
    private function extractMachineDataParameter(array $machineData, string $parameterKey): array
    {
        $parameterKey = trim($parameterKey);
        if ($parameterKey === '') {
            return ['found' => false, 'value' => null];
        }

        if (array_key_exists($parameterKey, $machineData)) {
            return ['found' => true, 'value' => $machineData[$parameterKey]];
        }

        foreach ($machineData as $key => $value) {
            if (strcasecmp((string) $key, $parameterKey) === 0) {
                return ['found' => true, 'value' => $value];
            }
        }

        foreach ($machineData as $value) {
            if (! is_array($value)) {
                continue;
            }
            $nested = $this->extractMachineDataParameter($value, $parameterKey);
            if ($nested['found']) {
                return $nested;
            }
        }

        return ['found' => false, 'value' => null];
    }
}

