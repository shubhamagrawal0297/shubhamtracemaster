<?php

namespace App\Services;

use App\Models\ModelStage;
use App\Models\ModelStageScanType;
use App\Models\ProductionPlanning;
use App\Models\ProductionPlanningTraceMap;
use App\Models\WipLabel;
use App\Models\WipLabelStageCheck;
use App\Support\WipPrintStageCheckKeys;
use Illuminate\Support\Collection;

class StageConfigSyncService
{
    /**
     * When true, all calls to syncWipLabelStageChecksForStage are skipped.
     * Used by the controller's bulk-save path to suppress the per-row observer
     * fires that happen inside the DB transaction; a single syncAll() call after
     * DB::commit() handles the full sync correctly instead.
     */
    private static bool $suppressSync = false;

    public static function suppressSync(): void
    {
        self::$suppressSync = true;
    }

    public static function resumeSync(): void
    {
        self::$suppressSync = false;
    }

    public function __construct(
        protected PlanningStageCompletionService $planningStageCompletionService,
        protected WipLabelStageCheckTypeResolver $wipLabelStageCheckTypeResolver,
        protected WipLabelJourneyService $wipLabelJourneyService,
        protected ProductionPlanningTraceMapService $productionPlanningTraceMapService,
    ) {
    }

    public function syncScanType(int $modelStageId): void
    {
        $this->syncWipLabelStageChecksForStage($modelStageId);
    }

    public function syncParts(int $modelStageId): void
    {
        $this->syncWipLabelStageChecksForStage($modelStageId);
    }

    public function syncMqtt(int $modelStageId): void
    {
        $this->syncWipLabelStageChecksForStage($modelStageId);
    }

    public function syncPrint(int $modelStageId): void
    {
        $this->syncWipLabelStageChecksForStage($modelStageId);
    }

    /**
     * Run full stage checklist synchronization once after configuration save.
     */
    public function syncAll(int $modelStageId): void
    {
        $this->syncWipLabelStageChecksForStage($modelStageId);
    }

    public function syncWipLabelStageChecksForStage(int $modelStageId): void
    {
        if (self::$suppressSync || $modelStageId <= 0) {
            return;
        }

        $candidatePlanningIds = ProductionPlanningTraceMap::query()
            ->where('model_stage_id', $modelStageId)
            ->pluck('production_planning_id')
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id > 0)
            ->unique()
            ->values()
            ->all();

        if ($candidatePlanningIds === []) {
            return;
        }

        // [Kiran-Designx | 2026-08-11] Sync only Active/Paused plannings; skip missing, soft-deleted, completed, inactive
        $planningIds = ProductionPlanning::query()
            ->whereIn('id', $candidatePlanningIds)
            ->whereNull('deleted_at')
            ->whereIn('status', [1, 3]) // 1 Active, 3 Paused
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        if ($planningIds === []) {
            return;
        }

        // Hoist queries that are identical for every planning sharing this model_stage_id.
        // configuredPrimaryScanDescriptorsForStage and ModelStageScanType both only depend
        // on $modelStageId, so querying them once (instead of once per planning) eliminates
        // N redundant round-trips when many plannings share the same model stage.
        $modelStageRow = ModelStage::select('production_model_id')
            ->where('id', $modelStageId)
            ->first();
        $productionModelId = (int) ($modelStageRow?->production_model_id ?? 0);

        $configuredPrimaryDescriptors = $this->wipLabelJourneyService
            ->configuredPrimaryScanDescriptorsForStage($modelStageId, $productionModelId);

        $scanTypeConfigs = ModelStageScanType::query()
            ->where('model_stage_id', $modelStageId)
            ->get(['scan_kind']);
        $hasConfiguredScanTypes = $scanTypeConfigs->isNotEmpty();
        $allConfiguredNoScan = $hasConfiguredScanTypes
            && $scanTypeConfigs->every(fn ($cfg) => (string) ($cfg->scan_kind ?? '') === ModelStageScanType::KIND_NO_SCAN);

