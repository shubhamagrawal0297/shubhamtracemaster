<?php

namespace App\Http\Controllers\Api;

use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\ProductionPlanning;
use App\Models\ProductionPlanningStage;
use App\Models\ProductionPlanningTraceMap;
use App\Models\PrintingMaster;
use App\Models\WipLabel;
use App\Models\WipLabelScanLog;
use App\Models\WipLabelStageCheck;
use App\Services\WipLabelService;
use App\Services\WipLabelStationChecksGeneratorService;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use App\Services\WipLabelStageCheckTypeResolver;
use App\Support\WipPrintStageCheckKeys;

class WipGenerateController extends Controller
{
    protected WipLabelService $wipLabelService;

    protected WipLabelStageCheckTypeResolver $wipLabelStageCheckTypeResolver;

    public function __construct(
        WipLabelService $wipLabelService,
        WipLabelStageCheckTypeResolver $wipLabelStageCheckTypeResolver
    ) {
        $this->wipLabelService = $wipLabelService;
        $this->wipLabelStageCheckTypeResolver = $wipLabelStageCheckTypeResolver;
    }

    public function mqttGenerate(Request $request)
    {
        try {
            $input = $this->normalizeMqttGenerateInput($request);

            $validator = Validator::make($input, [
                'company_id' => 'required|exists:companies,id',
                'line_code' => 'required',
                'stage_code' => 'required',
                'production_planning_id' => 'nullable|integer|exists:production_plannings,id',
            ]);

            if ($validator->fails()) {
                return ApiResponse::error(
                    $validator->errors()->first(),
                    422,
                    $validator->errors()
                );
            }

            $companyId = (int) $input['company_id'];
            $lineCode = trim((string) $input['line_code']);
            $stageCode = trim((string) $input['stage_code']);

            $normalizedLineCode = strtolower($lineCode);
            $normalizedStageCode = strtolower($stageCode);
            $lineCodeCandidates = array_values(array_unique(array_filter([
                $lineCode,
                strtoupper($lineCode),
                $normalizedLineCode,
            ], static fn ($value) => $value !== '')));
            $stageCodeCandidates = array_values(array_unique(array_filter([
                $stageCode,
                strtoupper($stageCode),
                $normalizedStageCode,
            ], static fn ($value) => $value !== '')));

            $numericLineId = ctype_digit($lineCode) ? (int) $lineCode : null;
            $numericStageId = ctype_digit($stageCode) ? (int) $stageCode : null;

            $productionPlanningId = isset($input['production_planning_id'])
                ? (int) $input['production_planning_id']
                : null;

            $traceContext = $this->resolveMqttStationTraceContext(
                $companyId,
                $lineCodeCandidates,
                $normalizedLineCode,
                $numericLineId,
                $stageCodeCandidates,
                $normalizedStageCode,
                $numericStageId,
                $productionPlanningId
            );

            if ($traceContext === null) {
                return ApiResponse::error('No active MQTT WIP trace map found for this line and stage', 404);
            }

            $wipResult = $this->wipLabelService->generateSingleLabelForMqttStation(
                $traceContext['primary'],
                $traceContext['stage_rows']
            );

            $generatedRecords = collect($wipResult['generated_records'] ?? []);
            $firstLabel = $generatedRecords->first();

            if ($firstLabel instanceof WipLabel) {
                $stageTraceRows = $wipResult['stage_trace_rows'] ?? $traceContext['stage_rows'];
                $this->wipLabelService->dispatchMqttPostGenerateWork(
                    (int) $firstLabel->id,
                    (int) $firstLabel->model_stage_id,
                    $stageTraceRows instanceof Collection ? $stageTraceRows : collect($stageTraceRows)
                );
            }

            return ApiResponse::success([
                'wip_label_id' => $firstLabel instanceof WipLabel ? (int) $firstLabel->id : null,
                'wip_code' => $firstLabel instanceof WipLabel ? (string) $firstLabel->wip_code : null,
                'mqtt_print_queued' => $firstLabel instanceof WipLabel,
            ], 'WIP generated for MQTT station successfully');
        } catch (\Exception $e) {
            if (in_array((int) $e->getCode(), [404, 409, 422], true)) {
                return ApiResponse::error($e->getMessage(), (int) $e->getCode());
            }
            return ApiResponse::error($e->getMessage(), 500);
        }
    }

