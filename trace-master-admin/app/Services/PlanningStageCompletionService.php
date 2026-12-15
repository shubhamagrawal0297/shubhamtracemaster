<?php

namespace App\Services;

use App\Models\ProductionPlanning;
use App\Models\ProductionPlanningStage;
use App\Models\WipLabel;
use App\Models\WipLabelStageCheck;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Planning-stage rollup only. Does not perform scans, prints, MQTT publish, or label generation.
 *
 * After a station API marks checks passed, callers invoke {@see syncStageCompletionStatus}. That may
 * insert the next stage's history/check rows (additive, idempotent). WIP generate, print-action,
 * mqtt-print, part-scan, wip-scan, and customer-label flows are unchanged except for this optional hook.
 */
class PlanningStageCompletionService
{
    public function __construct(protected ActivityLogService $activityLogService)
    {
    }

    /**
     * True when this model stage can be marked Completed:
     *
     * 1. Every WIP label generated for the planning exists (count matches planned quantity).
     * 2. For each such label, every generated {@see WipLabelStageCheck} row for this stage
     *    is Completed (2) or Bypass (4) — no pending/failed/in-progress rows.
     * 3. Exception: if the planning stage is In-active (0) and there are no
     *    {@see WipLabelStageCheck} rows at all for this planning + model_stage, treat as satisfied.
     */
    public function areAllStationsCompletedForAllGeneratedLabels(
        int $productionPlanningId,
        int $modelStageId
    ): bool {
        $planning = ProductionPlanning::query()
            ->select('id', 'quantity')
            ->find($productionPlanningId);

        if (! $planning) {
            return false;
        }

        $plannedQuantity = (int) $planning->quantity;
        if ($plannedQuantity <= 0) {
            return false;
        }

        $generatedLabelIds = WipLabel::query()
            ->where('production_planning_id', $productionPlanningId)
            ->pluck('id');

        if ($generatedLabelIds->isEmpty()) {
            return false;
        }

        $totalGenerated = $generatedLabelIds->count();
        if ($totalGenerated !== $plannedQuantity) {
            return false;
        }

        $pps = ProductionPlanningStage::query()
            ->where('production_planning_id', $productionPlanningId)
            ->where('model_stage_id', $modelStageId)
            ->first();

        // In-active stage with no station checks materialized for this planning/stage — nothing to validate per label.
        if ($pps !== null && (int) $pps->status === 0) {
            $hasAnyChecksForStage = WipLabelStageCheck::query()
                ->where('production_planning_id', $productionPlanningId)
                ->where('model_stage_id', $modelStageId)
                ->exists();

            if (! $hasAnyChecksForStage) {
                return true;
            }
        }

        // Each generated label must have at least one station row for this stage, and every row must be pass-equivalent.
        $labelsWithAllChecksPassEquivalent = WipLabelStageCheck::query()
            ->where('production_planning_id', $productionPlanningId)
            ->where('model_stage_id', $modelStageId)
            ->whereIn('wip_label_id', $generatedLabelIds)
            ->select('wip_label_id')
            ->groupBy('wip_label_id')
            ->havingRaw('COUNT(*) > 0')
            ->havingRaw(
                'SUM(CASE WHEN status NOT IN (?, ?) THEN 1 ELSE 0 END) = 0',
                [WipLabelStageCheck::STATUS_PASSED, WipLabelStageCheck::STATUS_BYPASS]
            )
            ->get()
            ->count();

        if ($labelsWithAllChecksPassEquivalent !== $totalGenerated) {
            return false;
        }

        // No non-pass-equivalent rows remain for any generated label at this stage.
        $hasPendingOrNonPassChecks = WipLabelStageCheck::query()
            ->where('production_planning_id', $productionPlanningId)
            ->where('model_stage_id', $modelStageId)
            ->whereIn('wip_label_id', $generatedLabelIds)
            ->whereNotIn('status', [
                WipLabelStageCheck::STATUS_PASSED,
                WipLabelStageCheck::STATUS_BYPASS,
            ])
            ->exists();

        return ! $hasPendingOrNonPassChecks;
    }

    /**
     * True when the WIP label has no pending/failed station checks and has completed every
     * non-inactive planning stage that applies to this label.
     */
    public function hasWipLabelCompletedAllRequiredPlanningStages(
        int $productionPlanningId,
        int $wipLabelId
    ): bool {
        if ($wipLabelId <= 0) {
            return false;
        }

        $belongs = WipLabel::query()
            ->where('id', $wipLabelId)
            ->where('production_planning_id', $productionPlanningId)
            ->exists();

        if (! $belongs) {
            return false;
        }

        $hasAnyChecks = WipLabelStageCheck::query()
            ->where('production_planning_id', $productionPlanningId)
            ->where('wip_label_id', $wipLabelId)
            ->exists();

        if (! $hasAnyChecks) {
            return false;
        }

        $hasNonPassEquivalentChecks = WipLabelStageCheck::query()
            ->where('production_planning_id', $productionPlanningId)
            ->where('wip_label_id', $wipLabelId)
            ->whereNotIn('status', [
                WipLabelStageCheck::STATUS_PASSED,
                WipLabelStageCheck::STATUS_BYPASS,
            ])
            ->exists();

        if ($hasNonPassEquivalentChecks) {
            return false;
        }

        $modelStageIds = ProductionPlanningStage::query()
            ->where('production_planning_id', $productionPlanningId)
            ->where('status', '!=', 0)
            ->pluck('model_stage_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        foreach ($modelStageIds as $modelStageId) {
            if (! $this->isWipLabelFullyCompleteAtPlanningStage(
                $productionPlanningId,
                $modelStageId,
                $wipLabelId
            )) {
                return false;
            }
        }

        return true;
    }