        foreach ($planningIds as $productionPlanningId) {
            // Always refresh planning trace-map snapshot first so checklist sync uses
            // latest model-stage configuration for this exact model_stage_id.
            $this->productionPlanningTraceMapService->rebuild($productionPlanningId, $modelStageId);

            $stageTraceRows = ProductionPlanningTraceMap::query()
                ->where('production_planning_id', $productionPlanningId)
                ->where('model_stage_id', $modelStageId)
                ->orderBy('id')
                ->get();

            if ($stageTraceRows->isEmpty()) {
                continue;
            }

            $expected = $this->expectedChecksForStage(
                $modelStageId,
                $stageTraceRows,
                $configuredPrimaryDescriptors,
                $scanTypeConfigs,
                $hasConfiguredScanTypes,
                $allConfiguredNoScan
            );

            $wipLabelIds = WipLabel::query()
                ->where('production_planning_id', $productionPlanningId)
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();

            if ($wipLabelIds === []) {
                continue;
            }

            $existingChecksByLabelId = WipLabelStageCheck::query()
                ->where('production_planning_id', $productionPlanningId)
                ->where('model_stage_id', $modelStageId)
                ->whereIn('wip_label_id', $wipLabelIds)
                ->get()
                ->groupBy('wip_label_id');

            // Rows to create are collected here and bulk-inserted once after the loop,
            // replacing the original per-label individual INSERT calls.
            $pendingInserts = [];
            $labelsNewlyCompleted = [];

            foreach ($wipLabelIds as $wipLabelId) {
                $existingRows = $existingChecksByLabelId->get($wipLabelId, collect());

                // If this label has no pending stations left for this stage, treat it as
                // finalized and do not mutate checklist rows on later config changes.
                // Still run sync when failed stations exist so obsolete failed rows can be pruned.
                if (
                    $this->hasNoPendingChecksForLabelStage($existingRows)
                    && ! $existingRows->contains(
                        fn ($row) => (int) $row->status === WipLabelStageCheck::STATUS_FAILED
                    )
                ) {
                    continue;
                }

                if ($this->isLabelStageFullyComplete($existingRows)) {
                    continue;
                }

                $wasFullyComplete = $this->isLabelStageFullyComplete($existingRows);

                $existingChecksByLabelId->put($wipLabelId, $this->syncLabelForStage(
                    $productionPlanningId,
                    $modelStageId,
                    $wipLabelId,
                    $expected,
                    $existingRows,
                    $pendingInserts
                ));

                if (
                    ! $wasFullyComplete
                    && $this->isLabelStageFullyComplete($existingChecksByLabelId->get($wipLabelId, collect()))
                ) {
                    $labelsNewlyCompleted[] = $wipLabelId;
                }
            }

            // Bulk-insert all new check rows in one statement instead of one INSERT per label.
            if ($pendingInserts !== []) {
                $now = now()->toDateTimeString();
                foreach ($pendingInserts as &$r) {
                    $r['created_at'] = $now;
                    $r['updated_at'] = $now;
                }
                unset($r);
                foreach (array_chunk($pendingInserts, 500) as $chunk) {
                    WipLabelStageCheck::insert($chunk);
                }
            }

            // Global planning-stage rollup once per (planning × stage).
            $isGlobalComplete = $this->planningStageCompletionService->syncStageCompletionStatus(
                $productionPlanningId,
                $modelStageId
            );

            // When config deletion removes the last pending station for a label (part / mqtt /
            // print / primary), advance that label to the next active stage without re-running
            // global completion checks per label.
            if (! $isGlobalComplete && $labelsNewlyCompleted !== []) {
                foreach (array_values(array_unique($labelsNewlyCompleted)) as $wipLabelId) {
                    $this->planningStageCompletionService->maybeMaterializeNextStageForWipLabel(
                        $productionPlanningId,
                        $modelStageId,
                        (int) $wipLabelId
                    );
                }
            }
        }
    }

    /**
     * @param  Collection  $configuredPrimaryDescriptors  pre-computed; shared across all plannings
     * @param  Collection  $scanTypeConfigs               pre-computed; shared across all plannings
     * @return array{
     *   primary: list<array<string,mixed>>,
     *   part: list<array<string,mixed>>,
     *   mqtt: list<array<string,mixed>>,
     *   print: list<array<string,mixed>>
     * }
     */
    private function expectedChecksForStage(
        int $modelStageId,
        Collection $stageTraceRows,
        Collection $configuredPrimaryDescriptors,
        Collection $scanTypeConfigs,
        bool $hasConfiguredScanTypes,
        bool $allConfiguredNoScan
    ): array {
        $stageId = (int) ($stageTraceRows->first()->stage_id ?? 0);

        $primary = [];

        foreach ($configuredPrimaryDescriptors as $desc) {
            $checkType = (string) ($desc->check_type ?? '');
            $referenceKey = (string) ($desc->reference_key ?? '');
            if ($checkType === '' || $referenceKey === '') {
                continue;
            }
            $primary[] = [
                'check_type' => $checkType,
                'reference_key' => $referenceKey,
                'part_id' => null,
                'stage_id' => $stageId,
                'trace_map_id' => null,
                'printing_master_id' => $desc->printing_master_id !== null ? (int) $desc->printing_master_id : null,
                'source_model_stage_id' => $desc->source_model_stage_id !== null ? (int) $desc->source_model_stage_id : null,
                'parameter_key' => null,
                'expected_value' => null,
            ];
        }

        if ($primary === [] && (! $hasConfiguredScanTypes || $allConfiguredNoScan)) {
            $primaryCheckType = $this->wipLabelStageCheckTypeResolver->resolveForModelStageId($modelStageId);
            $primaryReferenceKey = $this->wipLabelStageCheckTypeResolver->referenceKeyForModelStageId($modelStageId);
            if ($primaryCheckType && $primaryReferenceKey) {
                $primary[] = [
                    'check_type' => $primaryCheckType,
                    'reference_key' => $primaryReferenceKey,
                    'part_id' => null,
                    'stage_id' => $stageId,
                    'trace_map_id' => null,
                    'printing_master_id' => null,
                    'source_model_stage_id' => null,
                    'parameter_key' => null,
                    'expected_value' => null,
                ];
            }
        }

        $part = [];
        foreach ($stageTraceRows->where('check_type', 'part') as $traceMap) {
            $partId = (int) ($traceMap->part_id ?? 0);
            if ($partId <= 0) {
                continue;
            }
            $part[] = [
                'check_type' => 'part',
                'reference_key' => 'part:' . $partId,
                'part_id' => $partId,
                'stage_id' => (int) ($traceMap->stage_id ?? $stageId),
                'trace_map_id' => (int) ($traceMap->id ?? 0) ?: null,
                'printing_master_id' => null,
                'source_model_stage_id' => null,
                'parameter_key' => null,
                'expected_value' => (string) ($traceMap->part_nomenclature_value ?? ''),
            ];
        }

        $mqtt = [];
        foreach ($stageTraceRows as $traceMap) {
            if (strtolower((string) ($traceMap->stage_validation_type ?? '')) !== 'mqtt') {
                continue;
            }
            if (! in_array((string) ($traceMap->check_type ?? ''), ['mqtt', 'rule'], true)) {
                continue;
            }
            $decoded = $traceMap->rules_json;
            if (is_string($decoded)) {
                $decoded = json_decode($decoded, true);
            }
            $rules = is_array($decoded) ? ($decoded['rules'] ?? []) : [];
            foreach ($rules as $rule) {
                $ruleId = (int) ($rule['id'] ?? 0);
                $mqtt[] = [
                    'check_type' => 'mqtt',
                    'reference_key' => 'mqtt:' . ($ruleId > 0 ? $ruleId : (int) $traceMap->id),
                    'part_id' => null,
                    'stage_id' => (int) ($traceMap->stage_id ?? $stageId),
                    'trace_map_id' => (int) ($traceMap->id ?? 0) ?: null,
                    'printing_master_id' => null,
                    'source_model_stage_id' => null,
                    'parameter_key' => (string) ($rule['parameter_key'] ?? ''),
                    'expected_value' => json_encode([
                        'operator' => $rule['rule_operator'] ?? null,
                        'value' => $rule['rule_value'] ?? null,
                        'min' => $rule['rule_min_value'] ?? null,
                        'max' => $rule['rule_max_value'] ?? null,
                    ]),
                ];
            }
        }

        $print = [];
        $requiresPrinting = $stageTraceRows->contains(function ($traceMap) {
            return $this->isPrintingEnabled((string) ($traceMap->stage_label_option ?? ''));
        });
        if ($requiresPrinting) {
            $printStations = WipPrintStageCheckKeys::expectedPrintStations($modelStageId, $stageTraceRows);
            $fallbackPrintingMasterId = (int) ($stageTraceRows->pluck('printing_master_id')
                ->map(fn ($id) => (int) $id)
                ->first(fn ($id) => $id > 0) ?? 0);
            foreach ($printStations as $station) {
                $referenceKey = (string) ($station['reference_key'] ?? '');
                if ($referenceKey === '') {
                    continue;
                }
                $printingMasterId = isset($station['printing_master_id']) ? (int) $station['printing_master_id'] : 0;
                if ($printingMasterId <= 0) {
                    $printingMasterId = $fallbackPrintingMasterId;
                }
                $print[] = [
                    'check_type' => 'print',
                    'reference_key' => $referenceKey,
                    'part_id' => null,
                    'stage_id' => $stageId,
                    'trace_map_id' => null,
                    'printing_master_id' => $printingMasterId > 0 ? $printingMasterId : null,
                    'source_model_stage_id' => isset($station['source_model_stage_id'])
                        ? ((int) $station['source_model_stage_id'] ?: null)
                        : null,
                    'parameter_key' => null,
                    'expected_value' => null,
                ];
            }
        }

        return [
            'primary' => $this->dedupeByIdentity($primary),
            'part' => $this->dedupeByIdentity($part),
            'mqtt' => $this->dedupeByIdentity($mqtt),
            'print' => $this->dedupeByIdentity($print),
        ];
    }

    private function syncLabelForStage(
        int $productionPlanningId,
        int $modelStageId,
        int $wipLabelId,
        array $expected,
        Collection $existingRows,
        array &$pendingInserts
    ): Collection {
        $existingByIdentity = [];
        foreach ($existingRows as $existing) {
            $existingByIdentity[$this->identityForExistingCheck($existing)] = $existing;
        }

        foreach (['primary', 'part', 'mqtt', 'print'] as $bucket) {
            foreach ($expected[$bucket] as $row) {
                $this->upsertExpectedCheck(
                    $productionPlanningId,
                    $modelStageId,
                    $wipLabelId,
                    $row,
                    $existingRows,
                    $existingByIdentity,
                    $pendingInserts
                );
            }
        }

        return $this->deleteObsoletePendingChecks(
            $productionPlanningId,
            $expected,
            $existingRows
        );
    }

    private function upsertExpectedCheck(
        int $productionPlanningId,
        int $modelStageId,
        int $wipLabelId,
        array $row,
        Collection $existingRows,
        array &$existingByIdentity,
        array &$pendingInserts
    ): void {
        $existing = $existingByIdentity[$this->identityForExpectedRow($row)] ?? null;
        if ($existing) {
            $existing->forceFill([
                'stage_id' => $row['stage_id'],
                'trace_map_id' => $row['trace_map_id'],
                'printing_master_id' => $row['printing_master_id'],
                'source_model_stage_id' => $row['source_model_stage_id'],
                'parameter_key' => $row['parameter_key'],
                'expected_value' => $row['expected_value'],
                'reference_key' => $row['reference_key'],
                'part_id' => $row['part_id'],
            ]);

            if ($existing->isDirty()) {
                $existing->save();
            }

            return;
        }

        // Collect for bulk insert instead of issuing one INSERT per row.
        // Not adding to $existingRows / $existingByIdentity is safe:
        //  - deleteObsoletePendingChecks only deletes rows that are NOT in $expected;
        //    newly added rows ARE in $expected so they would never be deleted.
        //  - $expectedChecksForStage already deduplicates by identity, so the same
        //    identity cannot appear twice within one label's expected set.
        $pendingInserts[] = [
            'production_planning_id' => $productionPlanningId,
            'wip_label_id' => $wipLabelId,
            'model_stage_id' => $modelStageId,
            'stage_id' => $row['stage_id'],
            'trace_map_id' => $row['trace_map_id'],
            'printing_master_id' => $row['printing_master_id'],
            'source_model_stage_id' => $row['source_model_stage_id'],
            'check_type' => $row['check_type'],
            'reference_key' => $row['reference_key'],
            'part_id' => $row['part_id'],
            'parameter_key' => $row['parameter_key'],
            'status' => WipLabelStageCheck::STATUS_PENDING,
            'expected_value' => $row['expected_value'],
        ];
    }

    private function deleteObsoletePendingChecks(
        int $productionPlanningId,
        array $expected,
        Collection $existingRows
    ): Collection {
        $partAllowed = $this->flipIntegers(array_map(fn ($r) => (int) ($r['part_id'] ?? 0), $expected['part']));
        $mqttAllowed = $this->flipStrings(array_map(fn ($r) => (string) ($r['reference_key'] ?? ''), $expected['mqtt']));
        $printAllowed = $this->flipStrings(array_map(fn ($r) => (string) ($r['reference_key'] ?? ''), $expected['print']));
        $primaryTypes = WipLabelJourneyService::primaryScanCheckTypes();
        $primaryAllowedByType = [];
        foreach ($primaryTypes as $checkType) {
            $keys = array_values(array_filter(array_map(
                fn ($r) => (string) ($r['reference_key'] ?? ''),
                array_filter($expected['primary'], fn ($r) => (string) ($r['check_type'] ?? '') === $checkType)
            )));
            $primaryAllowedByType[$checkType] = $this->flipStrings($keys);
        }

        $idsToDelete = [];
        foreach ($existingRows as $row) {
            if (! $this->isObsoleteCheckDeletableStatus((int) $row->status)) {
                continue;
            }

            $checkType = (string) ($row->check_type ?? '');
            $delete = false;

            if ($checkType === 'part') {
                $partId = (int) ($row->part_id ?? 0);
                $delete = $partAllowed === [] || ! isset($partAllowed[$partId]);
            } elseif ($checkType === 'mqtt') {
                $key = (string) ($row->reference_key ?? '');
                $delete = $mqttAllowed === [] || ! isset($mqttAllowed[$key]);
            } elseif ($checkType === 'print') {
                $key = (string) ($row->reference_key ?? '');
                $delete = $printAllowed === [] || ! isset($printAllowed[$key]);
            } elseif (in_array($checkType, $primaryTypes, true)) {
                $allowed = $primaryAllowedByType[$checkType] ?? [];
                $key = (string) ($row->reference_key ?? '');
                $delete = $allowed === [] || ! isset($allowed[$key]);
            }

            if ($delete) {
                $idsToDelete[] = (int) $row->id;
            }
        }

        if ($idsToDelete !== []) {
            WipLabelStageCheck::query()
                ->where('production_planning_id', $productionPlanningId)
                ->whereIn('id', $idsToDelete)
                ->forceDelete();
        }

        $deleteLookup = $this->flipIntegers($idsToDelete);
        return $existingRows->reject(
            fn ($row) => isset($deleteLookup[(int) ($row->id ?? 0)])
        )->values();
    }

    private function isLabelStageFullyComplete(Collection $rows): bool
    {
        return $rows->isNotEmpty() && $rows->every(
            fn ($row) => in_array((int) $row->status, [WipLabelStageCheck::STATUS_PASSED, WipLabelStageCheck::STATUS_BYPASS], true)
        );
    }

    private function hasNoPendingChecksForLabelStage(Collection $rows): bool
    {
        if ($rows->isEmpty()) {
            return false;
        }

        return ! $rows->contains(fn ($row) => (int) $row->status === WipLabelStageCheck::STATUS_PENDING);
    }

    private function isObsoleteCheckDeletableStatus(int $status): bool
    {
        return in_array($status, [
            WipLabelStageCheck::STATUS_PENDING,
            WipLabelStageCheck::STATUS_FAILED,
        ], true);
    }

    /**
     * @param  list<array<string,mixed>>  $rows
     * @return list<array<string,mixed>>
     */
    private function dedupeByIdentity(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            $checkType = (string) ($row['check_type'] ?? '');
            $identity = $checkType === 'part'
                ? $checkType . ':' . (int) ($row['part_id'] ?? 0)
                : $checkType . ':' . (string) ($row['reference_key'] ?? '');
            $out[$identity] = $row;
        }

        return array_values($out);
    }

    private function identityForExpectedRow(array $row): string
    {
        $checkType = (string) ($row['check_type'] ?? '');

        return $checkType === 'part'
            ? $checkType . ':' . (int) ($row['part_id'] ?? 0)
            : $checkType . ':' . (string) ($row['reference_key'] ?? '');
    }

    private function identityForExistingCheck(WipLabelStageCheck $row): string
    {
        $checkType = (string) ($row->check_type ?? '');

        return $checkType === 'part'
            ? $checkType . ':' . (int) ($row->part_id ?? 0)
            : $checkType . ':' . (string) ($row->reference_key ?? '');
    }

    /**
     * @param  list<int>  $items
     * @return array<int, bool>
     */
    private function flipIntegers(array $items): array
    {
        $values = array_values(array_filter(array_map(fn ($x) => (int) $x, $items), fn ($x) => $x > 0));

        return $values === [] ? [] : array_fill_keys($values, true);
    }

    /**
     * @param  list<string>  $items
     * @return array<string, bool>
     */
    private function flipStrings(array $items): array
    {
        $values = array_values(array_filter(array_map(fn ($x) => trim((string) $x), $items), fn ($x) => $x !== ''));

        return $values === [] ? [] : array_fill_keys($values, true);
    }

    private function isPrintingEnabled(?string $labelOption): bool
    {
        $value = strtolower(trim((string) $labelOption));
        if ($value === '') {
            return false;
        }

        return ! in_array($value, ['na', 'none', 'no', 'no_print', 'without_printing'], true);
    }
}
