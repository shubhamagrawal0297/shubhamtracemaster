<?php

namespace App\Support;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Resolves the highest SSNO numeric segment for a (production_model_id, printing_master_id) pair.
 *
 * customer_labels and wip_labels each store SSNO, production_model_id, and printing_master_id
 * for their own generated codes. Legacy wip_labels rows without printing_master_id still fall
 * back to production_planning_trace_maps for printer scoping.
 *
 * When {@see reset_serial} is daily, weekly, monthly, or yearly, only labels created in the current period are considered
 * so the next serial restarts from the configured Serial Start Number at period boundaries.
 */
class MaxSequenceSerialForModelAndPrinter
{
    public static function resolve(
        int $productionModelId,
        int $printingMasterId,
        bool $includeTrashed = false,
        bool $lockForUpdate = false,
        ?string $resetSerial = null
    ): int {
        if ($productionModelId <= 0 || $printingMasterId <= 0) {
            return 0;
        }

        $periodStart = ResetSerialPeriod::periodStartAt($resetSerial);

        $customerMax = self::maxFromCustomerLabels(
            $productionModelId,
            $printingMasterId,
            $includeTrashed,
            $lockForUpdate,
            $periodStart
        );
        $wipMax = self::maxFromWipLabels(
            $productionModelId,
            $printingMasterId,
            $includeTrashed,
            $lockForUpdate,
            $periodStart
        );

        return max($customerMax, $wipMax);
    }

    private static function maxFromCustomerLabels(
        int $productionModelId,
        int $printingMasterId,
        bool $includeTrashed,
        bool $lockForUpdate,
        ?CarbonInterface $periodStart
    ): int {
        $deletedClause = $includeTrashed ? '' : ' AND cl.deleted_at IS NULL';
        $periodClause = '';
        $bindings = [$productionModelId, $productionModelId, $printingMasterId];

        if ($periodStart !== null) {
            $periodClause = ' AND cl.created_at >= ?';
            $bindings[] = $periodStart->format('Y-m-d H:i:s');
        }

        $lockClause = $lockForUpdate ? ' FOR UPDATE' : '';

        $row = DB::selectOne(
            "SELECT COALESCE(MAX(CAST(cl.sequence_serial_number AS UNSIGNED)), 0) AS max_serial
            FROM customer_labels cl
            WHERE (
                cl.production_model_id = ?
                OR (
                    cl.production_model_id IS NULL
                    AND EXISTS (
                        SELECT 1
                        FROM production_plannings pp
                        WHERE pp.id = cl.production_planning_id
                          AND pp.production_model_id = ?
                    )
                )
              )
              AND cl.printing_master_id = ?
              AND cl.sequence_serial_number IS NOT NULL
              {$periodClause}
              {$deletedClause}{$lockClause}",
            $bindings
        );

        return (int) ($row->max_serial ?? 0);
    }

    private static function maxFromWipLabels(
        int $productionModelId,
        int $printingMasterId,
        bool $includeTrashed,
        bool $lockForUpdate,
        ?CarbonInterface $periodStart
    ): int {
        $wipDeletedClause = $includeTrashed ? '' : ' AND wl.deleted_at IS NULL';
        $periodClause = '';
        $bindings = [
            $productionModelId,
            $productionModelId,
            $printingMasterId,
            $productionModelId,
            $printingMasterId,
        ];

        if ($periodStart !== null) {
            $periodClause = ' AND wl.created_at >= ?';
            $bindings[] = $periodStart->format('Y-m-d H:i:s');
        }

        $lockClause = $lockForUpdate ? ' FOR UPDATE' : '';

        $row = DB::selectOne(
            "SELECT COALESCE(MAX(CAST(wl.sequence_serial_number AS UNSIGNED)), 0) AS max_serial
            FROM wip_labels wl
            WHERE (
                wl.production_model_id = ?
                OR (
                    wl.production_model_id IS NULL
                    AND EXISTS (
                        SELECT 1
                        FROM production_plannings pp
                        WHERE pp.id = wl.production_planning_id
                          AND pp.production_model_id = ?
                    )
                )
              )
              AND (
                wl.printing_master_id = ?
                OR (
                    wl.printing_master_id IS NULL
                    AND EXISTS (
                        SELECT 1
                        FROM production_planning_trace_maps pptm
                        WHERE pptm.production_planning_id = wl.production_planning_id
                          AND pptm.model_stage_id = wl.model_stage_id
                          AND pptm.production_model_id = ?
                          AND pptm.printing_master_id = ?
                          AND (pptm.deleted = 0 OR pptm.deleted IS NULL)
                    )
                )
              )
              AND wl.sequence_serial_number IS NOT NULL
              {$periodClause}
              {$wipDeletedClause}{$lockClause}",
            $bindings
        );

        return (int) ($row->max_serial ?? 0);
    }
}