    /**
     * True when this WIP label has at least one station row for the stage and every such row is pass-equivalent.
     * (Does not require full planning quantity — used to unlock the next stage for this label only.)
     */
    public function isWipLabelFullyCompleteAtPlanningStage(
        int $productionPlanningId,
        int $modelStageId,
        int $wipLabelId
    ): bool {
        if ($wipLabelId <= 0) {
            return false;
        }

        $belongs = WipLabel::query()
            ->where('id', $wipLabelId)
            ->where('production_planning_id', $productionPlanningId)
            ->exists();

        if (! $belongs) {
            return false;
        }

        $pps = ProductionPlanningStage::query()
            ->where('production_planning_id', $productionPlanningId)
            ->where('model_stage_id', $modelStageId)
            ->first();

        if ($pps !== null && (int) $pps->status === 0) {
            $hasChecks = WipLabelStageCheck::query()
                ->where('production_planning_id', $productionPlanningId)
                ->where('model_stage_id', $modelStageId)
                ->where('wip_label_id', $wipLabelId)
                ->exists();

            return ! $hasChecks;
        }

        $hasChecks = WipLabelStageCheck::query()
            ->where('production_planning_id', $productionPlanningId)
            ->where('model_stage_id', $modelStageId)
            ->where('wip_label_id', $wipLabelId)
            ->exists();

        if (! $hasChecks) {
            return false;
        }

        return ! WipLabelStageCheck::query()
            ->where('production_planning_id', $productionPlanningId)
            ->where('model_stage_id', $modelStageId)
            ->where('wip_label_id', $wipLabelId)
            ->whereNotIn('status', [
                WipLabelStageCheck::STATUS_PASSED,
                WipLabelStageCheck::STATUS_BYPASS,
            ])
            ->exists();
    }