    public function planningGenerate(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'production_planning_id' => 'required|exists:production_plannings,id',
                'model_stage_id' => 'required|integer',
                'stage_id' => 'required|integer',
                'target_quantity' => 'required|numeric|min:1',
            ]);

            if ($validator->fails()) {
                return ApiResponse::error(
                    $validator->errors()->first(),
                    422,
                    $validator->errors()
                );
            }

            $query = ProductionPlanningTraceMap::where('production_planning_id', $request->production_planning_id)
                ->where('model_stage_id', $request->model_stage_id)
                ->where('stage_id', $request->stage_id);
            $records = $query->orderBy('stage_sequence')->orderBy('id')->get();
            if ($records->isEmpty() || ! (bool) ($records->first()->is_wip_stage ?? false)) {
                return ApiResponse::error("Requested stage is not a WIP generation stage", 422);
            }

            $modelStageId = (int) ($request->model_stage_id ?? $records->first()->model_stage_id);
            $stageId = (int) ($request->stage_id ?? $records->first()->stage_id);

            $planningStage = ProductionPlanningStage::query()
                ->where('production_planning_id', (int) $request->production_planning_id)
                ->where('model_stage_id', $modelStageId)
                ->first();

            if ($planningStage && (int) $planningStage->status === 2) {
                $planning = ProductionPlanning::withCount('wipLabels')
                    ->find((int) $request->production_planning_id);

                $totalGenerated = (int) ($planning?->wip_labels_count ?? 0);
                $plannedQuantity = (int) ($planning?->quantity ?? 0);

                return ApiResponse::success(
                    $this->enrichStageChecksPayloadWithWipCodes($request, [
                        'wip_label_data' => [
                            'planned_quantity' => $plannedQuantity,
                            'total_generated_wip' => $totalGenerated,
                            'remaining_quantity' => max($plannedQuantity - $totalGenerated, 0),
                        ],
                        'generated_records' => [],
                        'is_label_stage_passed' => false,
                        'is_planning_stage_completed' => true,
                        'is_stage_completed' => true,
                        'updated_at' => optional($planningStage->updated_at ?? now())->toISOString(),
                    ]),
                    'Stage is already completed.'
                );
            }

            $targetQuantity = (int) $request->target_quantity;

            $wipResult = $this->wipLabelService->generateAndCompleteStage(
                (int) $request->production_planning_id,
                (int) $modelStageId,
                (int) $stageId,
                $targetQuantity
            );

            return ApiResponse::success(
                $this->enrichStageChecksPayloadWithWipCodes($request, [
                    'wip_label_data' => $wipResult['wip_label_data'],
                    'generated_records' => $wipResult['generated_records'],
                    'is_label_stage_passed' => false,
                    'is_planning_stage_completed' => $wipResult['is_stage_completed'],
                    'is_stage_completed' => $wipResult['is_stage_completed'],
                    'updated_at' => $wipResult['updated_at'],
                ], $wipResult['generated_records'] ?? null),
                $wipResult['is_stage_completed']
                    ? 'This stage has been completed.'
                    : 'WIP generated successfully'
            );
        } catch (\Exception $e) {
            if (in_array((int) $e->getCode(), [404, 409, 422], true)) {
                return ApiResponse::error($e->getMessage(), (int) $e->getCode());
            }
            return ApiResponse::error($e->getMessage(), 500);
        }
    }

    public function wipLabels(Request $request, $production_planning_id)
    {
        try {
            $validator = Validator::make(
                array_merge($request->all(), ['production_planning_id' => $production_planning_id]),
                [
                    'production_planning_id' => 'required|exists:production_plannings,id',
                    'model_stage_id' => 'required|integer',
                    'limit' => 'nullable|integer|min:1',
                    'offset' => 'nullable|integer|min:0',
                    'list' => 'nullable|string|in:recent,pending_next_stage',
                    'search' => 'nullable|string|max:255',
                ]
            );

            if ($validator->fails()) {
                return ApiResponse::error(
                    $validator->errors()->first(),
                    422,
                    $validator->errors()
                );
            }

            $limit = (int) ($request->limit ?? 10);
            $offset = (int) ($request->offset ?? 0);
            $targetModelStageId = (int) $request->model_stage_id;
            $productionPlanningId = (int) $production_planning_id;
            $list = (string) ($request->input('list', 'recent'));
            $search = trim((string) ($request->input('search', '')));

            $result = DB::transaction(function () use (
                $productionPlanningId,
                $offset,
                $limit,
                $targetModelStageId,
                $list,
                $search
            ) {
                $nextStageMeta = $this->resolveNextStageMetaForWipStageList($productionPlanningId, $targetModelStageId);

                if ($list === 'pending_next_stage') {
                    $baseQuery = $this->buildPendingAtNextStageWipLabelsQuery(
                        $productionPlanningId,
                        $targetModelStageId,
                        $nextStageMeta
                    );
                } else {
                    $baseQuery = WipLabel::query()
                        ->where('production_planning_id', $productionPlanningId)
                        ->whereExists(function ($checksQuery) use ($productionPlanningId, $targetModelStageId) {
                            $checksQuery->select(DB::raw(1))
                                ->from('wip_label_stage_checks')
                                ->whereColumn('wip_label_stage_checks.wip_label_id', 'wip_labels.id')
                                ->where('wip_label_stage_checks.production_planning_id', $productionPlanningId)
                                ->where('wip_label_stage_checks.model_stage_id', $targetModelStageId)
                                ->where('wip_label_stage_checks.status', WipLabelStageCheck::STATUS_PASSED)
                                ->whereNull('wip_label_stage_checks.deleted_at');
                        });
                }

                $this->applyWipCodeSearchFilter($baseQuery, $search);

                $total = (clone $baseQuery)->count();

                $recordsQuery = (clone $baseQuery)
                    ->select(
                        'wip_labels.id',
                        'wip_labels.production_planning_id',
                        'wip_labels.model_stage_id',
                        'wip_labels.stage_id',
                        'wip_labels.wip_code',
                        'wip_labels.sequence_no',
                        'wip_labels.status',
                        'wip_labels.is_printed',
                        'wip_labels.is_unloaded',
                        'wip_labels.unloaded_at',
                        'wip_labels.created_at'
                    );

                if ($list === 'recent') {
                    $recordsQuery
                        ->joinSub(
                            $this->buildLatestStageCheckUpdatedAtSubquery($productionPlanningId, $targetModelStageId),
                            'stage_check_latest',
                            function ($join) {
                                $join->on('stage_check_latest.wip_label_id', '=', 'wip_labels.id');
                            }
                        )
                        ->addSelect('stage_check_latest.latest_stage_check_updated_at')
                        ->orderByDesc('stage_check_latest.latest_stage_check_updated_at')
                        ->orderByDesc('wip_labels.id');
                } else {
                    $recordsQuery->orderByDesc('wip_labels.id');
                }

                $records = $recordsQuery
                    ->offset($offset)
                    ->limit($limit)
                    ->get();

                $isWipStage = (bool) ProductionPlanningTraceMap::query()
                    ->where('production_planning_id', $productionPlanningId)
                    ->where('model_stage_id', $targetModelStageId)
                    ->value('is_wip_stage');

                $checksByWipId = WipLabelStageCheck::query()
                    ->where('production_planning_id', $productionPlanningId)
                    ->where('model_stage_id', $targetModelStageId)
                    ->whereIn('wip_label_id', $records->pluck('id')->all())
                    ->get()
                    ->groupBy('wip_label_id');

                $records = $this->attachWipLabelStationActivity($productionPlanningId, $targetModelStageId, $records);

                $records = $records
                    ->map(function (WipLabel $label) use ($checksByWipId, $isWipStage) {
                        $row = $label->toArray();
                        $stageChecks = ($checksByWipId->get($label->id) ?? collect())->values();
                        $statusName = $this->wipLabelListStatusNameFromStageChecks($stageChecks);
                        $row['station_status'] = strtolower($statusName);
                        $row['status_name'] = $statusName;
                        $displayAt = $this->resolveRecentScanDisplayAt($label, $stageChecks, $isWipStage);
                        $row['display_at'] = $displayAt?->toISOString();

                        return $row;
                    })
                    ->values();

                return [
                    'list' => $list,
                    'search' => $search !== '' ? $search : null,
                    'total' => $total,
                    'offset' => $offset,
                    'limit' => $limit,
                    'next_stage' => $nextStageMeta['next_stage_payload'],
                    'records' => $records,
                ];
            });

            return ApiResponse::success($result, "WIP labels fetched successfully");
        } catch (\Exception $e) {
            return ApiResponse::error($e->getMessage(), 500);
        }
    }

    /**
     * Recent Scans timestamp: latest wip_label_stage_checks.updated_at for this model stage.
     * Falls back to label creation time on WIP generation stage when no checks exist yet.
     *
     * @param  \Illuminate\Support\Collection<int, WipLabelStageCheck>  $stageChecks
     */
    private function resolveRecentScanDisplayAt(
        WipLabel $label,
        Collection $stageChecks,
        bool $isWipStage
    ): ?\Illuminate\Support\Carbon {
        $latestCheck = $stageChecks
            ->filter(fn (WipLabelStageCheck $check) => $check->updated_at !== null)
            ->sortByDesc(fn (WipLabelStageCheck $check) => $check->updated_at->timestamp)
            ->first();

        if ($latestCheck?->updated_at) {
            return $latestCheck->updated_at;
        }

        return $isWipStage ? $label->created_at : null;
    }

    /**
     * Optional partial match on wip_labels.wip_code.
     */
    private function applyWipCodeSearchFilter($query, ?string $search): void
    {
        $term = trim((string) $search);
        if ($term === '') {
            return;
        }

        $query->where('wip_labels.wip_code', 'like', '%' . $term . '%');
    }

    /**
     * Per-label MAX(updated_at) from wip_label_stage_checks for a planning + model stage.
     */
    private function buildLatestStageCheckUpdatedAtSubquery(int $productionPlanningId, int $modelStageId)
    {
        return DB::table('wip_label_stage_checks')
            ->select('wip_label_id', DB::raw('MAX(updated_at) as latest_stage_check_updated_at'))
            ->where('production_planning_id', $productionPlanningId)
            ->where('model_stage_id', $modelStageId)
            ->whereNull('deleted_at')
            ->groupBy('wip_label_id');
    }

    /**
     * @param  \Illuminate\Support\Collection<int, WipLabelStageCheck>  $stageChecks
     */
    private function wipLabelListStatusNameFromStageChecks(Collection $stageChecks): string
    {
        if ($stageChecks->isEmpty()) {
            return 'Pending';
        }

        $allCompleted = $stageChecks->every(
            fn (WipLabelStageCheck $check) => (int) $check->status === WipLabelStageCheck::STATUS_PASSED
        );

        return $allCompleted ? 'Completed' : 'Pending';
    }

    /**
     * @return array{
     *   next_model_stage_id: int|null,
     *   next_stage_name: string|null,
     *   next_check_type: string|null,
     *   next_reference_key: string|null,
     *   next_stage_payload: array{model_stage_id: int|null, name: string|null}|null
     * }
     */
    private function resolveNextStageMetaForWipStageList(int $productionPlanningId, int $targetModelStageId): array
    {
        $isWipStage = (bool) ProductionPlanningTraceMap::query()
            ->where('production_planning_id', $productionPlanningId)
            ->where('model_stage_id', $targetModelStageId)
            ->value('is_wip_stage');

        if (! $isWipStage) {
            return [
                'next_model_stage_id' => null,
                'next_stage_name' => null,
                'next_check_type' => null,
                'next_reference_key' => null,
                'next_stage_payload' => null,
            ];
        }

        /** @var WipLabelStationChecksGeneratorService $generator */
        $generator = app(WipLabelStationChecksGeneratorService::class);
        $nextModelStageId = $generator->resolveNextActiveModelStageId($productionPlanningId, $targetModelStageId);

        $nextStageName = null;
        if ($nextModelStageId !== null) {
            $nextStageName = ProductionPlanningTraceMap::query()
                ->where('production_planning_id', $productionPlanningId)
                ->where('model_stage_id', $nextModelStageId)
                ->value('stage_name');
        }

        $nextCheckType = $nextModelStageId !== null
            ? $this->wipLabelStageCheckTypeResolver->resolveForModelStageId($nextModelStageId)
            : null;
        $nextReferenceKey = $nextModelStageId !== null
            ? $this->wipLabelStageCheckTypeResolver->referenceKeyForModelStageId($nextModelStageId)
            : null;

        return [
            'next_model_stage_id' => $nextModelStageId,
            'next_stage_name' => $nextStageName !== null ? (string) $nextStageName : null,
            'next_check_type' => $nextCheckType,
            'next_reference_key' => $nextReferenceKey,
            'next_stage_payload' => $nextModelStageId !== null ? [
                'model_stage_id' => $nextModelStageId,
                'name' => $nextStageName !== null ? (string) $nextStageName : null,
            ] : null,
        ];
    }

    /**
     * WIP labels fully completed at the current WIP stage but not yet entry-scanned at the next Active stage.
     *
     * @param  array{
     *   next_model_stage_id: int|null,
     *   next_stage_name: string|null,
     *   next_check_type: string|null,
     *   next_reference_key: string|null,
     *   next_stage_payload: array{model_stage_id: int|null, name: string|null}|null
     * }  $nextStageMeta
     */
    private function buildPendingAtNextStageWipLabelsQuery(
        int $productionPlanningId,
        int $targetModelStageId,
        array $nextStageMeta
    ) {
        $nextModelStageId = $nextStageMeta['next_model_stage_id'] ?? null;

        $query = WipLabel::query()->where('production_planning_id', $productionPlanningId);

        if ($nextModelStageId === null) {
            return $query->whereRaw('1 = 0');
        }

        // [Kiran-Designx | 2026-08-13] Pending Scan (next stage) lists printed WIP labels only
        return $query
            ->where('is_printed', true)
            ->where(function ($unloadQuery) {
                $unloadQuery->where('is_unloaded', false)
                    ->orWhereNull('is_unloaded');
            })
            ->whereExists(function ($pendingNextStageQuery) use ($productionPlanningId, $nextModelStageId) {
                $pendingNextStageQuery->select(DB::raw(1))
                    ->from('wip_label_stage_checks as next_pending_checks')
                    ->whereColumn('next_pending_checks.wip_label_id', 'wip_labels.id')
                    ->where('next_pending_checks.production_planning_id', $productionPlanningId)
                    ->where('next_pending_checks.model_stage_id', $nextModelStageId)
                    ->whereNotIn('next_pending_checks.status', [
                        WipLabelStageCheck::STATUS_PASSED,
                        WipLabelStageCheck::STATUS_BYPASS,
                    ])
                    ->whereNull('next_pending_checks.deleted_at');
            });
    }

    /**
     * @param  \Illuminate\Support\Collection<int, WipLabel>  $records
     * @return \Illuminate\Support\Collection<int, WipLabel>
     */
    private function attachWipLabelStationActivity(
        int $productionPlanningId,
        int $targetModelStageId,
        Collection $records
    ): Collection
    {
        if ($records->isEmpty()) {
            return $records;
        }

        $wipIds = $records->pluck('id')->all();
        $traceMapsForTargetStage = ProductionPlanningTraceMap::query()
            ->where('production_planning_id', $productionPlanningId)
            ->where('model_stage_id', $targetModelStageId)
            ->orderBy('id')
            ->get();

        $checksByWipId = WipLabelStageCheck::query()
            ->where('production_planning_id', $productionPlanningId)
            ->whereIn('wip_label_id', $wipIds)
            ->where('model_stage_id', $targetModelStageId)
            ->get()
            ->groupBy('wip_label_id');

        $stagePassLogs = WipLabelScanLog::query()
            ->where('production_planning_id', $productionPlanningId)
            ->whereIn('wip_label_id', $wipIds)
            ->where('model_stage_id', $targetModelStageId)
            ->where('scan_type', 'stage_pass')
            ->orderByDesc('scanned_at')
            ->get()
            ->groupBy('wip_label_id');

        return $records->map(function (WipLabel $label) use (
            $productionPlanningId,
            $traceMapsForTargetStage,
            $checksByWipId,
            $stagePassLogs
        ) {
            $checksForStage = ($checksByWipId->get($label->id) ?? collect())->values();

            $processList = $this->buildProcessList(
                $productionPlanningId,
                $traceMapsForTargetStage,
                (string) $label->wip_code,
                false,
                $checksForStage
            );

            $passLog = ($stagePassLogs->get($label->id) ?? collect())
                ->sortByDesc(fn (WipLabelScanLog $log) => $log->scanned_at?->timestamp ?? 0)
                ->first();

            $stationPassed = $passLog !== null || $this->isWipStationProcessListFullyPassed($processList);
            $stationPassedAt = $passLog && $passLog->scanned_at ? $passLog->scanned_at->toISOString() : null;

            $activity = $this->deriveWipLabelStationActivity($stationPassed, $processList);

            $label->setAttribute('station_passed', $stationPassed);
            $label->setAttribute('station_passed_at', $stationPassedAt);
            $label->setAttribute('station_activity_status', $activity);

            return $label;
        });
    }

    private function deriveWipLabelStationActivity(bool $stationPassed, array $processList): string
    {
        if ($stationPassed) return 'completed';
        if ($processList === []) return 'pending';

        $hasFailed = false;
        $allPassed = true;
        foreach ($processList as $step) {
            $st = (string) ($step['status'] ?? '');
            if ($st === 'failed') $hasFailed = true;
            if ($st !== 'passed') $allPassed = false;
        }

        if ($hasFailed) return 'failed';
        if ($allPassed) return 'completed';

        foreach ($processList as $step) {
            if (in_array((string) ($step['status'] ?? ''), ['in_progress', 'passed'], true)) {
                return 'in_progress';
            }
        }

        return 'pending';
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
        if ($traceMaps->isEmpty()) return [];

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

        $processes = [];
        $step = 1;
        $resolvedWipCheckType = $this->wipLabelStageCheckTypeResolver->resolveForModelStageId($modelStageId);
        $wipChecksForStatus = ! $resolvedWipCheckType
            ? collect()
            : $stageChecks->where('check_type', $resolvedWipCheckType);

        $processes[] = [
            'step_no' => $step++,
            'process_type' => 'wip_label',
            'label' => $isWipStage ? 'WIP Generate' : 'WIP Scan',
            'station_id' => $this->stationIdFromStageChecks($wipChecksForStatus),
            ...$this->formatStatusPayload($wipChecksForStatus),
        ];

        $partTraceMaps = $traceMaps->where('check_type', 'part')->values();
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
            if (is_string($decoded)) $decoded = json_decode($decoded, true);
            $rules = is_array($decoded) ? ($decoded['rules'] ?? []) : [];
            return !empty($rules);
        });

        if ($hasMqtt) {
            $mqttChecks = $stageChecks->where('check_type', 'mqtt');
            $processes[] = [
                'step_no' => $step++,
                'process_type' => 'mqtt',
                'label' => 'MQTT',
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
                    $printKind = (string) ($station['print_kind'] ?? \App\Models\ModelStagePrintConfig::PRINT_KIND_NEW_LABEL);
                    $isReusePrint = \App\Support\PrintStageReuseSupport::isReusePrintKind($printKind);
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
                        ...$this->formatStatusPayload($checksForStation),
                    ];
                }
            }
        }

        return $processes;
    }

    private function isWipStationProcessListFullyPassed(array $processList): bool
    {
        if ($processList === []) return false;
        foreach ($processList as $step) {
            if (($step['status'] ?? '') !== 'passed') return false;
        }
        return true;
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

        return [
            'status' => $this->deriveStatus($total, $pending, $inProgress, $passed, $failed, $bypass),
            'is_performed' => $performed > 0,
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
        if ($total <= 0) return 'pending';
        if ($failed > 0) return 'failed';
        if ($pending > 0 || $inProgress > 0) return 'in_progress';
        if (($passed + $bypass) === $total) return 'passed';
        return 'pending';
    }

    private function isPrintingEnabled(?string $labelOption): bool
    {
        $value = strtolower(trim((string) $labelOption));
        if ($value === '') return false;
        return !in_array($value, ['na', 'none', 'no', 'no_print', 'without_printing'], true);
    }

    /**
     * One {@see ProductionPlanningTraceMap} query: resolve the active MQTT WIP row and all
     * trace-map rows for that planning + model stage (current stage stations only).
     *
     * @return array{primary: ProductionPlanningTraceMap, stage_rows: Collection<int, ProductionPlanningTraceMap>}|null
     */
    private function resolveMqttStationTraceContext(
        int $companyId,
        array $lineCodeCandidates,
        string $normalizedLineCode,
        ?int $numericLineId,
        array $stageCodeCandidates,
        string $normalizedStageCode,
        ?int $numericStageId,
        ?int $productionPlanningId = null
    ): ?array {
        $rows = ProductionPlanningTraceMap::query()
            ->where('company_id', $companyId)
            ->where('is_wip_stage', true)
            ->whereIn('stage_validation_type', ['mqtt','manual'])
            ->when($productionPlanningId !== null, function ($query) use ($productionPlanningId) {
                $query->where('production_planning_id', $productionPlanningId);
            })
            ->when($productionPlanningId === null, function ($query) {
                $query->where(function ($inner) {
                    $inner->where('planning_status', 1)
                        ->orWhereNull('planning_status');
                })
                    ->where(function ($inner) {
                        $inner->where('planning_stage_status', '!=', 2)
                            ->orWhereNull('planning_stage_status');
                    });
            })
            ->where(function ($query) use ($lineCodeCandidates, $normalizedLineCode, $numericLineId) {
                $query->whereIn('line_code', $lineCodeCandidates)
                    ->orWhereRaw('LOWER(COALESCE(line_code, "")) = ?', [$normalizedLineCode]);
                if ($numericLineId !== null) {
                    $query->orWhere('line_id', $numericLineId);
                }
            })
            ->where(function ($query) use ($stageCodeCandidates, $normalizedStageCode, $numericStageId) {
                $query->whereIn('stage_code', $stageCodeCandidates)
                    ->orWhereRaw('LOWER(COALESCE(stage_code, "")) = ?', [$normalizedStageCode]);
                if ($numericStageId !== null) {
                    $query->orWhere('stage_id', $numericStageId)
                        ->orWhere('model_stage_id', $numericStageId);
                }
            })
            ->when($productionPlanningId === null, fn ($query) => $query->orderByDesc('production_planning_id'))
            ->orderBy('stage_sequence')
            ->orderBy('id')
            ->get();

        if ($rows->isEmpty()) {
            return null;
        }

        $primary = $rows->first();
        $stageRows = $rows
            ->where('production_planning_id', $primary->production_planning_id)
            ->where('model_stage_id', $primary->model_stage_id)
            ->values();

        return [
            'primary' => $primary,
            'stage_rows' => $stageRows,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function normalizeMqttGenerateInput(Request $request): array
    {
        $base = $request->all();
        $raw = trim((string) $request->getContent());
        $decodedRaw = [];
        if ($raw !== '') {
            $json = json_decode($raw, true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($json)) {
                $decodedRaw = $json;
            }
        }

        $payloadValue = $base['payload'] ?? $decodedRaw['payload'] ?? null;
        $decodedPayload = [];
        if (is_string($payloadValue)) {
            $json = json_decode($payloadValue, true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($json)) {
                $decodedPayload = $json;
            }
        } elseif (is_array($payloadValue)) {
            $decodedPayload = $payloadValue;
        }

        $sources = [$base, $decodedRaw, $decodedPayload];
        foreach ($sources as $source) {
            if (isset($source['data']) && is_array($source['data'])) {
                $sources[] = $source['data'];
            }
            if (isset($source['payload']) && is_array($source['payload'])) {
                $sources[] = $source['payload'];
            }
        }

        $pick = function (array $keys) use ($sources) {
            foreach ($sources as $source) {
                foreach ($keys as $key) {
                    if (array_key_exists($key, $source) && $source[$key] !== null && $source[$key] !== '') {
                        return $source[$key];
                    }
                }
            }
            return null;
        };

        return [
            'company_id' => $pick(['company_id', 'companyId', 'company']),
            'line_code' => $pick(['line_code', 'lineCode', 'line_id', 'lineId', 'line']),
            'stage_code' => $pick(['stage_code', 'stageCode', 'stage_id', 'stageId', 'stage']),
            'production_planning_id' => $pick([
                'production_planning_id',
                'productionPlanningId',
                'planning_id',
                'planningId',
            ]),
        ];
    }

    /**
     * @param  mixed  $generatedRecords
     * @return array<string, mixed>
     */
    private function enrichStageChecksPayloadWithWipCodes(Request $request, array $payload, mixed $generatedRecords = null): array
    {
        $codes = [];

        $req = $request->input('wip_code');
        if (is_string($req) && trim($req) !== '') {
            $codes[] = trim($req);
        }

        if ($generatedRecords !== null) {
            foreach (collect($generatedRecords) as $row) {
                $c = is_object($row) ? ($row->wip_code ?? null) : ($row['wip_code'] ?? null);
                if (is_string($c) && $c !== '') {
                    $codes[] = $c;
                }
            }
        }

        $codes = array_values(array_unique($codes));

        if ($codes === []) {
            $latest = WipLabel::query()
                ->where('production_planning_id', (int) $request->production_planning_id)
                ->orderByDesc('id')
                ->value('wip_code');
            if (is_string($latest) && $latest !== '') {
                $codes[] = $latest;
            }
        }

        return array_merge($payload, [
            'wip_codes' => $codes,
            'wip_code' => $codes[0] ?? null,
        ]);
    }
}
