<?php

namespace App\Services;

use App\Models\ProductionPlanningStage;
use App\Models\ProductionPlanningTraceMap;
use App\Models\WipLabel;

/**
 * Materializes {@see WipLabelStageHistory} and {@see WipLabelStageCheck} rows for a single planning model stage on one WIP label.
 * Used after MQTT hardware generation (current stage only) and when a planning stage completes
 * (next active stage for all labels).
 */
class WipLabelStationChecksGeneratorService
{
    public function __construct(
        protected WipLabelJourneyService $wipLabelJourneyService
    ) {}

    /**
     * @param  bool  $markPrimaryChecksPassed  When true, primary wip_generate / wip_scan rows use status 2 (generation path).
     */
    public function generateForWipLabelAndModelStage(
        int $wipLabelId,
        int $modelStageId,
        bool $markPrimaryChecksPassed = false
    ): void {
        $label = WipLabel::query()->find($wipLabelId);
        if (! $label) {
            return;
        }

        $this->wipLabelJourneyService->buildStageHistoryForStage(
            (int) $label->production_planning_id,
            $label,
            $modelStageId,
            $markPrimaryChecksPassed
        );

        $this->wipLabelJourneyService->buildStationChecksForStage(
            (int) $label->production_planning_id,
            $label,
            $modelStageId,
            $markPrimaryChecksPassed
        );
    }

    /**
     * After {@see PlanningStageCompletionService::syncStageCompletionStatus} marks a stage completed,
     * create station checks on every WIP label for the next **Active** planning stage (skips In-active / Paused / Completed).
     */
    public function materializeNextActiveStageAfterCompletion(
        int $productionPlanningId,
        int $completedModelStageId
    ): void {
        $nextModelStageId = $this->resolveNextActiveModelStageId($productionPlanningId, $completedModelStageId);
        if ($nextModelStageId === null) {
            return;
        }

        $labelIds = WipLabel::query()
            ->where('production_planning_id', $productionPlanningId)
            ->pluck('id');

        foreach ($labelIds as $lid) {
            $this->generateForWipLabelAndModelStage((int) $lid, $nextModelStageId, false);
        }
    }

    /**
     * Ordered by trace-map stage_sequence; returns first {@see ProductionPlanningStage} with status Active (1)
     * after the completed model stage.
     */
    public function resolveNextActiveModelStageId(int $productionPlanningId, int $completedModelStageId): ?int
    {
        $ordered = ProductionPlanningTraceMap::query()
            ->where('production_planning_id', $productionPlanningId)
            ->orderBy('stage_sequence')
            ->orderBy('id')
            ->get(['model_stage_id'])
            ->unique('model_stage_id')
            ->pluck('model_stage_id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();

        $idx = array_search($completedModelStageId, $ordered, true);
        if ($idx === false) {
            return null;
        }

        $active = ProductionPlanningStage::query()
            ->where('production_planning_id', $productionPlanningId)
            ->where('status', 1)
            ->pluck('model_stage_id')
            ->map(fn ($id) => (int) $id)
            ->flip()
            ->all();

        for ($i = $idx + 1, $n = count($ordered); $i < $n; $i++) {
            $candidate = (int) $ordered[$i];
            if (isset($active[$candidate])) {
                return $candidate;
            }
        }

        return null;
    }
}
