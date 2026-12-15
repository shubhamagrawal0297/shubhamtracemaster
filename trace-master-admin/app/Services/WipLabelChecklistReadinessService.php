<?php

namespace App\Services;

use App\Models\ProductionPlanningStage;
use App\Models\WipLabel;
use App\Models\WipLabelStageCheck;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Ensures a WIP label has a fully materialized station checklist before operator scans proceed.
 * When materialization is missing, generates rows and returns a retry message (does not persist scan).
 */
class WipLabelChecklistReadinessService
{
    public const NOT_READY_MESSAGE =
        'Station checklist is not ready for this label yet. Please scan again.';

    public const GENERATION_FAILED_MESSAGE =
        'Station checklist could not be generated. Please try again.';

    public function __construct(
        protected WipLabelJourneyService $wipLabelJourneyService
    ) {}

    /**
     * @return array{
     *   ready: bool,
     *   message?: string,
     *   code?: string,
     *   stations_ready?: bool,
     *   stations_generation_attempted?: bool
     * }
     */
    public function ensureReadyForScan(
        int $productionPlanningId,
        int $wipLabelId,
        int $modelStageId
    ): array {
        $label = WipLabel::query()->find($wipLabelId);
        if (! $label || (int) $label->production_planning_id !== $productionPlanningId) {
            return ['ready' => true];
        }

        if (! $this->isActivePlanningStage($productionPlanningId, $modelStageId)) {
            return ['ready' => true];
        }

        $existing = WipLabelStageCheck::query()
            ->where('wip_label_id', $wipLabelId)
            ->where('model_stage_id', $modelStageId)
            ->get();

        if ($this->isFinalizedLabelStage($existing)) {
            return ['ready' => true];
        }

        $expectedIdentities = $this->wipLabelJourneyService->expectedStationCheckIdentitiesForLabelStage(
            $productionPlanningId,
            $label,
            $modelStageId,
            false
        );

        if ($expectedIdentities === []) {
            return ['ready' => true];
        }

        $existingIdentities = $existing
            ->map(fn (WipLabelStageCheck $row) => WipLabelJourneyService::stationCheckIdentityFromModel($row))
            ->values()
            ->all();

        $missing = array_diff($expectedIdentities, $existingIdentities);
        if ($missing === []) {
            return ['ready' => true];
        }

        try {
            $this->wipLabelJourneyService->buildStageHistoryForStage(
                $productionPlanningId,
                $label,
                $modelStageId,
                false
            );
            $this->wipLabelJourneyService->upsertMissingStationChecksForModelStage(
                $productionPlanningId,
                $label,
                $modelStageId,
                false
            );
        } catch (Throwable $e) {
            Log::error('Failed to materialize station checklist before scan', [
                'production_planning_id' => $productionPlanningId,
                'wip_label_id' => $wipLabelId,
                'model_stage_id' => $modelStageId,
                'error' => $e->getMessage(),
            ]);

            return [
                'ready' => false,
                'message' => self::GENERATION_FAILED_MESSAGE,
                'code' => 'STATIONS_GENERATION_FAILED',
                'stations_ready' => false,
                'stations_generation_attempted' => true,
            ];
        }

        return [
            'ready' => false,
            'message' => self::NOT_READY_MESSAGE,
            'code' => 'STATIONS_NOT_READY',
            'stations_ready' => false,
            'stations_generation_attempted' => true,
        ];
    }

    private function isActivePlanningStage(int $productionPlanningId, int $modelStageId): bool
    {
        return ProductionPlanningStage::query()
            ->where('production_planning_id', $productionPlanningId)
            ->where('model_stage_id', $modelStageId)
            ->where('status', 1)
            ->exists();
    }

    /**
     * Matches {@see StageConfigSyncService}: label finished all existing stations at this stage;
     * do not require newly added config stations or re-materialize on scan.
     */
    private function isFinalizedLabelStage(Collection $existing): bool
    {
        if ($existing->isEmpty()) {
            return false;
        }

        if ($existing->contains(fn (WipLabelStageCheck $row) => (int) $row->status === WipLabelStageCheck::STATUS_PENDING)) {
            return false;
        }

        if ($existing->contains(fn (WipLabelStageCheck $row) => (int) $row->status === WipLabelStageCheck::STATUS_IN_PROGRESS)) {
            return false;
        }

        if ($existing->contains(fn (WipLabelStageCheck $row) => (int) $row->status === WipLabelStageCheck::STATUS_FAILED)) {
            return false;
        }

        if (! $existing->every(fn (WipLabelStageCheck $row) => WipLabelStageCheck::isPassEquivalent((int) $row->status))) {
            return false;
        }

        $primaryTypes = WipLabelJourneyService::primaryScanCheckTypes();

        return $existing->contains(
            fn (WipLabelStageCheck $row) => ! in_array((string) $row->check_type, $primaryTypes, true)
        );
    }
}