    /**
     * When a single label finishes all station checks for {@code $modelStageId} but planning quantity
     * is not yet reached (so global completion is false), still insert history + checks for the next Active stage for this label only.
     */
    public function maybeMaterializeNextStageForWipLabel(
        int $productionPlanningId,
        int $modelStageId,
        int $wipLabelId
    ): void {
        if (! $this->isWipLabelFullyCompleteAtPlanningStage($productionPlanningId, $modelStageId, $wipLabelId)) {
            return;
        }

        /** @var WipLabelStationChecksGeneratorService $generator */
        $generator = app(WipLabelStationChecksGeneratorService::class);
        $nextModelStageId = $generator->resolveNextActiveModelStageId($productionPlanningId, $modelStageId);
        if ($nextModelStageId === null) {
            return;
        }

        try {
            $generator->generateForWipLabelAndModelStage($wipLabelId, $nextModelStageId, false);
        } catch (Throwable $e) {
            Log::error('Failed to materialize next stage checks for WIP label', [
                'production_planning_id' => $productionPlanningId,
                'completed_model_stage_id' => $modelStageId,
                'wip_label_id' => $wipLabelId,
                'next_model_stage_id' => $nextModelStageId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * When {@see areAllStationsCompletedForAllGeneratedLabels} is true:
     * sets {@see ProductionPlanningStage} to Completed (2) for Active/Paused stages only — In-active (0) rows stay 0.
     * Marks {@see ProductionPlanning} Completed when every stage row is Completed (2) or In-active (0).
     *
     * When this call transitions an **Active** planning stage (1) to Completed, materializes
     * {@see WipLabelStageCheck} rows for the next Active model stage on every WIP label in the planning.
     *
     * @param  ?int  $wipLabelId  When global completion is false (e.g. partial WIP count vs planned quantity),
     *                            pass the label that just advanced so the next stage can be materialized for that label only.
     */
    public function syncStageCompletionStatus(
        int $productionPlanningId,
        int $modelStageId,
        ?int $wipLabelId = null
    ): bool {
        $pps = ProductionPlanningStage::query()
            ->where('production_planning_id', $productionPlanningId)
            ->where('model_stage_id', $modelStageId)
            ->first();

        $priorPlanningStageStatus = $pps !== null ? (int) $pps->status : null;

        $isCompleted = $this->areAllStationsCompletedForAllGeneratedLabels(
            $productionPlanningId,
            $modelStageId
        );

        if ($isCompleted) {
            // Never promote In-active (0) to Completed (2); planning completion still treats 0 as satisfied.
            if ($pps !== null && (int) $pps->status !== 0 && (int) $pps->status !== 2) {
                ProductionPlanningStage::query()
                    ->where('production_planning_id', $productionPlanningId)
                    ->where('model_stage_id', $modelStageId)
                    ->update(['status' => 2]);

                // [Kiran-Designx | 2026-09-16] Audit log when a planning stage is auto-completed
                $this->logAutoPlanningStageStatusChange(
                    $productionPlanningId,
                    (int) $pps->id,
                    $modelStageId,
                    (int) $pps->status,
                    2
                );
            }

            // Production planning is complete only when every stage is Completed (2) or In-active (0).
            $blockingStageExists = ProductionPlanningStage::query()
                ->where('production_planning_id', $productionPlanningId)
                ->whereNotIn('status', [0, 2])
                ->exists();

            if (! $blockingStageExists) {
                $planning = ProductionPlanning::query()
                    ->with(['production_model:id,name', 'line:id,name'])
                    ->find($productionPlanningId);

                $oldPlanningStatus = (int) ($planning?->status ?? 0);

                ProductionPlanning::query()
                    ->where('id', $productionPlanningId)
                    ->update(['status' => 2]);

                // [Kiran-Designx | 2026-09-16] Audit log when production planning is auto-completed
                if ($planning !== null && $oldPlanningStatus !== 2) {
                    $this->logAutoPlanningStatusChange($planning, $oldPlanningStatus, 2);
                }
            }

            if ($priorPlanningStageStatus === 1) {
                try {
                    /** @var WipLabelStationChecksGeneratorService $generator */
                    $generator = app(WipLabelStationChecksGeneratorService::class);
                    $generator->materializeNextActiveStageAfterCompletion($productionPlanningId, $modelStageId);
                } catch (Throwable $e) {
                    Log::error('Failed to bulk-materialize next stage after planning stage completion', [
                        'production_planning_id' => $productionPlanningId,
                        'completed_model_stage_id' => $modelStageId,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        } elseif ($wipLabelId !== null && $wipLabelId > 0) {
            $this->maybeMaterializeNextStageForWipLabel(
                $productionPlanningId,
                $modelStageId,
                $wipLabelId
            );
        }

        return $isCompleted;
    }

    private function logAutoPlanningStageStatusChange(
        int $productionPlanningId,
        int $planningStageId,
        int $modelStageId,
        int $oldStatus,
        int $newStatus
    ): void {
        $planningStage = ProductionPlanningStage::query()
            ->with([
                'stage.stage:id,name',
                'productionPlanning.production_model:id,name',
                'productionPlanning.line:id,name',
            ])
            ->find($planningStageId);

        $stageName = $planningStage?->stage?->stage?->name ?? ('Model stage ' . $modelStageId);
        $planning = $planningStage?->productionPlanning;
        $planningLabel = $planning
            ? sprintf(
                'Planning #%d — %s / %s',
                $productionPlanningId,
                $planning->production_model?->name ?? 'Unknown model',
                $planning->line?->name ?? 'Unknown line'
            )
            : ('Planning #' . $productionPlanningId);

        $this->activityLogService->record(
            ActivityLogService::ACTION_UPDATED,
            ActivityLogService::SUBJECT_PRODUCTION_PLANNING_STAGE,
            $planningStageId,
            sprintf('%s — %s', $planningLabel, $stageName),
            sprintf(
                'Planning stage auto-completed (%s → %s)',
                ProductionPlanningStage::statuslist()[$oldStatus] ?? (string) $oldStatus,
                ProductionPlanningStage::statuslist()[$newStatus] ?? (string) $newStatus
            ),
            null,
            [
                'production_planning_id' => $productionPlanningId,
                'production_planning_stage_id' => $planningStageId,
                'model_stage_id' => $modelStageId,
                'old_status' => $oldStatus,
                'new_status' => $newStatus,
                'change_type' => 'planning_stage_status',
                'trigger' => 'auto_completion',
            ]
        );
    }

    private function logAutoPlanningStatusChange(
        ProductionPlanning $planning,
        int $oldStatus,
        int $newStatus
    ): void {
        $this->activityLogService->record(
            ActivityLogService::ACTION_UPDATED,
            ActivityLogService::SUBJECT_PRODUCTION_PLANNING,
            (int) $planning->id,
            sprintf(
                'Planning #%d — %s / %s',
                (int) $planning->id,
                $planning->production_model?->name ?? 'Unknown model',
                $planning->line?->name ?? 'Unknown line'
            ),
            sprintf(
                'Production planning auto-completed (%s → %s)',
                ProductionPlanning::statuslist()[$oldStatus] ?? (string) $oldStatus,
                ProductionPlanning::statuslist()[$newStatus] ?? (string) $newStatus
            ),
            null,
            [
                'production_planning_id' => (int) $planning->id,
                'old_status' => $oldStatus,
                'new_status' => $newStatus,
                'change_type' => 'planning_status',
                'trigger' => 'auto_completion',
            ]
        );
    }
}
