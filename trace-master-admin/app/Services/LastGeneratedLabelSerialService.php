<?php

namespace App\Services;

use App\Models\PrintingMaster;
use App\Support\ResetSerialPeriod;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

class LastGeneratedLabelSerialService
{
    /**
     * Highest persisted SSNO for (production_model_id, printing_master_id), considering
     * both wip_labels and customer_labels — same scope as {@see MaxSequenceSerialForModelAndPrinter}.
     *
     * @return array{
     *     label_type: ?string,
     *     last_sequence_serial_number: ?string,
     *     last_sequence_serial_numeric: ?int,
     *     source_label_id: ?int,
     *     generated_at: ?string
     * }
     */
    public function resolve(
        int $productionModelId,
        int $printingMasterId,
        bool $isWipStage,
        int $modelStageId
    ): array {
        unset($isWipStage, $modelStageId);

        $empty = [
            'label_type' => null,
            'last_sequence_serial_number' => null,
            'last_sequence_serial_numeric' => null,
            'source_label_id' => null,
            'generated_at' => null,
        ];

        if ($productionModelId <= 0 || $printingMasterId <= 0) {
            return $empty;
        }

        $resetSerial = (string) (PrintingMaster::query()
            ->where('id', $printingMasterId)
            ->value('reset_serial') ?? '');
        $periodStart = ResetSerialPeriod::periodStartAt($resetSerial);

        $wipRow = $this->lastFromWipLabels($productionModelId, $printingMasterId, $periodStart);
        $customerRow = $this->lastFromCustomerLabels($productionModelId, $printingMasterId, $periodStart);
        $row = $this->pickHighestSerialRow($wipRow, $customerRow);

        if ($row === null) {
            return $empty;
        }

        $serial = trim((string) ($row->sequence_serial_number ?? ''));
        if ($serial === '') {
            return $empty;
        }

        return [
            'label_type' => (string) ($row->label_type ?? ''),
            'last_sequence_serial_number' => $serial,
            'last_sequence_serial_numeric' => (int) preg_replace('/\D/', '', $serial),
            'source_label_id' => (int) ($row->id ?? 0) ?: null,
            'generated_at' => $row->created_at ?? null,
        ];
    }

    private function pickHighestSerialRow(?object $wipRow, ?object $customerRow): ?object
    {
        if ($wipRow === null) {
            return $customerRow;
        }

        if ($customerRow === null) {
            return $wipRow;
        }

        $wipNumeric = (int) preg_replace('/\D/', '', (string) ($wipRow->sequence_serial_number ?? ''));
        $customerNumeric = (int) preg_replace('/\D/', '', (string) ($customerRow->sequence_serial_number ?? ''));

        if ($wipNumeric > $customerNumeric) {
            return $wipRow;
        }

        if ($customerNumeric > $wipNumeric) {
            return $customerRow;
        }

        return ((int) ($wipRow->id ?? 0)) >= ((int) ($customerRow->id ?? 0))
            ? $wipRow
            : $customerRow;
    }

    private function lastFromWipLabels(
        int $productionModelId,
        int $printingMasterId,
        ?CarbonInterface $periodStart
    ): ?object {
        $periodClause = '';
        $bindings = [
            $productionModelId,
            $productionModelId,
            $printingMasterId,
            $productionModelId,
            $printingMasterId,
            '',
        ];

        if ($periodStart !== null) {
            $periodClause = ' AND wl.created_at >= ?';
            $bindings[] = $periodStart->format('Y-m-d H:i:s');
        }

        $row = DB::selectOne(
            "SELECT 'wip' AS label_type, wl.id, wl.sequence_serial_number, wl.created_at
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
               AND wl.sequence_serial_number != ?
               AND wl.deleted_at IS NULL
               {$periodClause}
             ORDER BY CAST(wl.sequence_serial_number AS UNSIGNED) DESC, wl.id DESC
             LIMIT 1",
            $bindings
        );

        return $row ?: null;
    }

    private function lastFromCustomerLabels(
        int $productionModelId,
        int $printingMasterId,
        ?CarbonInterface $periodStart
    ): ?object {
        $periodClause = '';
        $bindings = [
            $productionModelId,
            $productionModelId,
            $printingMasterId,
            '',
        ];

        if ($periodStart !== null) {
            $periodClause = ' AND cl.created_at >= ?';
            $bindings[] = $periodStart->format('Y-m-d H:i:s');
        }

        $row = DB::selectOne(
            "SELECT 'customer' AS label_type, cl.id, cl.sequence_serial_number, cl.created_at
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
               AND cl.sequence_serial_number != ?
               AND cl.deleted_at IS NULL
               {$periodClause}
             ORDER BY CAST(cl.sequence_serial_number AS UNSIGNED) DESC, cl.id DESC
             LIMIT 1",
            $bindings
        );

        return $row ?: null;
    }
}
