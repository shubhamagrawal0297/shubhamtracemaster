<?php

namespace App\Services;

use App\Models\ProductionPlanning;
use App\Models\WipLabel;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class DashboardService
{
    public function getKpis(): array
    {
        // Active plans are considered status=1 in this project.
        $activePlans = ProductionPlanning::query()
            ->where('status', 1)
            ->count();

        $totalWip = WipLabel::query()
            ->whereHas('production_planning', function ($query) {
                $query->where('status', 1);
            })
            ->count();

        // Completed WIP is mapped to status=2 (Used).
        $completedWip = WipLabel::query()
            ->whereIn('status', [2, 'completed', 'Completed'])
            ->count();

        $yieldRate = $totalWip > 0
            ? round(($completedWip / $totalWip) * 100, 1)
            : 0;

        return [
            'active_plans' => [
                'value' => $activePlans,
                'label' => 'Active Plans',
            ],
            'total_wip' => [
                'value' => $totalWip,
                'label' => 'Total WIP',
            ],
            'yield_rate' => [
                'value' => $yieldRate,
                'label' => 'Yield Rate',
                'unit' => '%',
            ],
            'system_uptime' => [
                'value' => 99.9,
                'label' => 'System Uptime',
                'unit' => '%',
            ],
        ];
    }

    public function getPlanningVsActual(): array
    {
        $activePlannings = ProductionPlanning::query()
            ->with(['line:id,name', 'production_model:id,name'])
            ->where('status', 1)
            ->orderBy('line_id')
            ->orderBy('id')
            ->get();

        return $activePlannings->map(function (ProductionPlanning $planning) {
            $aggregates = WipLabel::query()
                ->where('production_planning_id', $planning->id)
                ->selectRaw('COUNT(*) as actual_quantity')
                ->selectRaw(
                    'COALESCE(SUM(CASE WHEN is_unloaded = 1 THEN 1 ELSE 0 END), 0) as unloaded_quantity'
                )
                ->first();

            $actualQty = (int) ($aggregates->actual_quantity ?? 0);
            $unloadedQty = (int) ($aggregates->unloaded_quantity ?? 0);

            $plannedQty = (int) ($planning->quantity ?? 0);
            $completionPercentage = $plannedQty > 0
                ? round(($actualQty / $plannedQty) * 100, 2)
                : 0.0;

            $unloadedPercentage = $plannedQty > 0
                ? round(($unloadedQty / $plannedQty) * 100, 2)
                : 0.0;

            $lastMonthActual = $this->lastMonthActualForLine((int) $planning->line_id, (int) $planning->id);
            $changeVsLastMonth = $this->calculateChangePercent($actualQty, $lastMonthActual);

            return [
                'line_id' => (int) $planning->line_id,
                'line_name' => (string) ($planning->line?->name ?? ''),
                'production_planning_id' => (int) $planning->id,
                'plan_number' => 'Plan #' . (int) $planning->id,
                'model_name' => (string) ($planning->production_model?->name ?? ''),
                'planned_quantity' => $plannedQty,
                'actual_quantity' => $actualQty,
                'unloaded_quantity' => $unloadedQty,
                'completion_percentage' => $completionPercentage,
                'unloaded_percentage' => $unloadedPercentage,
                'change_vs_last_month' => $changeVsLastMonth,
                'status' => 'active',
            ];
        })->values()->all();
    }

    private function lastMonthActualForLine(int $lineId, int $excludePlanningId): int
    {
        $now = Carbon::now();
        $lastMonthStart = $now->copy()->subMonthNoOverflow()->startOfMonth();
        $lastMonthEnd = $now->copy()->subMonthNoOverflow()->endOfMonth();

        $lastMonthPlanning = ProductionPlanning::query()
            ->where('line_id', $lineId)
            ->where('id', '!=', $excludePlanningId)
            ->whereBetween('created_at', [$lastMonthStart, $lastMonthEnd])
            ->orderByDesc('id')
            ->first();

        if (! $lastMonthPlanning) {
            return 0;
        }

        return (int) WipLabel::query()
            ->where('production_planning_id', $lastMonthPlanning->id)
            ->where('status', 2)
            ->count();
    }

    private function calculateChangePercent(int $currentActual, int $lastMonthActual): float
    {
        if ($lastMonthActual <= 0) {
            return $currentActual > 0 ? 100.0 : 0.0;
        }

        return round((($currentActual - $lastMonthActual) / $lastMonthActual) * 100, 2);
    }
}
