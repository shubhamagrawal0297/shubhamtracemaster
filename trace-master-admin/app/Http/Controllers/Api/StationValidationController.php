<?php

namespace App\Http\Controllers\Api;

use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\CustomerLabel;
use App\Models\ModelStagePrintConfig;
use App\Models\ModelStagePart;
use App\Models\Part;
use App\Models\PrintingMaster;
use App\Models\ProductionPlanningStage;
use App\Models\ProductionPlanningTraceMap;
use App\Models\IssueType;
use App\Models\WipLabel;
use App\Models\WipLabelUnload;
use App\Models\WipLabelStageCheck;
use App\Models\WipLabelStageCheckAttempt;
use App\Services\MqttPendingPrintDispatchService;
use App\Services\MqttPrintNomenclatureService;
use App\Services\MqttStageChecksService;
use App\Services\PlanningStageCompletionService;
use App\Services\WipLabelChecklistReadinessService;
use App\Services\WipLabelJourneyService;
use App\Services\WipLabelStageCheckAttemptService;
use App\Services\WipLabelStageCheckTypeResolver;
use App\Support\PrintStageReuseSupport;
use App\Support\WipPrintStageCheckKeys;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class StationValidationController extends Controller
{
    protected WipLabelStageCheckTypeResolver $wipLabelStageCheckTypeResolver;
    protected PlanningStageCompletionService $planningStageCompletionService;
    protected WipLabelJourneyService $wipLabelJourneyService;
    protected MqttStageChecksService $mqttStageChecksService;
    protected MqttPrintNomenclatureService $mqttPrintNomenclatureService;
    protected WipLabelStageCheckAttemptService $stageCheckAttemptService;
    protected WipLabelChecklistReadinessService $checklistReadinessService;
    // [Kiran-Designx | 2026-07-17] Backend auto-print when print is next pending station
    protected MqttPendingPrintDispatchService $pendingPrintDispatchService;

    public function __construct(
        WipLabelStageCheckTypeResolver $wipLabelStageCheckTypeResolver,
        PlanningStageCompletionService $planningStageCompletionService,
        WipLabelJourneyService $wipLabelJourneyService,
        MqttStageChecksService $mqttStageChecksService,
        MqttPrintNomenclatureService $mqttPrintNomenclatureService,
        WipLabelStageCheckAttemptService $stageCheckAttemptService,
        WipLabelChecklistReadinessService $checklistReadinessService,
        MqttPendingPrintDispatchService $pendingPrintDispatchService
    ) {
        $this->wipLabelStageCheckTypeResolver = $wipLabelStageCheckTypeResolver;
        $this->planningStageCompletionService = $planningStageCompletionService;
        $this->wipLabelJourneyService = $wipLabelJourneyService;
        $this->mqttStageChecksService = $mqttStageChecksService;
        $this->mqttPrintNomenclatureService = $mqttPrintNomenclatureService;
        $this->stageCheckAttemptService = $stageCheckAttemptService;
        $this->checklistReadinessService = $checklistReadinessService;
        $this->pendingPrintDispatchService = $pendingPrintDispatchService;
    }

    public function wipScan(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'production_planning_id' => 'required|exists:production_plannings,id',
                'model_stage_id' => 'required|integer',
                'stage_id' => 'required|integer',
                'wip_code' => 'required|string',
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

            $modelStageId = (int) ($request->model_stage_id ?? $traceMaps->first()->model_stage_id);
            $stageId = (int) ($request->stage_id ?? $traceMaps->first()->stage_id);

            $wipLabel = WipLabel::query()
                ->where('production_planning_id', (int) $request->production_planning_id)
                ->where('wip_code', (string) $request->wip_code)
                ->first();
            if (! $wipLabel) {
                return ApiResponse::error("WIP label not found for this planning", 404);
            }
            if ($this->isWipLabelUnloaded($wipLabel)) {
                return ApiResponse::error('Scanned WIP label is unloaded and cannot be scanned on any stage.', 422);
            }

            $earliestIncompleteStage = $this->wipLabelJourneyService
                ->resolveEarliestIncompleteActiveModelStageForLabel(
                    (int) $request->production_planning_id,
                    (int) $wipLabel->id,
                    $modelStageId
                );
            if ($earliestIncompleteStage !== null) {
                $stageName = $earliestIncompleteStage['stage_name'];

                return ApiResponse::error(
                    "This WIP label must be fully completed in the {$stageName} stage before it can be scanned here.",
                    422,
                    [
                        'pending_stage_name' => $stageName,
                    ]
                );
            }

            $checklistGuard = $this->respondIfChecklistNotReadyForScan($wipLabel, $modelStageId);
            if ($checklistGuard !== null) {
                return $checklistGuard;
            }

            $resolvedWipCheckType = $this->wipLabelStageCheckTypeResolver->resolveForModelStageId($modelStageId);
            $resolvedWipReferenceKey = $this->wipLabelStageCheckTypeResolver->referenceKeyForModelStageId($modelStageId);
            $alreadyScanned = ! $resolvedWipCheckType || ! $resolvedWipReferenceKey
                ? false
                : WipLabelStageCheck::query()
                    ->where('production_planning_id', (int) $request->production_planning_id)
                    ->where('wip_label_id', (int) $wipLabel->id)
                    ->where('model_stage_id', $modelStageId)
                    ->where('check_type', $resolvedWipCheckType)
                    ->where('reference_key', $resolvedWipReferenceKey)
                    ->whereIn('status', [
                        WipLabelStageCheck::STATUS_PASSED,
                        WipLabelStageCheck::STATUS_BYPASS,
                    ])
                    ->exists();

            if ($alreadyScanned) {
                if ($this->areAllStationsCompleteForLabel(
                    (int) $request->production_planning_id,
                    (int) $wipLabel->id,
                    $modelStageId
                )) {
                    return ApiResponse::error(
                        'This WIP label is already scanned',
                        422,
                        [
                            'already_scanned' => true,
                            'all_stations_complete' => true,
                            'wip_code' => $wipLabel->wip_code,
                            'wip_label_id' => (int) $wipLabel->id,
                        ]
                    );
                }

                $isPlanningStageCompleted = $this->planningStageCompletionService->syncStageCompletionStatus(
                    (int) $request->production_planning_id,
                    $modelStageId,
                    (int) $wipLabel->id
                );

                return ApiResponse::success([
                    'is_valid' => true,
                    'is_stage_completed' => $isPlanningStageCompleted,
                    'already_scanned' => true,
                    'all_stations_complete' => false,
                    'wip_code' => $wipLabel->wip_code,
                    'wip_label_id' => $wipLabel->id,
                    'results' => [[
                        'trace_map_id' => null,
                        'check_type' => 'wip_label',
                        'result' => 'pass',
                        'reason' => null,
                    ]],
                    'process_list' => $this->buildProcessList(
                        (int) $request->production_planning_id,
                        $traceMaps,
                        $wipLabel->wip_code
                    ),
                ], 'WIP scan validated successfully');
            }

            $this->persistWipLabelCheckResult($wipLabel, $modelStageId, $stageId, true);
            $isPlanningStageCompleted = $this->planningStageCompletionService->syncStageCompletionStatus(
                (int) $request->production_planning_id,
                $modelStageId,
                (int) $wipLabel->id
            );

            // [Kiran-Designx | 2026-07-17] Backend auto MQTT print when print is next pending station
            $this->pendingPrintDispatchService->dispatchIfPrintIsNext($wipLabel, $modelStageId);

            return ApiResponse::success([
                'is_valid' => true,
                'is_stage_completed' => $isPlanningStageCompleted,
                'already_scanned' => $alreadyScanned,
                'wip_code' => $wipLabel->wip_code,
                'wip_label_id' => $wipLabel->id,
                'results' => [[
                    'trace_map_id' => null,
                    'check_type' => 'wip_label',
                    'result' => 'pass',
                    'reason' => null,
                ]],
                'process_list' => $this->buildProcessList(
                    (int) $request->production_planning_id,
                    $traceMaps,
                    $wipLabel->wip_code
                ),
            ], 'WIP scan validated successfully');
        } catch (\Exception $e) {
            return ApiResponse::error($e->getMessage(), 500);
        }
    }

    /**
     * Operator verifies a label printed at an earlier model stage (see {@see WipLabelStageCheck}
     * check_type previous_label_scan) by matching the scan to the passed print check's actual_value.
     */
    public function priorLabelScan(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'production_planning_id' => 'required|exists:production_plannings,id',
                'model_stage_id' => 'required|integer',
                'stage_id' => 'required|integer',
                'wip_label_id' => 'nullable|integer|exists:wip_labels,id',
                'station_id' => 'nullable|integer|exists:wip_label_stage_checks,id',
                'label_code' => 'required|string',
            ]);

            if ($validator->fails()) {
                return ApiResponse::error(
                    $validator->errors()->first(),
                    422,
                    $validator->errors()
                );
            }

            $productionPlanningId = (int) $request->production_planning_id;
            $modelStageId = (int) $request->model_stage_id;
            $wipLabelId = $request->filled('wip_label_id') ? (int) $request->wip_label_id : null;
            $stationId = $request->filled('station_id') ? (int) $request->station_id : null;
            $scanned = trim((string) $request->label_code);

            $resolvedCheck = null;

            if ($wipLabelId === null && $stationId === null) {
                $wipLabelIds = WipLabelStageCheck::query()
                    ->where('production_planning_id', $productionPlanningId)
                    ->whereRaw('LOWER(TRIM(actual_value)) = ?', [strtolower($scanned)])
                    ->where('check_type', 'print')
                    ->whereNotNull('wip_label_id')
                    ->pluck('wip_label_id')
                    ->map(fn ($id) => (int) $id)
                    ->unique()
                    ->values()
                    ->all();

                if ($wipLabelIds === []) {
                    return ApiResponse::error('Scanned label is not mapped to any WIP label for this planning.', 422);
                }

                $priorCandidates = WipLabelStageCheck::query()
                    ->where('production_planning_id', $productionPlanningId)
                    ->where('model_stage_id', $modelStageId)
                    ->where('check_type', WipLabelStageCheck::CHECK_TYPE_PREVIOUS_LABEL_SCAN)
                    ->whereIn('wip_label_id', $wipLabelIds)
                    ->orderBy('source_model_stage_id')
                    ->orderBy('id')
                    ->get();

                $resolvedCheck = $this->resolvePriorLabelStationFromCandidates($priorCandidates, $productionPlanningId, $scanned);

                if (! $resolvedCheck) {
                    return ApiResponse::error('Prior-label station could not be resolved for this stage.', 422);
                }

                $wipLabelId = (int) $resolvedCheck->wip_label_id;
                $stationId = (int) $resolvedCheck->id;
            }

            if ($stationId === null && $wipLabelId === null) {
                return ApiResponse::error('WIP label and prior-label station are required', 422);
            }

            $check = null;
            if ($stationId !== null) {
                $check = WipLabelStageCheck::query()->find($stationId);
                if (! $check || $check->check_type !== WipLabelStageCheck::CHECK_TYPE_PREVIOUS_LABEL_SCAN) {
                    return ApiResponse::error('Invalid prior-label station', 404);
                }
            }

            if ($check && ((int) $check->production_planning_id !== $productionPlanningId
                || (int) $check->model_stage_id !== $modelStageId)) {
                return ApiResponse::error('Prior-label check does not match this scan context', 422);
            }

            if ($check && $wipLabelId === null) {
                $wipLabelId = (int) $check->wip_label_id;
            }

            if ($check && $wipLabelId !== null && (int) $check->wip_label_id !== $wipLabelId) {
                return ApiResponse::error('Prior-label check does not match this scan context', 422);
            }

            if ($check === null && $wipLabelId !== null) {
                $check = WipLabelStageCheck::query()
                    ->where('production_planning_id', $productionPlanningId)
                    ->where('model_stage_id', $modelStageId)
                    ->where('wip_label_id', $wipLabelId)
                    ->where('check_type', WipLabelStageCheck::CHECK_TYPE_PREVIOUS_LABEL_SCAN)
                    ->orderBy('id')
                    ->first();
            }

            if ($check === null && $resolvedCheck !== null) {
                $check = $resolvedCheck;
            }

            if (! $check || $check->check_type !== WipLabelStageCheck::CHECK_TYPE_PREVIOUS_LABEL_SCAN) {
                return ApiResponse::error('Invalid prior-label station', 404);
            }

            if ((int) $check->production_planning_id !== $productionPlanningId
                || (int) $check->model_stage_id !== $modelStageId
                || (int) $check->wip_label_id !== $wipLabelId) {
                return ApiResponse::error('Prior-label check does not match this scan context', 422);
            }

            $wipLabel = WipLabel::query()
                ->where('id', $wipLabelId)
                ->where('production_planning_id', $productionPlanningId)
                ->first();
            if (! $wipLabel) {
                return ApiResponse::error('WIP label not found for this planning', 404);
            }
            if ($this->isWipLabelUnloaded($wipLabel)) {
                return ApiResponse::error('Scanned WIP label is unloaded and cannot be scanned on any stage.', 422);
            }

            $earliestIncompleteStage = $this->wipLabelJourneyService
                ->resolveEarliestIncompleteActiveModelStageForLabel(
                    $productionPlanningId,
                    (int) $wipLabel->id,
                    $modelStageId
                );
            if ($earliestIncompleteStage !== null) {
                $stageName = $earliestIncompleteStage['stage_name'];

                return ApiResponse::error(
                    "Complete all stations at the {$stageName} stage before scanning this label.",
                    422,
                    [
                        'pending_stage_name' => $stageName,
                    ]
                );
            }

            $checklistGuard = $this->respondIfChecklistNotReadyForScan($wipLabel, $modelStageId);
            if ($checklistGuard !== null) {
                return $checklistGuard;
            }

            $traceMaps = $this->getTraceMapsForStageContext(
                $productionPlanningId,
                $modelStageId,
                $request->stage_id
            );
            if ($traceMaps->isEmpty()) {
                return ApiResponse::error('No checks found for provided stage context', 404);
            }

            if (WipLabelStageCheck::isPassEquivalent((int) $check->status)) {
                if ($this->areAllStationsCompleteForLabel(
                    $productionPlanningId,
                    (int) $wipLabel->id,
                    $modelStageId
                )) {
                    return ApiResponse::error(
                        'This customer label is already scanned',
                        422,
                        [
                            'already_scanned' => true,
                            'already_verified' => true,
                            'all_stations_complete' => true,
                            'label_code' => $scanned,
                            'wip_code' => $wipLabel->wip_code,
                            'wip_label_id' => (int) $wipLabel->id,
                        ]
                    );
                }

                return ApiResponse::success([
                    'is_valid' => true,
                    'already_verified' => true,
                    'already_scanned' => true,
                    'all_stations_complete' => false,
                    'wip_code' => $wipLabel->wip_code,
                    'wip_label_id' => $wipLabel->id,
                    'process_list' => $this->buildProcessList(
                        $productionPlanningId,
                        $traceMaps,
                        $wipLabel->wip_code
                    ),
                ], 'Label scan already verified');
            }

            $printCheck = $this->printCheckForPriorLabelStation($productionPlanningId, $wipLabelId, $check);
            if ($printCheck === null) {
                return ApiResponse::error('Could not resolve print station for the prior stage', 422);
            }

            if (! $printCheck || ! WipLabelStageCheck::isPassEquivalent((int) $printCheck->status)) {
                return ApiResponse::error(
                    'Complete printing at the prior stage before scanning this label.',
                    422
                );
            }

            $expected = trim((string) ($printCheck->actual_value ?? ''));
            $isMatch = $expected !== '' && strcasecmp($expected, $scanned) === 0;
            if (! $isMatch) {
                $this->stageCheckAttemptService->recordAttempt(
                    $check,
                    WipLabelStageCheckAttempt::RESULT_FAILED,
                    [
                        'actual_value' => $scanned,
                        'expected_value_snapshot' => $expected,
                        'failure_reason' => $expected === ''
                            ? 'No printed code at prior stage to match against.'
                            : 'Scanned label does not match the code printed at the prior stage.',
                    ]
                );
                return ApiResponse::error(
                    'Scanned label does not match the code printed at the prior stage.',
                    422
                );
            }

            $check->status = 2;
            $check->actual_value = $scanned;
            $check->validated_by = auth()->id();
            $check->validated_at = now();
            $check->save();

            // Mark the originating non-WIP customer label as scanned. The customer label is
            // keyed by `station_id` = the *source* print station's `wip_label_stage_checks.id`
            // (i.e. `$printCheck->id`), not the current prior-label check row.
            CustomerLabel::query()
                ->where('station_id', (int) $printCheck->id)
                ->update([
                    'status' => CustomerLabel::STATUS_SCANNED,
                    'scanned_at' => now(),
                    'scanned_at_model_stage_id' => $modelStageId,
                    'scanned_by' => auth()->id(),
                    'updated_at' => now(),
                ]);

            $this->stageCheckAttemptService->recordAttempt(
                $check,
                WipLabelStageCheckAttempt::RESULT_PASSED,
                [
                    'actual_value' => $scanned,
                    'expected_value_snapshot' => $expected,
                ]
            );

            $isPlanningStageCompleted = $this->planningStageCompletionService->syncStageCompletionStatus(
                $productionPlanningId,
                $modelStageId,
                (int) $wipLabel->id
            );

            // [Kiran-Designx | 2026-07-17] Backend auto MQTT print when print is next pending station
            $this->pendingPrintDispatchService->dispatchIfPrintIsNext($wipLabel, $modelStageId);

            return ApiResponse::success([
                'is_valid' => true,
                'already_verified' => false,
                'is_stage_completed' => $isPlanningStageCompleted,
                'wip_code' => $wipLabel->wip_code,
                'wip_label_id' => $wipLabel->id,
                'process_list' => $this->buildProcessList(
                    $productionPlanningId,
                    $traceMaps,
                    $wipLabel->wip_code
                ),
            ], 'Label scan verified');
        } catch (\Exception $e) {
            return ApiResponse::error($e->getMessage(), 500);
        }
    }

    /**
     * Part scan: rule evaluation uses only columns on the pending {@see ProductionPlanningTraceMap}
     * row from `production_planning_trace_maps` (see {@see validatePartScanAgainstTraceMap}).
     * The `parts` table is not loaded for validation. Other queries (WIP label, stage checks) are
     * only for workflow gates and persistence.
     */
    public function partScan(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'production_planning_id' => 'required|exists:production_plannings,id',
                'model_stage_id' => 'required|integer',
                'wip_label_id' => 'required|integer|exists:wip_labels,id',
                'stage_id' => 'required|integer',
                'part_code' => 'required|string',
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

            $modelStageId = (int) ($request->model_stage_id ?? $traceMaps->first()->model_stage_id);
            $wipLabel = WipLabel::query()
                ->where('id', (int) $request->wip_label_id)
                ->where('production_planning_id', (int) $request->production_planning_id)
                ->first();
            if (! $wipLabel) {
                return ApiResponse::error("WIP label not found for this planning", 404);
            }
            if ($this->isWipLabelUnloaded($wipLabel)) {
                return ApiResponse::error('Scanned WIP label is unloaded and cannot be scanned on any stage.', 422);
            }

            $checklistGuard = $this->respondIfChecklistNotReadyForScan($wipLabel, $modelStageId);
            if ($checklistGuard !== null) {
                return $checklistGuard;
            }

            if (! $this->wipLabelJourneyService->arePrimaryScanChecksPassedForLabel(
                (int) $wipLabel->id,
                $modelStageId
            )) {
                $pendingPriorLabel = WipLabelStageCheck::query()
                    ->where('production_planning_id', (int) $request->production_planning_id)
                    ->where('wip_label_id', (int) $wipLabel->id)
                    ->where('model_stage_id', $modelStageId)
                    ->where('check_type', WipLabelStageCheck::CHECK_TYPE_PREVIOUS_LABEL_SCAN)
                    ->whereNotIn('status', [
                        WipLabelStageCheck::STATUS_PASSED,
                        WipLabelStageCheck::STATUS_BYPASS,
                    ])
                    ->exists();

                return ApiResponse::error(
                    $pendingPriorLabel
                        ? 'Scan all prior-stage labels before part scan.'
                        : 'WIP label must be validated before part scan',
                    422
                );
            }

            $partChecks = $traceMaps->where('check_type', 'part')->values();
            if ($partChecks->isEmpty()) {
                return ApiResponse::error("No part checks found for this stage", 404);
            }

            $scannedPartCode = trim((string) $request->part_code);
            $matchedAlternatePartId = null;
            $nextPartCheck = $this->nextPendingPartTraceMap(
                $wipLabel,
                $partChecks,
                $modelStageId
            );
            if (! $nextPartCheck) {
                $isPlanningStageCompleted = $this->planningStageCompletionService->syncStageCompletionStatus(
                    (int) $request->production_planning_id,
                    $modelStageId,
                    (int) $wipLabel->id
                );
                return ApiResponse::success([
                    'is_valid' => true,
                    'is_stage_completed' => $isPlanningStageCompleted,
                    'wip_code' => $wipLabel->wip_code,
                    'wip_label_id' => $wipLabel->id,
                    'part_code' => $scannedPartCode,
                    'results' => [],
                    'process_list' => $this->buildProcessList(
                        (int) $request->production_planning_id,
                        $traceMaps,
                        $wipLabel->wip_code
                    ),
                ], 'All required parts are already validated');
            }

            if ($scannedPartCode === '') {
                $passed = false;
                $reason = 'Part code is required.';
            } else {
                $validation = $this->validatePartScanAgainstTraceMap($nextPartCheck, $scannedPartCode);
                $passed = $validation['passed'];
                $reason = $validation['reason'];
                $serializeRmFlag = (int) ($nextPartCheck->part_is_serialize_rm ?? 0);

                // [Kiran-Designx | 2026-07-03] Retry with alternate rules only when model_stage_parts has alternate_part_id set
                if (! $passed) {
                    $configuredAlternatePartId = $this->configuredAlternatePartIdForTraceMap($nextPartCheck);
                    if ($configuredAlternatePartId !== null) {
                        $alternateValidation = $this->validatePartScanAgainstAlternatePart(
                            $scannedPartCode,
                            $configuredAlternatePartId
                        );
                        if ($alternateValidation['passed']) {
                            $passed = true;
                            $reason = null;
                            $matchedAlternatePartId = $configuredAlternatePartId;
                            $serializeRmFlag = (int) ($alternateValidation['alternate_is_serialize_rm'] ?? 0);
                        }
                    }
                }

                if ($passed) {
                    $uniqueness = $this->ensureSerializedRmPartScanIsUnique(
                        (int) $request->production_planning_id,
                        (int) $wipLabel->id,
                        $nextPartCheck,
                        $scannedPartCode,
                        $serializeRmFlag,
                        $matchedAlternatePartId
                    );
                    $passed = $uniqueness['passed'];
                    $reason = $uniqueness['reason'];
                }
            }

            $this->persistStageCheckResult(
                $wipLabel,
                $nextPartCheck,
                'part',
                $passed,
                $reason,
                $scannedPartCode,
                null,
                null,
                $matchedAlternatePartId
            );

            if (! $passed) {
                return ApiResponse::error($reason, 422);
            }

            $isPlanningStageCompleted = $this->planningStageCompletionService->syncStageCompletionStatus(
                (int) $request->production_planning_id,
                $modelStageId,
                (int) $wipLabel->id
            );

            // [Kiran-Designx | 2026-07-17] Backend auto MQTT print when print is next pending station
            $this->pendingPrintDispatchService->dispatchIfPrintIsNext($wipLabel, $modelStageId);

            return ApiResponse::success([
                'is_valid' => true,
                'is_stage_completed' => $isPlanningStageCompleted,
                'wip_code' => $wipLabel->wip_code,
                'wip_label_id' => $wipLabel->id,
                'part_code' => $scannedPartCode,
                'results' => [[
                    'trace_map_id' => (int) $nextPartCheck->id,
                    'check_type' => 'part',
                    'part_id' => $nextPartCheck->part_id,
                    'result' => 'pass',
                    'reason' => null,
                ]],
                'process_list' => $this->buildProcessList(
                    (int) $request->production_planning_id,
                    $traceMaps,
                    $wipLabel->wip_code
                ),
            ], 'Part validation completed successfully.');
        } catch (\Exception $e) {
            return ApiResponse::error($e->getMessage(), 500);
        }
    }

    public function stationChecks(Request $request, int $production_planning_id)
    {
        try {
            $validator = Validator::make(
                array_merge($request->all(), ['production_planning_id' => $production_planning_id]),
                [
                    'production_planning_id' => 'required|exists:production_plannings,id',
                    'model_stage_id' => 'required|integer',
                    'wip_code' => 'nullable|string',
                ]
            );

            if ($validator->fails()) {
                return ApiResponse::error(
                    $validator->errors()->first(),
                    422,
                    $validator->errors()
                );
            }

            $modelStageId = (int) $request->model_stage_id;
            $traceMaps = ProductionPlanningTraceMap::query()
                ->where('production_planning_id', $production_planning_id)
                ->where('model_stage_id', $modelStageId)
                ->orderBy('id')
                ->get();

            if ($traceMaps->isEmpty()) {
                return ApiResponse::error('No station checks configured for this stage', 404);
            }

            $wipCodeRaw = $request->query('wip_code');
            $wipCode = is_string($wipCodeRaw) && trim($wipCodeRaw) !== ''
                ? trim($wipCodeRaw)
                : null;

            if ($wipCode !== null) {
                $labelExists = WipLabel::query()
                    ->where('production_planning_id', $production_planning_id)
                    ->where('wip_code', $wipCode)
                    ->exists();

                if (! $labelExists) {
                    return ApiResponse::error('WIP label not found for this planning', 404);
                }
            } else {
                $latestWipCode = WipLabel::query()
                    ->where('production_planning_id', $production_planning_id)
                    ->where('model_stage_id', $modelStageId)
                    ->orderByDesc('id')
                    ->value('wip_code');

                $wipCode = is_string($latestWipCode) && trim($latestWipCode) !== ''
                    ? trim($latestWipCode)
                    : null;
            }

            $processList = $this->buildProcessList(
                $production_planning_id,
                $traceMaps,
                $wipCode,
                true
            );
            $planningStageRow = ProductionPlanningStage::query()
                ->where('production_planning_id', $production_planning_id)
                ->where('model_stage_id', $modelStageId)
                ->first();
            $isStageCompleted = $planningStageRow !== null
                && (int) $planningStageRow->status === 2;

            $resolvedWipLabelId = null;
            if ($wipCode !== null) {
                $resolvedWipLabelId = WipLabel::query()
                    ->where('production_planning_id', $production_planning_id)
                    ->where('wip_code', $wipCode)
                    ->value('id');
            }

            return ApiResponse::success([
                'production_planning_id' => $production_planning_id,
                'model_stage_id' => $modelStageId,
                'wip_code' => $wipCode,
                'wip_label_id' => $resolvedWipLabelId ? (int) $resolvedWipLabelId : null,
                'is_stage_completed' => $isStageCompleted,
                'wip_station_complete' => $wipCode !== null
                    && $this->isWipStationProcessListFullyPassed($processList),
                'process_list' => $processList,
            ], 'Station checks fetched successfully');
        } catch (\Exception $e) {
            return ApiResponse::error($e->getMessage(), 500);
        }
    }

    /**
     * Operator scan page — send Zebra print job to MQTT (`trace/print/{line_code}/{stage_code}`).
     */
    public function mqttPrint(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'wip_label_id' => 'required|integer|exists:wip_labels,id',
                'model_stage_id' => 'required|integer',
                'production_planning_id' => 'required|exists:production_plannings,id',
                'station_id' => 'nullable|integer',
                'is_manual_reprint' => 'nullable|boolean',
            ]);

            if ($validator->fails()) {
                return ApiResponse::error(
                    $validator->errors()->first(),
                    422,
                    $validator->errors()
                );
            }

            $productionPlanningId = (int) $request->production_planning_id;
            $modelStageId = (int) $request->model_stage_id;
            $wipLabelId = (int) $request->wip_label_id;
            $isManualReprint = filter_var(
                $request->input('is_manual_reprint', false),
                FILTER_VALIDATE_BOOLEAN
            );

            $wipLabel = WipLabel::query()->find($wipLabelId);
            if (! $wipLabel) {
                return ApiResponse::error('WIP label not found', 404);
            }

            if ((int) $wipLabel->production_planning_id !== $productionPlanningId) {
                return ApiResponse::error('WIP label does not belong to this production planning.', 422);
            }

            $checklistGuard = $this->respondIfChecklistNotReadyForScan($wipLabel, $modelStageId);
            if ($checklistGuard !== null) {
                return $checklistGuard;
            }

            $traceMapBaseQuery = ProductionPlanningTraceMap::query()
                ->where('production_planning_id', $productionPlanningId)
                ->where('model_stage_id', $modelStageId)
                ->orderBy('stage_sequence')
                ->orderBy('id');

            $traceMaps = $traceMapBaseQuery->get();
            $firstMap = $traceMaps->first();
            if (! $firstMap) {
                return ApiResponse::error('No trace map configured for this planning and stage', 404);
            }

            $lineCode = trim((string) ($firstMap->line_code ?? ''));
            $stageCode = trim((string) ($firstMap->stage_code ?? ''));

            if ($lineCode === '' || $stageCode === '') {
                return ApiResponse::error('Trace map is missing line_code or stage_code for MQTT print topic', 422);
            }

            $isWipStage = (bool) ($firstMap->is_wip_stage ?? false);
            $printStationCheck = null;
            if ($request->filled('station_id')) {
                $printStationCheck = WipLabelStageCheck::query()->find((int) $request->station_id);
                if (! $printStationCheck) {
                    return ApiResponse::error('Print station check not found for station_id.', 404);
                }
                if ((int) $printStationCheck->wip_label_id !== $wipLabelId) {
                    return ApiResponse::error('station_id does not belong to this WIP label.', 422);
                }
                if ((int) $printStationCheck->production_planning_id !== $productionPlanningId) {
                    return ApiResponse::error('station_id does not match this production planning.', 422);
                }
                if ((int) $printStationCheck->model_stage_id !== $modelStageId) {
                    return ApiResponse::error('station_id does not match this model stage.', 422);
                }
                if ($printStationCheck->check_type !== 'print') {
                    return ApiResponse::error('station_id must reference a print station check row.', 422);
                }
            }

            if ($isWipStage) {
                // WIP labels are already generated by wip-generate/mqtt-wip-station generate APIs.
                // For WIP print, reuse the existing WIP code directly.
                $cssNo = (string) $wipLabel->wip_code;
            } else {
                if ($request->station_id === null || $request->station_id === '') {
                    return ApiResponse::error('station_id is required for non-WIP print stages.', 422);
                }
                try {
                    $reuseTargets = $printStationCheck !== null
                        ? PrintStageReuseSupport::reuseTargetsForPrintStation($printStationCheck, $traceMaps)
                        : null;

                    if ($reuseTargets !== null) {
                        $cssNo = $this->mqttPrintNomenclatureService->persistReusedCssNoForMqttPrint(
                            $wipLabel,
                            $printStationCheck,
                            $productionPlanningId,
                            (int) $reuseTargets['source_model_stage_id'],
                            (int) $reuseTargets['source_printing_master_id']
                        );
                    } else {
                        $cssNo = $this->mqttPrintNomenclatureService->generateAndPersistCssNoForMqttPrint(
                            $wipLabel,
                            $traceMaps,
                            $printStationCheck
                        );
                    }
                } catch (\Exception $e) {
                    $code = (int) $e->getCode();
                    // [Kiran-Designx | 2026-07-23] Persist fail reason on print station only (does not touch wip/part/mqtt rows)
                    if (
                        $printStationCheck instanceof WipLabelStageCheck
                        && (string) $printStationCheck->check_type === 'print'
                    ) {
                        $printStationCheck->forceFill([
                            'status' => WipLabelStageCheck::STATUS_FAILED,
                            'reason' => $e->getMessage(),
                            'validated_at' => now(),
                            'validated_by' => auth()->id(),
                        ])->save();
                        $this->stageCheckAttemptService->recordAttempt(
                            $printStationCheck->fresh(),
                            WipLabelStageCheckAttempt::RESULT_FAILED,
                            [
                                'failure_reason' => $e->getMessage(),
                                'payload_json' => ['phase' => 'cssno_generate_mqtt_print'],
                            ]
                        );
                    }

                    return ApiResponse::error($e->getMessage(), ($code >= 400 && $code < 600) ? $code : 422);
                }
            }

            $cssnoNomenclatureData = $this->mqttPrintNomenclatureService->buildCssnoNomenclatureDataForMqttPayload(
                $wipLabel,
                $traceMaps,
                $printStationCheck,
                $isWipStage,
                $cssNo
            );

            if (! $isManualReprint && $printStationCheck !== null) {
                // Atomic check-and-set: only the first concurrent request sets mqtt_print_sent = true.
                // If affected rows = 0, another request already claimed it → skip to prevent duplicate print.
                // [Kiran-Designx | 2026-07-27] Bump updated_at so SSE detects mqtt_print_sent and refreshes operator UI
                $claimed = DB::table('wip_label_stage_checks')
                    ->where('id', (int) $printStationCheck->id)
                    ->where('mqtt_print_sent', false)
                    ->update([
                        'mqtt_print_sent' => true,
                        'mqtt_print_sent_at' => now(),
                        'updated_at' => now(),
                    ]);

                if ($claimed === 0) {
                    $printStationCheck->refresh();

                    // [Kiran-Designx | 2026-08-13] Retry MQTT print if still pending and last send was > 15s ago
                    if (WipLabelStageCheck::isPassEquivalent((int) $printStationCheck->status)) {
                        return ApiResponse::success(
                            [
                                'skipped' => true,
                                'mqtt_print_sent' => true,
                                'wip_label_id' => $wipLabelId,
                                'station_id' => $request->filled('station_id') ? (int) $request->station_id : null,
                            ],
                            'This label has already been printed'
                        );
                    }

                    $sentAt = $printStationCheck->mqtt_print_sent_at;
                    $secondsSinceSent = $sentAt ? $sentAt->diffInSeconds(now()) : 16;

                    if (
                        (int) $printStationCheck->status === WipLabelStageCheck::STATUS_PENDING
                        && $secondsSinceSent <= 15
                    ) {
                        return ApiResponse::success(
                            [
                                'skipped' => true,
                                'mqtt_print_sent' => true,
                                'wip_label_id' => $wipLabelId,
                                'station_id' => $request->filled('station_id') ? (int) $request->station_id : null,
                            ],
                            'Print request was already sent'
                        );
                    }

                    DB::table('wip_label_stage_checks')
                        ->where('id', (int) $printStationCheck->id)
                        ->update([
                            'mqtt_print_sent' => true,
                            'mqtt_print_sent_at' => now(),
                            'updated_at' => now(),
                        ]);
                }
            }

            // Use trace-map snapshot data to avoid extra ProductionPlanning/ProductionModel queries
            // on every print request (especially WIP print path).
            $productionModelData = null;
            if ((int) ($firstMap->production_model_id ?? 0) > 0) {
                $productionModelData = [
                    'id' => (int) $firstMap->production_model_id,
                    'material_type' => $firstMap->model_material_type,
                    'base_code' => $firstMap->model_base_code,
                    'erp_code' => $firstMap->model_erp_code,
                    'kit_number' => $firstMap->model_kit_number,
                    'inverter_code' => $firstMap->model_inverter_code,
                    'ac_type_code' => $firstMap->model_ac_type_code,
                    'model_code_rating' => $firstMap->model_code_rating,
                    'item_no' => $firstMap->model_item_no,
                    'model_code' => $firstMap->model_code,
                    'wip_prefix' => $firstMap->wip_prefix,
                    'brand_id' => $firstMap->model_brand_id !== null ? (int) $firstMap->model_brand_id : null,
                    'brand_name' => null,
                ];
            }

            $mqttResult = $this->mqttStageChecksService->publishWipLabelPrintJob([
                'wip_label_id' => $wipLabelId,
                'model_stage_id' => $modelStageId,
                'wip_code' => (string) $wipLabel->wip_code,
                'CSSNO' => $cssNo,
                'cssno_nomenclature_data' => $cssnoNomenclatureData,
                'production_planning_id' => $productionPlanningId,
                'line_code' => $lineCode,
                'stage_code' => $stageCode,
                'station_id' => $request->filled('station_id') ? (string) (int) $request->station_id : '',
                'production_model_data' => $productionModelData,
            ]);

            // Log the MQTT publish attempt on the print station check (non-WIP path only).
            // This records the *publish* outcome (broker accepted / skipped / disconnected) —
            // the actual print outcome is recorded later via printAction.
            $isPublishSkipped = (bool) ($mqttResult['skipped'] ?? false);
            $isPublishConnected = (bool) ($mqttResult['connected'] ?? false);
            if (isset($printStationCheck) && $printStationCheck instanceof WipLabelStageCheck) {
                $publishOk = ! $isPublishSkipped && $isPublishConnected;
                $this->stageCheckAttemptService->recordAttempt(
                    $printStationCheck,
                    $publishOk
                        ? WipLabelStageCheckAttempt::RESULT_PASSED
                        : WipLabelStageCheckAttempt::RESULT_FAILED,
                    [
                        'actual_value' => $cssNo,
                        'failure_reason' => $publishOk
                            ? null
                            : ($isPublishSkipped
                                ? (string) ($mqttResult['skip_reason'] ?? 'MQTT print skipped')
                                : (string) ($mqttResult['error'] ?? 'Could not publish MQTT print request')),
                        'payload_json' => [
                            'phase' => 'mqtt_publish',
                            'topic' => $mqttResult['publish']['topic'] ?? null,
                            'connected' => $isPublishConnected,
                            'skipped' => $isPublishSkipped,
                        ],
                        'station_identifier' => $lineCode . '/' . $stageCode,
                    ]
                );
            }

            if ($isPublishSkipped) {
                // [Kiran-Designx | 2026-07-23] First-send only: undo claim + mark print failed (manual reprint path unchanged)
                if (
                    ! $isManualReprint
                    && $printStationCheck instanceof WipLabelStageCheck
                    && (string) $printStationCheck->check_type === 'print'
                ) {
                    DB::table('wip_label_stage_checks')->where('id', (int) $printStationCheck->id)->update([
                        'mqtt_print_sent' => false,
                        'mqtt_print_sent_at' => null,
                        'status' => WipLabelStageCheck::STATUS_FAILED,
                        'reason' => (string) ($mqttResult['skip_reason'] ?? 'MQTT print skipped'),
                        'validated_at' => now(),
                        'validated_by' => auth()->id(),
                        'updated_at' => now(),
                    ]);
                }

                return ApiResponse::error(
                    (string) ($mqttResult['skip_reason'] ?? 'MQTT print skipped'),
                    503
                );
            }

            if (! $isPublishConnected) {
                if (
                    ! $isManualReprint
                    && $printStationCheck instanceof WipLabelStageCheck
                    && (string) $printStationCheck->check_type === 'print'
                ) {
                    DB::table('wip_label_stage_checks')->where('id', (int) $printStationCheck->id)->update([
                        'mqtt_print_sent' => false,
                        'mqtt_print_sent_at' => null,
                        'status' => WipLabelStageCheck::STATUS_FAILED,
                        'reason' => (string) ($mqttResult['error'] ?? 'Could not publish MQTT print request'),
                        'validated_at' => now(),
                        'validated_by' => auth()->id(),
                        'updated_at' => now(),
                    ]);
                }

                return ApiResponse::error(
                    (string) ($mqttResult['error'] ?? 'Could not publish MQTT print request'),
                    502
                );
            }

            // [Kiran-Designx | 2026-07-23] Clear prior print FAIL after successful send; printAction still sets pass
            if (
                $printStationCheck instanceof WipLabelStageCheck
                && (string) $printStationCheck->check_type === 'print'
                && (int) $printStationCheck->status === WipLabelStageCheck::STATUS_FAILED
            ) {
                $printStationCheck->forceFill([
                    'status' => WipLabelStageCheck::STATUS_PENDING,
                    'reason' => null,
                    'validated_at' => null,
                    'validated_by' => null,
                ])->save();
            }

            $publish = is_array($mqttResult['publish'] ?? null) ? $mqttResult['publish'] : [];
            $payloadJson = (string) ($publish['payload_json'] ?? '');
            $payload = json_decode($payloadJson, true);
            if (! is_array($payload)) {
                $payload = [];
            }

            return ApiResponse::success(
                [
                    'topic' => $publish['topic'] ?? null,
                    'qos' => isset($publish['qos']) ? (int) $publish['qos'] : null,
                    'payload' => $payload,
                ],
                'Print request sent to MQTT server successfully'
            );
        } catch (\Exception $e) {
            return ApiResponse::error($e->getMessage(), 500);
        }
    }

    public function printAction(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'wip_label_id' => 'required|integer|exists:wip_labels,id',
                'model_stage_id' => 'required|integer',
                'station_id' => 'required|integer|exists:wip_label_stage_checks,id',
                'status' => 'nullable|in:success,failed',
                'reason' => 'nullable|string|max:500',
            ]);

            if ($validator->fails()) {
                return ApiResponse::error(
                    $validator->errors()->first(),
                    422,
                    $validator->errors()
                );
            }

            $status = (string) ($request->status ?? 'success');

            $wipLabel = WipLabel::query()->find((int) $request->wip_label_id);
            if (! $wipLabel) {
                return ApiResponse::error('WIP label not found', 404);
            }

            $modelStageId = (int) $request->model_stage_id;
            $stationId = (int) $request->station_id;

            $printCheck = WipLabelStageCheck::query()->find($stationId);
            if (! $printCheck) {
                return ApiResponse::error('Print station check not found', 404);
            }
            if ((int) $printCheck->wip_label_id !== (int) $wipLabel->id) {
                return ApiResponse::error('station_id does not belong to this WIP label.', 422);
            }
            if ((int) $printCheck->production_planning_id !== (int) $wipLabel->production_planning_id) {
                return ApiResponse::error('station_id does not match this production planning.', 422);
            }
            if ((int) $printCheck->model_stage_id !== $modelStageId) {
                return ApiResponse::error('station_id does not match this model stage.', 422);
            }
            if ($printCheck->check_type !== 'print') {
                return ApiResponse::error('station_id must reference a print station check row.', 422);
            }

            $checklistGuard = $this->respondIfChecklistNotReadyForScan($wipLabel, $modelStageId);
            if ($checklistGuard !== null) {
                return $checklistGuard;
            }

            $traceMapsForPrint = ProductionPlanningTraceMap::query()
                ->where('production_planning_id', (int) $wipLabel->production_planning_id)
                ->where('model_stage_id', $modelStageId)
                ->orderBy('id')
                ->get();

            $referenceKey = (string) $printCheck->reference_key;
            $expectedPrintKeys = WipPrintStageCheckKeys::expectedPrintReferenceKeys($modelStageId, $traceMapsForPrint);
            if ($referenceKey === '' || ! in_array($referenceKey, $expectedPrintKeys, true)) {
                return ApiResponse::error(
                    'This print station is not valid for the current stage print configuration.',
                    422
                );
            }

            $printingMasterId = $printCheck->printing_master_id;
            foreach (WipPrintStageCheckKeys::expectedPrintStations($modelStageId, $traceMapsForPrint) as $station) {
                if ($station['reference_key'] === $referenceKey) {
                    $printingMasterId = $station['printing_master_id'];
                    break;
                }
            }

            $action = (int) $printCheck->status === 2 ? 'reprint' : 'print_complete';

            $isSuccess = $status === 'success';

            $actualValue = (string) $wipLabel->wip_code;
            if ($isSuccess && trim((string) ($printCheck->actual_value ?? '')) !== '') {
                $actualValue = (string) $printCheck->actual_value;
            }

            // [Kiran-Designx | 2026-07-27] Explicit updated_at so SSE always detects printAction completion
            $printCheck->update([
                'production_planning_id' => (int) $wipLabel->production_planning_id,
                'stage_id' => (int) $wipLabel->stage_id,
                'printing_master_id' => $printingMasterId,
                'status' => $isSuccess ? 2 : 3,
                'actual_value' => $actualValue,
                'reason' => $isSuccess ? null : (string) ($request->reason ?? 'Zebra print failed'),
                'validated_by' => auth()->id(),
                'validated_at' => now(),
                'updated_at' => now(),
            ]);

            $this->stageCheckAttemptService->recordAttempt(
                $printCheck->fresh(),
                $isSuccess
                    ? WipLabelStageCheckAttempt::RESULT_PASSED
                    : WipLabelStageCheckAttempt::RESULT_FAILED,
                [
                    'actual_value' => $actualValue,
                    'failure_reason' => $isSuccess
                        ? null
                        : (string) ($request->reason ?? 'Zebra print failed'),
                    'payload_json' => [
                        'action' => $action,
                        'is_reprint' => $action === 'reprint',
                    ],
                ]
            );

            $isWipStagePrint = (bool) ($traceMapsForPrint->first()->is_wip_stage ?? false);

            if ($isSuccess) {
                // WIP label print counters apply only when this stage prints the WIP code itself
                // (WIP stage). Customer / non-WIP print stations update `customer_labels` only.
                if ($isWipStagePrint) {
                    $wipLabel->update([
                        'is_printed' => true,
                        'printed_at' => now(),
                        'print_count' => (int) $wipLabel->print_count + 1,
                    ]);
                }

                // Mirror print state onto the dedicated non-WIP `customer_labels` row, if one
                // exists for this station. Rows are only created for generated (new_label) prints;
                // reuse stations have no customer_labels row — update is a no-op for those.
                $isReusePrintStation = PrintStageReuseSupport::reuseTargetsForPrintStation(
                    $printCheck,
                    $traceMapsForPrint
                ) !== null;

                if (! $isReusePrintStation) {
                    CustomerLabel::query()
                        ->where('station_id', (int) $printCheck->id)
                        ->update([
                            'is_printed' => true,
                            'printed_at' => now(),
                            'print_count' => DB::raw('print_count + 1'),
                            'updated_at' => now(),
                        ]);
                }
            }

            $isPlanningStageCompleted = $isSuccess
                ? $this->planningStageCompletionService->syncStageCompletionStatus(
                    (int) $wipLabel->production_planning_id,
                    $modelStageId,
                    (int) $wipLabel->id
                )
                : false;

            // [Kiran-Designx | 2026-07-17] Non-WIP only — after print ACK, auto-dispatch next print station
            if ($isSuccess && ! $isWipStagePrint) {
                $this->pendingPrintDispatchService->dispatchIfPrintIsNext(
                    $wipLabel->fresh() ?? $wipLabel,
                    $modelStageId
                );
            }

            $printJobId = 'PRN-' . now()->format('YmdHis') . '-' . $wipLabel->id;

            return ApiResponse::success([
                'wip_label_id' => (int) $wipLabel->id,
                'model_stage_id' => $modelStageId,
                'station_id' => $stationId,
                'action' => $action,
                'print_job_id' => $printJobId,
                'wip_code' => (string) $wipLabel->wip_code,
                'is_printed' => (bool) $wipLabel->is_printed,
                'is_stage_completed' => $isPlanningStageCompleted,
                'status' => $isSuccess ? 'completed' : 'failed',
            ], $isSuccess
                ? ($action === 'reprint' ? 'Reprint marked completed' : 'Print marked completed')
                : ($action === 'reprint' ? 'Reprint marked failed' : 'Print marked failed'));
        } catch (\Exception $e) {
            return ApiResponse::error($e->getMessage(), 500);
        }
    }

    public function manualUnload(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'scanned_number' => 'required|string',
                'issue_type_id' => 'required|integer|exists:issue_types,id',
                'model_stage_id' => 'required|integer',
                'production_planning_id' => 'required|exists:production_plannings,id',
            ]);

            if ($validator->fails()) {
                return ApiResponse::error(
                    $validator->errors()->first(),
                    422,
                    $validator->errors()
                );
            }

            $scannedNumber = trim((string) $request->scanned_number);
            $issueTypeId = (int) $request->issue_type_id;
            $modelStageId = (int) $request->model_stage_id;
            $planningId = (int) $request->production_planning_id;

            $traceMap = ProductionPlanningTraceMap::query()
                ->where('production_planning_id', $planningId)
                ->where('model_stage_id', $modelStageId)
                ->orderBy('id')
                ->first();

            if (! $traceMap) {
                return ApiResponse::error('No stage context found for this planning', 422);
            }

            if (! (bool) ($traceMap->allow_manual_unload ?? false)) {
                return ApiResponse::error('Manual unload is not enabled for this stage', 422);
            }

            $issueType = IssueType::query()
                ->where('id', $issueTypeId)
                ->where('status', 1)
                ->first();
            if (! $issueType) {
                return ApiResponse::error('Issue type is inactive or not found', 422);
            }

            $wipLabel = WipLabel::query()
                ->where('wip_code', $scannedNumber)
                ->where('production_planning_id', $planningId)
                ->first();

            if (! $wipLabel) {
                return ApiResponse::error('WIP label not found for this planning', 422);
            }

            if ((bool) $wipLabel->is_unloaded) {
                return ApiResponse::error('WIP label is already unloaded', 422);
            }

            $unload = null;
            DB::transaction(function () use (
                &$unload,
                $wipLabel,
                $scannedNumber,
                $issueTypeId,
                $modelStageId,
                $planningId,
                $traceMap
            ) {
                $now = now();
                $unload = WipLabelUnload::create([
                    'wip_label_id' => (int) $wipLabel->id,
                    'scanned_number' => $scannedNumber,
                    'issue_type_id' => $issueTypeId,
                    'model_stage_id' => $modelStageId,
                    'production_planning_id' => $planningId,
                    'line_id' => (int) ($traceMap->line_id ?? 0),
                    'model_id' => (int) ($traceMap->production_model_id ?? 0),
                    'operator_id' => (int) (auth()->id() ?? 0),
                    'status' => 0,
                    'unloaded_at' => $now,
                ]);

                $wipLabel->update([
                    'is_unloaded' => true,
                    'unloaded_at' => $now,
                ]);
            });

            return ApiResponse::success([
                'wip_label_id' => (int) $wipLabel->id,
                'scanned_number' => $scannedNumber,
                'issue_type' => (string) $issueType->name,
                'unloaded_at' => optional($unload?->unloaded_at)->toISOString(),
            ], 'WIP label unloaded successfully');
        } catch (\Exception $e) {
            return ApiResponse::error($e->getMessage(), 500);
        }
    }

    private function persistStageCheckResult(
        WipLabel $wipLabel,
        ProductionPlanningTraceMap $traceMap,
        string $checkType,
        bool $passed,
        ?string $reason,
        mixed $scannedValue,
        mixed $actualValue,
        ?string $parameterKey,
        ?int $matchedAlternatePartId = null
    ): void {
        if ($checkType === 'part') {
            $partId = (int) ($traceMap->part_id ?? 0);
            if ($partId <= 0) {
                return;
            }
            // [Kiran-Designx | 2026-07-03] alternate_part_id set only when scan passed via alternate part rules
            $alternatePartId = ($passed && $matchedAlternatePartId > 0) ? $matchedAlternatePartId : null;
            $storedReason = $reason;
            if ($passed && $alternatePartId !== null) {
                $storedReason = 'Alternate part scanned here.';
            }
            $check = WipLabelStageCheck::updateOrCreate(
                [
                    'wip_label_id' => (int) $wipLabel->id,
                    'model_stage_id' => (int) $traceMap->model_stage_id,
                    'check_type' => 'part',
                    'part_id' => $partId > 0 ? $partId : null,
                ],
                [
                    'production_planning_id' => (int) $wipLabel->production_planning_id,
                    'stage_id' => (int) $traceMap->stage_id,
                    'trace_map_id' => (int) $traceMap->id,
                    'alternate_part_id' => $alternatePartId,
                    'reference_key' => $partId > 0 ? ('part:' . $partId) : null,
                    'status' => $passed ? 2 : 3,
                    'actual_value' => is_null($scannedValue) ? null : (string) $scannedValue,
                    'reason' => $storedReason,
                    'validated_by' => auth()->id(),
                    'validated_at' => now(),
                ]
            );
            $this->stageCheckAttemptService->recordAttempt(
                $check,
                $passed
                    ? WipLabelStageCheckAttempt::RESULT_PASSED
                    : WipLabelStageCheckAttempt::RESULT_FAILED,
                [
                    'actual_value' => $scannedValue,
                    'expected_value_snapshot' => $traceMap->validation_pattern ?? null,
                    'failure_reason' => $passed ? null : $reason,
                ]
            );
            return;
        }

        $rules = ($traceMap->rules_json ?? [])['rules'] ?? [];
        foreach ($rules as $rule) {
            if ($parameterKey && ($rule['parameter_key'] ?? null) !== $parameterKey) {
                continue;
            }

            $ruleId = (int) ($rule['id'] ?? 0);
            $referenceKey = 'mqtt:' . ($ruleId > 0 ? $ruleId : (int) $traceMap->id);
            $check = WipLabelStageCheck::updateOrCreate(
                [
                    'wip_label_id' => (int) $wipLabel->id,
                    'model_stage_id' => (int) $traceMap->model_stage_id,
                    'check_type' => 'mqtt',
                    'reference_key' => $referenceKey,
                ],
                [
                    'production_planning_id' => (int) $wipLabel->production_planning_id,
                    'stage_id' => (int) $traceMap->stage_id,
                    'trace_map_id' => (int) $traceMap->id,
                    'parameter_key' => (string) ($rule['parameter_key'] ?? ''),
                    'status' => $passed ? 2 : 3,
                    'actual_value' => is_null($actualValue) ? null : (string) $actualValue,
                    'reason' => $reason,
                    'validated_by' => auth()->id(),
                    'validated_at' => now(),
                ]
            );
            $this->stageCheckAttemptService->recordAttempt(
                $check,
                $passed
                    ? WipLabelStageCheckAttempt::RESULT_PASSED
                    : WipLabelStageCheckAttempt::RESULT_FAILED,
                [
                    'actual_value' => $actualValue,
                    'expected_value_snapshot' => json_encode([
                        'parameter_key' => $rule['parameter_key'] ?? null,
                        'operator' => $rule['rule_operator'] ?? null,
                        'value' => $rule['rule_value'] ?? null,
                        'min' => $rule['rule_min_value'] ?? null,
                        'max' => $rule['rule_max_value'] ?? null,
                    ]),
                    'failure_reason' => $passed ? null : $reason,
                    'payload_json' => is_array($rule) ? $rule : null,
                ]
            );
        }
    }

    private function areAllStationsCompleteForLabel(
        int $productionPlanningId,
        int $wipLabelId,
        int $modelStageId
    ): bool {
        return $this->wipLabelJourneyService->areAllRequiredWipStageChecksPassedForLabel(
            $productionPlanningId,
            $wipLabelId,
            $modelStageId
        );
    }

    private function isWipLabelUnloaded(WipLabel $wipLabel): bool
    {
        return (bool) $wipLabel->is_unloaded;
    }

    /**
     * Blocks operator scans when the full station checklist is not materialized yet.
     * Triggers generation on first blocked attempt; operator should scan again.
     */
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

    private function persistWipLabelCheckResult(WipLabel $wipLabel, int $modelStageId, int $stageId, bool $passed): void
    {
        if ($modelStageId <= 0) {
            return;
        }

        $resolvedWipCheckType = $this->wipLabelStageCheckTypeResolver->resolveForModelStageId($modelStageId);
        $resolvedWipReferenceKey = $this->wipLabelStageCheckTypeResolver->referenceKeyForModelStageId($modelStageId);
        if (! $resolvedWipCheckType || ! $resolvedWipReferenceKey) {
            return;
        }

        $check = WipLabelStageCheck::updateOrCreate(
            [
                'wip_label_id' => (int) $wipLabel->id,
                'model_stage_id' => $modelStageId,
                'check_type' => $resolvedWipCheckType,
                'reference_key' => $resolvedWipReferenceKey,
            ],
            [
                'production_planning_id' => (int) $wipLabel->production_planning_id,
                'stage_id' => $stageId,
                'status' => $passed ? 2 : 3,
                'actual_value' => $wipLabel->wip_code,
                'reason' => $passed ? null : 'WIP label validation failed',
                'validated_by' => auth()->id(),
                'validated_at' => now(),
            ]
        );

        $this->stageCheckAttemptService->recordAttempt(
            $check,
            $passed
                ? WipLabelStageCheckAttempt::RESULT_PASSED
                : WipLabelStageCheckAttempt::RESULT_FAILED,
            [
                'actual_value' => $wipLabel->wip_code,
                'failure_reason' => $passed ? null : 'WIP label validation failed',
            ]
        );
    }

    private function getTraceMapsForStageContext(
        int $productionPlanningId,
        mixed $modelStageId,
        mixed $stageId
    ): Collection {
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

    /**
     * Primary key of wip_label_stage_checks (`id`) for rows backing this process step.
     */
    private function stationIdFromStageChecks(Collection $checks): ?int
    {
        $row = $checks->sortBy('id')->first();

        return $row ? (int) $row->id : null;
    }

    private function buildProcessList(
        int $productionPlanningId,
        Collection $traceMaps,
        ?string $wipCode,
        bool $includePrintStep = true,
        ?Collection $preloadedStageChecks = null
    ): array {
        if ($traceMaps->isEmpty()) {
            return [];
        }

        $modelStageId = (int) $traceMaps->first()->model_stage_id;
        $isWipStage = (bool) ($traceMaps->first()->is_wip_stage ?? false);
        $wipLabel = null;
        if ($preloadedStageChecks === null && ! empty($wipCode)) {
            $wipLabel = WipLabel::query()
                ->where('production_planning_id', $productionPlanningId)
                ->where('wip_code', (string) $wipCode)
                ->first();
        }

        $stageChecks = collect();
        if ($preloadedStageChecks !== null) {
            $stageChecks = $preloadedStageChecks;
        } elseif ($wipLabel) {
            $stageChecks = WipLabelStageCheck::query()
                ->where('production_planning_id', $productionPlanningId)
                ->where('model_stage_id', $modelStageId)
                ->where('wip_label_id', (int) $wipLabel->id)
                ->get();
        }

        // When station-checks is requested for a specific WIP code, the UI should reflect
        // only materialized checklist rows from wip_label_stage_checks for that label.
        if (! empty($wipCode)) {
            return $this->buildProcessListFromStageChecksOnly(
                $productionPlanningId,
                $traceMaps,
                $stageChecks,
                $includePrintStep
            );
        }

        $processes = [];
        $step = 1;
        $productionModelId = (int) ($traceMaps->first()->production_model_id ?? 0);
        $scanDescriptors = $this->wipLabelJourneyService->configuredPrimaryScanDescriptorsForStage(
            $modelStageId,
            $productionModelId
        );
        $expectsWipScanFromConfig = $scanDescriptors->contains(
            fn ($d) => $d->check_type === 'wip_scan'
        );

        $wipCheckTypes = array_values(array_unique(array_filter([
            $isWipStage ? 'wip_generate' : null,
            $expectsWipScanFromConfig ? 'wip_scan' : null,
        ])));
        $wipChecksForStatus = $wipCheckTypes === []
            ? collect()
            : $stageChecks->whereIn('check_type', $wipCheckTypes);

        // Show WIP step only when current stage configuration expects it, or when
        // the selected/loaded label already has WIP checks for this stage.
        if ($isWipStage || $expectsWipScanFromConfig || $wipChecksForStatus->isNotEmpty()) {
            $processes[] = [
                'step_no' => $step++,
                'process_type' => 'wip_label',
                'label' => $isWipStage ? 'WIP Generate' : 'WIP Scan',
                'station_id' => $this->stationIdFromStageChecks($wipChecksForStatus),
                ...$this->formatStatusPayload($wipChecksForStatus),
            ];
        }

        $prevLabelChecks = $stageChecks
            ->where('check_type', WipLabelStageCheck::CHECK_TYPE_PREVIOUS_LABEL_SCAN)
            ->sortBy('id')
            ->unique('reference_key')
            ->values();

        if ($prevLabelChecks->isEmpty() && ! $isWipStage) {
            $prevLabelChecks = $scanDescriptors
                ->filter(fn ($d) => $d->check_type === WipLabelStageCheck::CHECK_TYPE_PREVIOUS_LABEL_SCAN)
                ->values();
        }

        if ($prevLabelChecks->isNotEmpty()) {
            $pmIds = $prevLabelChecks
                ->pluck('printing_master_id')
                ->filter(fn ($id) => (int) $id > 0)
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values()
                ->all();
            $printMasterNames = PrintingMaster::namesKeyedById($pmIds);

            $srcIds = $prevLabelChecks
                ->pluck('source_model_stage_id')
                ->filter(fn ($id) => (int) $id > 0)
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values()
                ->all();
            $sourceStageLabels = [];
            if ($srcIds !== []) {
                $sourceStageLabels = ProductionPlanningTraceMap::query()
                    ->where('production_planning_id', $productionPlanningId)
                    ->whereIn('model_stage_id', $srcIds)
                    ->orderBy('id')
                    ->get()
                    ->groupBy(fn ($tm) => (int) $tm->model_stage_id)
                    ->map->first()
                    ->mapWithKeys(function ($tm) {
                        $id = (int) $tm->model_stage_id;
                        $name = trim((string) ($tm->stage_name ?? ''));

                        return [$id => ($name !== '' ? $name : 'Stage '.$id)];
                    })
                    ->all();
            }

            $prevIdx = 0;
            foreach ($prevLabelChecks as $prevRow) {
                $ref = (string) $prevRow->reference_key;
                $pmId = (int) ($prevRow->printing_master_id ?? 0);
                $srcId = (int) ($prevRow->source_model_stage_id ?? 0);
                $pmNameRaw = $pmId > 0 ? $printMasterNames->get($pmId) : null;
                $pmName = is_string($pmNameRaw) ? trim($pmNameRaw) : '';
                $srcName = $sourceStageLabels[$srcId] ?? ('Stage '.$srcId);
                $checksForRow = $stageChecks
                    ->where('check_type', WipLabelStageCheck::CHECK_TYPE_PREVIOUS_LABEL_SCAN)
                    ->where('reference_key', $ref);
                $prevIdx++;
                $processes[] = [
                    'step_no' => $step++,
                    'process_type' => WipLabelStageCheck::CHECK_TYPE_PREVIOUS_LABEL_SCAN,
                    'label' => 'Label scan'.($prevLabelChecks->count() > 1 ? ' '.$prevIdx : ''),
                    'reference_key' => $ref,
                    'printing_master_id' => $pmId > 0 ? $pmId : null,
                    'printing_master_name' => $pmName !== '' ? $pmName : null,
                    'source_model_stage_id' => $srcId > 0 ? $srcId : null,
                    'source_stage_name' => $srcName,
                    'station_id' => $this->stationIdFromStageChecks($checksForRow),
                    ...$this->formatStatusPayload($checksForRow),
                ];
            }
        }

        $partTraceMaps = $traceMaps->where('check_type', 'part')->values();
        $useStageChecksAsPartSource = ! empty($wipCode) && $stageChecks->isNotEmpty();
        if ($useStageChecksAsPartSource) {
            $partChecksGrouped = $stageChecks
                ->where('check_type', 'part')
                ->filter(fn ($row) => (int) ($row->part_id ?? 0) > 0)
                ->groupBy(fn ($row) => (int) $row->part_id)
                ->sortBy(fn ($group) => (int) ($group->min('id') ?? PHP_INT_MAX));

            $tracePartsById = $partTraceMaps
                ->keyBy(fn ($row) => (int) ($row->part_id ?? 0));

            $partMetaById = Part::withTrashed()
                ->with(['partCategory:id,name'])
                ->whereIn('id', $partChecksGrouped->keys()->all())
                ->get()
                ->keyBy('id');

            $partTraceMaps = $partChecksGrouped
                ->map(function ($group, $partId) use ($tracePartsById, $partMetaById) {
                    $partId = (int) $partId;
                    $traceRow = $tracePartsById->get($partId);
                    $part = $partMetaById->get($partId);

                    return (object) [
                        'part_id' => $partId,
                        'part_name' => $traceRow->part_name ?? $part?->name,
                        'part_erp_code' => $traceRow->part_erp_code ?? $part?->erp_code,
                        'validation_pattern' => $traceRow->validation_pattern ?? null,
                        'part_category_id' => $traceRow->part_category_id ?? $part?->part_category_id,
                        'part_category_name' => $traceRow->part_category_name ?? $part?->partCategory?->name,
                    ];
                })
                ->values();
        }

        foreach ($partTraceMaps as $index => $partTraceMap) {
            $partId = (int) ($partTraceMap->part_id ?? 0);
            $partChecksForStation = $stageChecks->where('check_type', 'part')->where('part_id', $partId);
            $partDisplayLabel = trim((string) ($partTraceMap->part_category_name ?? ''));
            if ($partDisplayLabel === '') {
                $partDisplayLabel = trim((string) ($partTraceMap->part_name ?? ''));
            }
            if ($partDisplayLabel === '') {
                $partDisplayLabel = 'Part Scan ' . ($index + 1);
            }
            $processes[] = [
                'step_no' => $step++,
                'process_type' => 'part',
                'label' => $partDisplayLabel,
                'part_id' => $partId > 0 ? $partId : null,
                'reference_key' => $partId > 0 ? ('part:' . $partId) : null,
                'station_id' => $this->stationIdFromStageChecks($partChecksForStation),
                'part' => [
                    'id' => $partTraceMap->part_id ? (int) $partTraceMap->part_id : null,
                    'name' => $partTraceMap->part_name,
                    'erp_code' => $partTraceMap->part_erp_code,
                    'validation_pattern' => $partTraceMap->validation_pattern,
                    'category_id' => $partTraceMap->part_category_id ? (int) $partTraceMap->part_category_id : null,
                    'category_name' => $partTraceMap->part_category_name,
                ],
                ...$this->formatStatusPayload($partChecksForStation),
            ];
        }

        $hasMqtt = $traceMaps->contains(function ($traceMap) {
            if (strtolower((string) ($traceMap->stage_validation_type ?? '')) !== 'mqtt') {
                return false;
            }

            if (!in_array((string) $traceMap->check_type, ['mqtt', 'rule'], true)) {
                return false;
            }

            $decoded = $traceMap->rules_json;
            if (is_string($decoded)) {
                $decoded = json_decode($decoded, true);
            }
            $rules = is_array($decoded) ? ($decoded['rules'] ?? []) : [];

            return !empty($rules);
        });
        if ($hasMqtt) {
            $mqttChecks = $stageChecks->where('check_type', 'mqtt');
            $mqttParameterNames = $this->collectMqttParameterNamesFromTraceMaps($traceMaps);
            $processes[] = [
                'step_no' => $step++,
                'process_type' => 'mqtt',
                'label' => 'Machine Input',
                'mqtt_parameter_names' => $mqttParameterNames,
                'station_id' => $this->stationIdFromStageChecks($mqttChecks),
                ...$this->formatStatusPayload($mqttChecks),
            ];
        }

        if ($includePrintStep) {
            $requiresPrinting = $traceMaps->contains(function ($traceMap) {
                return $this->isPrintingEnabled($traceMap->stage_label_option);
            });
            if ($requiresPrinting) {
                $printStations = WipPrintStageCheckKeys::expectedPrintStations($modelStageId, $traceMaps);
                $printMasterNames = PrintingMaster::namesKeyedById(array_column($printStations, 'printing_master_id'));
                foreach ($printStations as $idx => $station) {
                    $ref = $station['reference_key'];
                    $checksForStation = $stageChecks
                        ->where('check_type', 'print')
                        ->where('reference_key', $ref);
                    $pmId = isset($station['printing_master_id']) ? (int) $station['printing_master_id'] : 0;
                    $nameRaw = $pmId > 0 ? $printMasterNames->get($pmId) : null;
                    $name = is_string($nameRaw) ? trim($nameRaw) : '';
                    $printKind = (string) ($station['print_kind'] ?? ModelStagePrintConfig::PRINT_KIND_NEW_LABEL);
                    $isReusePrint = PrintStageReuseSupport::isReusePrintKind($printKind);
                    $sourceStageId = isset($station['source_model_stage_id'])
                        ? (int) $station['source_model_stage_id']
                        : 0;
                    $sourceStageName = null;
                    if ($isReusePrint && $sourceStageId > 0) {
                        $sourceStageName = trim((string) $traceMaps
                            ->firstWhere('model_stage_id', $sourceStageId)?->stage_name);
                    }
                    $label = $name !== ''
                        ? $name
                        : (count($printStations) > 1
                            ? 'Print Label '.($idx + 1)
                            : 'Print Label');
                    $firstPrintCheck = $checksForStation->sortBy('id')->first();
                    $processes[] = [
                        'step_no' => $step++,
                        'process_type' => 'print',
                        'label' => $label,
                        'reference_key' => $ref,
                        'print_kind' => $printKind,
                        'printing_master_id' => $station['printing_master_id'],
                        'source_model_stage_id' => $isReusePrint && $sourceStageId > 0
                            ? $sourceStageId
                            : null,
                        'source_printing_master_id' => $isReusePrint
                            ? ($station['source_printing_master_id'] ?? null)
                            : null,
                        'source_stage_name' => $sourceStageName,
                        'station_id' => $this->stationIdFromStageChecks($checksForStation),
                        'mqtt_print_sent' => $firstPrintCheck
                            ? (bool) ($firstPrintCheck->mqtt_print_sent ?? false)
                            : false,
                        'printed_label' => $this->printedLabelValueForPrintStation($checksForStation),
                        ...$this->formatStatusPayload($checksForStation),
                    ];
                }
            }
        }

        return $processes;
    }

    private function buildProcessListFromStageChecksOnly(
        int $productionPlanningId,
        Collection $traceMaps,
        Collection $stageChecks,
        bool $includePrintStep = true
    ): array {
        if ($stageChecks->isEmpty()) {
            return [];
        }

        $processes = [];
        $step = 1;
        $modelStageId = (int) ($traceMaps->first()->model_stage_id ?? 0);

        $wipChecksForStatus = $stageChecks->whereIn('check_type', ['wip_generate', 'wip_scan']);
        if ($wipChecksForStatus->isNotEmpty()) {
            $label = $wipChecksForStatus->contains(fn ($row) => (string) ($row->check_type ?? '') === 'wip_generate')
                ? 'WIP Generate'
                : 'WIP Scan';
            $processes[] = [
                'step_no' => $step++,
                'process_type' => 'wip_label',
                'label' => $label,
                'station_id' => $this->stationIdFromStageChecks($wipChecksForStatus),
                ...$this->formatStatusPayload($wipChecksForStatus),
            ];
        }

        $prevLabelChecks = $stageChecks
            ->where('check_type', WipLabelStageCheck::CHECK_TYPE_PREVIOUS_LABEL_SCAN)
            ->sortBy('id')
            ->unique('reference_key')
            ->values();
        if ($prevLabelChecks->isNotEmpty()) {
            $pmIds = $prevLabelChecks
                ->pluck('printing_master_id')
                ->filter(fn ($id) => (int) $id > 0)
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values()
                ->all();
            $printMasterNames = PrintingMaster::namesKeyedById($pmIds);

            $srcIds = $prevLabelChecks
                ->pluck('source_model_stage_id')
                ->filter(fn ($id) => (int) $id > 0)
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values()
                ->all();
            $sourceStageLabels = [];
            if ($srcIds !== []) {
                $sourceStageLabels = ProductionPlanningTraceMap::query()
                    ->where('production_planning_id', $productionPlanningId)
                    ->whereIn('model_stage_id', $srcIds)
                    ->orderBy('id')
                    ->get()
                    ->groupBy(fn ($tm) => (int) $tm->model_stage_id)
                    ->map->first()
                    ->mapWithKeys(function ($tm) {
                        $id = (int) $tm->model_stage_id;
                        $name = trim((string) ($tm->stage_name ?? ''));

                        return [$id => ($name !== '' ? $name : 'Stage '.$id)];
                    })
                    ->all();
            }

            $prevIdx = 0;
            foreach ($prevLabelChecks as $prevRow) {
                $ref = (string) $prevRow->reference_key;
                $pmId = (int) ($prevRow->printing_master_id ?? 0);
                $srcId = (int) ($prevRow->source_model_stage_id ?? 0);
                $pmNameRaw = $pmId > 0 ? $printMasterNames->get($pmId) : null;
                $pmName = is_string($pmNameRaw) ? trim($pmNameRaw) : '';
                $srcName = $sourceStageLabels[$srcId] ?? ('Stage '.$srcId);
                $checksForRow = $stageChecks
                    ->where('check_type', WipLabelStageCheck::CHECK_TYPE_PREVIOUS_LABEL_SCAN)
                    ->where('reference_key', $ref);
                $prevIdx++;
                $processes[] = [
                    'step_no' => $step++,
                    'process_type' => WipLabelStageCheck::CHECK_TYPE_PREVIOUS_LABEL_SCAN,
                    'label' => 'Label scan'.($prevLabelChecks->count() > 1 ? ' '.$prevIdx : ''),
                    'reference_key' => $ref,
                    'printing_master_id' => $pmId > 0 ? $pmId : null,
                    'printing_master_name' => $pmName !== '' ? $pmName : null,
                    'source_model_stage_id' => $srcId > 0 ? $srcId : null,
                    'source_stage_name' => $srcName,
                    'station_id' => $this->stationIdFromStageChecks($checksForRow),
                    ...$this->formatStatusPayload($checksForRow),
                ];
            }
        }

        $partChecksGrouped = $stageChecks
            ->where('check_type', 'part')
            ->filter(fn ($row) => (int) ($row->part_id ?? 0) > 0)
            ->groupBy(fn ($row) => (int) $row->part_id)
            ->sortBy(fn ($group) => (int) ($group->min('id') ?? PHP_INT_MAX));
        if ($partChecksGrouped->isNotEmpty()) {
            $partTraceMapsById = $traceMaps
                ->where('check_type', 'part')
                ->keyBy(fn ($row) => (int) ($row->part_id ?? 0));
            $partMetaById = Part::withTrashed()
                ->with(['partCategory:id,name'])
                ->whereIn('id', $partChecksGrouped->keys()->all())
                ->get()
                ->keyBy('id');

            foreach ($partChecksGrouped as $partId => $checksForStation) {
                $partId = (int) $partId;
                $traceRow = $partTraceMapsById->get($partId);
                $part = $partMetaById->get($partId);
                $partDisplayLabel = trim((string) ($traceRow->part_category_name ?? $part?->partCategory?->name ?? ''));
                if ($partDisplayLabel === '') {
                    $partDisplayLabel = trim((string) ($traceRow->part_name ?? $part?->name ?? ''));
                }
                if ($partDisplayLabel === '') {
                    $partDisplayLabel = 'Part Scan';
                }

                $processes[] = [
                    'step_no' => $step++,
                    'process_type' => 'part',
                    'label' => $partDisplayLabel,
                    'part_id' => $partId > 0 ? $partId : null,
                    'reference_key' => $partId > 0 ? ('part:' . $partId) : null,
                    'station_id' => $this->stationIdFromStageChecks($checksForStation),
                    'part' => [
                        'id' => $partId > 0 ? $partId : null,
                        'name' => $traceRow->part_name ?? $part?->name,
                        'erp_code' => $traceRow->part_erp_code ?? $part?->erp_code,
                        'validation_pattern' => $traceRow->validation_pattern ?? null,
                        'category_id' => $traceRow->part_category_id ?? $part?->part_category_id,
                        'category_name' => $traceRow->part_category_name ?? $part?->partCategory?->name,
                    ],
                    ...$this->formatStatusPayload($checksForStation),
                ];
            }
        }

        $mqttChecks = $stageChecks->where('check_type', 'mqtt');
        if ($mqttChecks->isNotEmpty()) {
            $processes[] = [
                'step_no' => $step++,
                'process_type' => 'mqtt',
                'label' => 'Machine Input',
                'mqtt_parameter_names' => $this->collectMqttParameterNamesFromTraceMaps($traceMaps),
                'station_id' => $this->stationIdFromStageChecks($mqttChecks),
                ...$this->formatStatusPayload($mqttChecks),
            ];
        }

        if ($includePrintStep) {
            $printChecksByRef = $stageChecks
                ->where('check_type', 'print')
                ->sortBy('id')
                ->groupBy(function ($row) {
                    $ref = trim((string) ($row->reference_key ?? ''));

                    return $ref !== '' ? $ref : ('print:' . (int) ($row->id ?? 0));
                });
            if ($printChecksByRef->isNotEmpty()) {
                $expectedByRef = collect();
                if ($modelStageId > 0) {
                    $expectedByRef = collect(WipPrintStageCheckKeys::expectedPrintStations($modelStageId, $traceMaps))
                        ->keyBy('reference_key');
                }
                $pmIds = $printChecksByRef
                    ->map(fn (Collection $checks) => (int) ($checks->sortBy('id')->first()->printing_master_id ?? 0))
                    ->filter(fn ($id) => $id > 0)
                    ->values()
                    ->all();
                $printMasterNames = PrintingMaster::namesKeyedById($pmIds);

                $printIdx = 0;
                foreach ($printChecksByRef as $ref => $checksForStation) {
                    $printIdx++;
                    $firstPrintCheck = $checksForStation->sortBy('id')->first();
                    $pmId = (int) ($firstPrintCheck->printing_master_id ?? 0);
                    $nameRaw = $pmId > 0 ? $printMasterNames->get($pmId) : null;
                    $name = is_string($nameRaw) ? trim($nameRaw) : '';
                    $expected = $expectedByRef->get((string) $ref, []);
                    $printKind = (string) ($expected['print_kind'] ?? ModelStagePrintConfig::PRINT_KIND_NEW_LABEL);
                    $isReusePrint = PrintStageReuseSupport::isReusePrintKind($printKind);
                    $sourceStageId = (int) ($expected['source_model_stage_id'] ?? ($firstPrintCheck->source_model_stage_id ?? 0));
                    $sourceStageName = null;
                    if ($isReusePrint && $sourceStageId > 0) {
                        $sourceStageName = trim((string) ProductionPlanningTraceMap::query()
                            ->where('production_planning_id', $productionPlanningId)
                            ->where('model_stage_id', $sourceStageId)
                            ->orderBy('id')
                            ->value('stage_name'));
                    }
                    $label = $name !== ''
                        ? $name
                        : ($printChecksByRef->count() > 1 ? 'Print Label '.$printIdx : 'Print Label');
                    $processes[] = [
                        'step_no' => $step++,
                        'process_type' => 'print',
                        'label' => $label,
                        'reference_key' => (string) $ref,
                        'print_kind' => $printKind,
                        'printing_master_id' => $pmId > 0 ? $pmId : null,
                        'source_model_stage_id' => $isReusePrint && $sourceStageId > 0 ? $sourceStageId : null,
                        'source_printing_master_id' => $isReusePrint ? ($expected['source_printing_master_id'] ?? null) : null,
                        'source_stage_name' => $sourceStageName,
                        'station_id' => $this->stationIdFromStageChecks($checksForStation),
                        'mqtt_print_sent' => $firstPrintCheck
                            ? (bool) ($firstPrintCheck->mqtt_print_sent ?? false)
                            : false,
                        'printed_label' => $this->printedLabelValueForPrintStation($checksForStation),
                        ...$this->formatStatusPayload($checksForStation),
                    ];
                }
            }
        }

        return $processes;
    }

    /**
     * Ordered, unique MQTT rule parameter_key values from trace maps (stage_validation_type mqtt).
     *
     * @param  Collection<int, ProductionPlanningTraceMap>  $traceMaps
     * @return list<string>
     */
    private function collectMqttParameterNamesFromTraceMaps(Collection $traceMaps): array
    {
        $names = [];
        $seen = [];
        foreach ($traceMaps as $traceMap) {
            if (strtolower((string) ($traceMap->stage_validation_type ?? '')) !== 'mqtt') {
                continue;
            }
            if (! in_array((string) $traceMap->check_type, ['mqtt', 'rule'], true)) {
                continue;
            }
            $decoded = $traceMap->rules_json;
            if (is_string($decoded)) {
                $decoded = json_decode($decoded, true);
            }
            $rules = is_array($decoded) ? ($decoded['rules'] ?? []) : [];
            foreach ($rules as $rule) {
                $pk = isset($rule['parameter_key']) ? trim((string) $rule['parameter_key']) : '';
                if ($pk === '' || isset($seen[$pk])) {
                    continue;
                }
                $seen[$pk] = true;
                $names[] = $pk;
            }
        }

        return $names;
    }

    private function isWipStationProcessListFullyPassed(array $processList): bool
    {
        if ($processList === []) {
            return false;
        }

        foreach ($processList as $step) {
            if (($step['status'] ?? '') !== 'passed') {
                return false;
            }
        }

        return true;
    }

    /**
     * CSSNO / customer label text for operator checklist (print station row).
     *
     * @param  Collection<int, WipLabelStageCheck>  $checks
     */
    private function printedLabelValueForPrintStation(Collection $checks): ?string
    {
        if ($checks->isEmpty()) {
            return null;
        }

        foreach ($checks->sortBy('id')->values() as $check) {
            $v = trim((string) ($check->actual_value ?? ''));
            if ($v !== '') {
                return $v;
            }
        }

        $stationIds = $checks->pluck('id')->map(fn ($id) => (int) $id)->filter(fn ($id) => $id > 0)->values()->all();
        if ($stationIds === []) {
            return null;
        }

        $fromCustomer = CustomerLabel::query()
            ->whereIn('station_id', $stationIds)
            ->orderByDesc('id')
            ->value('customer_label');

        if (is_string($fromCustomer) && trim($fromCustomer) !== '') {
            return trim($fromCustomer);
        }

        return null;
    }

    private function formatStatusPayload(Collection $checks): array
    {
        $total = $checks->count();
        $pending = $checks->where('status', 0)->count();
        $inProgress = $checks->where('status', 1)->count();
        $passed = $checks->where('status', 2)->count();
        $failed = $checks->where('status', 3)->count();
        $bypass = $checks->where('status', WipLabelStageCheck::STATUS_BYPASS)->count();
        $performed = $inProgress + $passed + $failed + $bypass;

        // [Kiran-Designx | 2026-07-23] Expose failed check reason (e.g. no Excel serials) to operator UI
        $reason = null;
        if ($failed > 0) {
            $failedCheck = $checks
                ->where('status', WipLabelStageCheck::STATUS_FAILED)
                ->sortByDesc('id')
                ->first();
            $reasonRaw = $failedCheck?->reason;
            $reason = is_string($reasonRaw) && trim($reasonRaw) !== '' ? trim($reasonRaw) : null;
        }

        return [
            'status' => $this->deriveStatus($total, $pending, $inProgress, $passed, $failed, $bypass),
            'is_performed' => $performed > 0,
            'reason' => $reason,
            'status_counts' => [
                'total' => $total,
                'pending' => $pending,
                'in_progress' => $inProgress,
                'passed' => $passed,
                'failed' => $failed,
                'bypass' => $bypass,
            ],
        ];
    }

    private function deriveStatus(int $total, int $pending, int $inProgress, int $passed, int $failed, int $bypass): string
    {
        if ($total <= 0) {
            return 'pending';
        }
        if ($failed > 0) {
            return 'failed';
        }
        if ($pending > 0 || $inProgress > 0) {
            return 'in_progress';
        }
        if (($passed + $bypass) === $total) {
            return 'passed';
        }
        return 'pending';
    }

    private function isPrintingEnabled(?string $labelOption): bool
    {
        $value = strtolower(trim((string) $labelOption));
        if ($value === '') {
            return false;
        }

        return !in_array($value, ['na', 'none', 'no', 'no_print', 'without_printing'], true);
    }

    /**
     * Apply part scan rules using only attributes stored on this `production_planning_trace_maps`
     * row (`$row`). Do not resolve {@see Part} or any other table for these checks.
     *
     * Columns: `part_string_count`, `part_serial_no_logic` (substring must appear when non-empty),
     * `part_serial_start` + `part_serial_end` (prefix+suffix when both non-empty). Each rule runs
     * only when its column(s) are present.
     *
     * @return array{passed: bool, reason: string|null}
     */
    private function ensureSerializedRmPartScanIsUnique(
        int $productionPlanningId,
        int $wipLabelId,
        ProductionPlanningTraceMap $traceMap,
        string $scannedPartCode,
        ?int $overrideIsSerializeRm = null,
        ?int $matchedAlternatePartId = null,
    ): array {
        $isSerializeRm = $overrideIsSerializeRm ?? (int) ($traceMap->part_is_serialize_rm ?? 0);
        if ($isSerializeRm !== 1) {
            return ['passed' => true, 'reason' => null];
        }

        $configuredPartId = (int) ($traceMap->part_id ?? 0);
        if ($configuredPartId <= 0) {
            return ['passed' => true, 'reason' => null];
        }
        // [Kiran-Designx | 2026-07-24] Serialize RM uniqueness is table-wide (not scoped to planning/stage)
        $duplicateQuery = WipLabelStageCheck::query()
            ->where('check_type', 'part')
            ->where('part_id', $configuredPartId)
            ->where('actual_value', $scannedPartCode)
            ->whereIn('status', [
                WipLabelStageCheck::STATUS_PASSED,
                WipLabelStageCheck::STATUS_BYPASS,
            ])
            ->where('wip_label_id', '!=', $wipLabelId);

        // [Kiran-Designx | 2026-07-03] Scope uniqueness to primary vs alternate without changing checklist part_id
        if ($matchedAlternatePartId > 0) {
            $duplicateQuery->where('alternate_part_id', $matchedAlternatePartId);
        } else {
            $duplicateQuery->whereNull('alternate_part_id');
        }

        if ($duplicateQuery->exists()) {
            return [
                'passed' => false,
                'reason' => 'Scanned part number should be unique',
            ];
        }

        return ['passed' => true, 'reason' => null];
    }

    /**
     * @return array{passed: bool, reason: string|null}
     */
    private function validatePartScanAgainstTraceMap(ProductionPlanningTraceMap $row, string $scannedPartCode): array
    {
        return $this->validatePartScanAgainstPartAttributes(
            $row->part_string_count,
            $row->part_serial_no_logic,
            $row->part_serial_start,
            $row->part_serial_end,
            $scannedPartCode
        );
    }

    /**
     * Returns configured alternate part id for this trace-map row, or null when none is assigned.
     */
    private function configuredAlternatePartIdForTraceMap(ProductionPlanningTraceMap $row): ?int
    {
        $modelStagePartId = (int) ($row->model_stage_part_id ?? 0);
        if ($modelStagePartId <= 0) {
            return null;
        }

        $alternatePartId = (int) ModelStagePart::query()
            ->where('id', $modelStagePartId)
            ->value('alternate_part_id');

        return $alternatePartId > 0 ? $alternatePartId : null;
    }

    /**
     * @return array{passed: bool, reason: string|null, alternate_part_id: int|null, alternate_is_serialize_rm: int|null}
     */
    private function validatePartScanAgainstAlternatePart(
        string $scannedPartCode,
        int $alternatePartId
    ): array {
        $failed = [
            'passed' => false,
            'reason' => null,
            'alternate_part_id' => null,
            'alternate_is_serialize_rm' => null,
        ];

        $alternatePart = Part::query()->find($alternatePartId, [
            'id',
            'string_count',
            'serial_no_logic',
            'serial_start',
            'serial_end',
            'is_serialize_rm',
        ]);

        if (! $alternatePart) {
            return $failed;
        }

        $validation = $this->validatePartScanAgainstPartAttributes(
            $alternatePart->string_count,
            $alternatePart->serial_no_logic,
            $alternatePart->serial_start,
            $alternatePart->serial_end,
            $scannedPartCode
        );

        if (! $validation['passed']) {
            return array_merge($failed, ['reason' => $validation['reason']]);
        }

        return [
            'passed' => true,
            'reason' => null,
            'alternate_part_id' => $alternatePartId,
            'alternate_is_serialize_rm' => (int) ($alternatePart->is_serialize_rm ?? 0),
        ];
    }

    /**
     * @return array{passed: bool, reason: string|null}
     */
    private function validatePartScanAgainstPartAttributes(
        mixed $stringCount,
        mixed $serialNoLogic,
        mixed $serialStart,
        mixed $serialEnd,
        string $scannedPartCode
    ): array {
        if ($stringCount !== null) {
            $expected = (int) $stringCount;
            $actualLen = strlen($scannedPartCode);
            if ($actualLen !== $expected) {
                return [
                    'passed' => false,
                    'reason' => sprintf(
                        'The scanned part code must be exactly %d characters long; received %d.',
                        $expected,
                        $actualLen
                    ),
                ];
            }
        }

        $definedSerialNo = trim((string) ($serialNoLogic ?? ''));
        if ($definedSerialNo !== '') {
            if (strpos($scannedPartCode, $definedSerialNo) === false) {
                return [
                    'passed' => false,
                    'reason' => sprintf(
                        'The scanned part code must contain the configured serial number %s.',
                        $definedSerialNo
                    ),
                ];
            }
        }

        $serialStartValue = trim((string) ($serialStart ?? ''));
        $serialEndValue = trim((string) ($serialEnd ?? ''));
        if ($serialStartValue !== '' && $serialEndValue !== '') {
            if (
                ! str_starts_with($scannedPartCode, $serialStartValue)
                || ! str_ends_with($scannedPartCode, $serialEndValue)
            ) {
                return [
                    'passed' => false,
                    'reason' => sprintf(
                        'The scanned part code must start with "%s" and end with "%s".',
                        $serialStartValue,
                        $serialEndValue
                    ),
                ];
            }
        }

        return ['passed' => true, 'reason' => null];
    }

    private function nextPendingPartTraceMap(
        WipLabel $wipLabel,
        Collection $partChecks,
        int $modelStageId
    ): ?ProductionPlanningTraceMap {
        $existingChecks = WipLabelStageCheck::query()
            ->where('wip_label_id', (int) $wipLabel->id)
            ->where('model_stage_id', $modelStageId)
            ->where('check_type', 'part')
            ->get()
            ->keyBy(fn (WipLabelStageCheck $row) => implode(':', [
                (int) ($row->wip_label_id ?? 0),
                (int) ($row->model_stage_id ?? 0),
                (int) ($row->part_id ?? 0),
            ]));

        foreach ($partChecks->sortBy('id')->values() as $check) {
            $partId = (int) ($check->part_id ?? 0);
            if ($partId <= 0) {
                continue;
            }
            $row = $existingChecks->get(implode(':', [
                (int) $wipLabel->id,
                $modelStageId,
                $partId,
            ]));
            if (! $row || ! WipLabelStageCheck::isPassEquivalent((int) $row->status)) {
                return $check;
            }
        }

        return null;
    }

    /**
     * Pick the prior-label station for this model stage using each row's configured
     * source_model_stage_id (not whichever print row matched the label most recently).
     */
    private function resolvePriorLabelStationFromCandidates(
        Collection $priorCandidates,
        int $productionPlanningId,
        string $scanned
    ): ?WipLabelStageCheck {
        if ($priorCandidates->isEmpty()) {
            return null;
        }

        if ($priorCandidates->count() === 1) {
            return $priorCandidates->first();
        }

        $matching = $priorCandidates->filter(function (WipLabelStageCheck $candidate) use ($productionPlanningId, $scanned) {
            $printCheck = $this->printCheckForPriorLabelStation(
                $productionPlanningId,
                (int) $candidate->wip_label_id,
                $candidate
            );

            return $this->scannedLabelMatchesPriorPrint($printCheck, $scanned);
        })->values();

        if ($matching->count() === 1) {
            return $matching->first();
        }

        if ($matching->count() > 1) {
            return $matching->sortBy('source_model_stage_id')->sortBy('id')->first();
        }

        return $priorCandidates->sortBy('source_model_stage_id')->sortBy('id')->first();
    }

    private function printCheckForPriorLabelStation(
        int $productionPlanningId,
        int $wipLabelId,
        WipLabelStageCheck $priorCheck
    ): ?WipLabelStageCheck {
        $srcModelStageId = (int) $priorCheck->source_model_stage_id;
        $printingMasterId = (int) $priorCheck->printing_master_id;
        if ($srcModelStageId <= 0 || $printingMasterId <= 0) {
            return null;
        }

        $sourceTraceMaps = ProductionPlanningTraceMap::query()
            ->where('production_planning_id', $productionPlanningId)
            ->where('model_stage_id', $srcModelStageId)
            ->orderBy('id')
            ->get();

        $printRef = null;
        foreach (WipPrintStageCheckKeys::expectedPrintStations($srcModelStageId, $sourceTraceMaps) as $station) {
            if ((int) ($station['printing_master_id'] ?? 0) === $printingMasterId) {
                $printRef = $station['reference_key'];
                break;
            }
        }
        if ($printRef === null) {
            return null;
        }

        return WipLabelStageCheck::query()
            ->where('wip_label_id', $wipLabelId)
            ->where('model_stage_id', $srcModelStageId)
            ->where('check_type', 'print')
            ->where('reference_key', $printRef)
            ->first();
    }

    private function scannedLabelMatchesPriorPrint(?WipLabelStageCheck $printCheck, string $scanned): bool
    {
        if (! $printCheck) {
            return false;
        }

        $expected = trim((string) ($printCheck->actual_value ?? ''));

        return $expected !== '' && strcasecmp($expected, $scanned) === 0;
    }
}
