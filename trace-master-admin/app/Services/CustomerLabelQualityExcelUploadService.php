<?php

namespace App\Services;

use App\Models\CustomerLabel;
use App\Models\CustomerLabelQuality;
use App\Models\CustomerLabelQualityUpload;
use App\Models\ProductionPlanning;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Shared Excel upload pipeline for OQC and ELT (same workbook contract: two cells only).
 *
 * OQC and ELT are parallel, independent processes — neither requires the other to be completed first.
 * Each upload only writes its own status columns on customer_label_qualities.
 */
class CustomerLabelQualityExcelUploadService
{
    public function __construct(
        protected CustomerLabelQualityExcelReader $excelReader,
        protected PlanningStageCompletionService $planningStageCompletionService
    ) {
    }

    /**
     * @return array{
     *   upload_id: int|null,
     *   final_status: string,
     *   labels_updated: int,
     *   lot_start_serial: int,
     *   lot_end_serial: int,
     *   production_planning_id: int,
     *   upload_type: string
     * }
     */
    public function submitFromExcel(UploadedFile $file, string $scannedCustomerLabel, string $uploadType): array
    {
        if (! in_array($uploadType, [CustomerLabelQualityUpload::TYPE_OQC, CustomerLabelQualityUpload::TYPE_ELT], true)) {
            throw new \InvalidArgumentException('Invalid quality upload type.', 422);
        }

        $scanned = trim($scannedCustomerLabel);
        if ($scanned === '') {
            throw new \InvalidArgumentException('Customer serial number is required.', 422);
        }

        $customerLabel = CustomerLabel::query()
            ->where('customer_label', $scanned)
            ->first();

        if (! $customerLabel) {
            throw new \RuntimeException('No matching label found for this serial number.', 422);
        }

        $planning = ProductionPlanning::query()
            ->with(['production_model:id,name,excel_serial_number_cell,excel_defect_rate_cell,elt_excel_serial_number_cell,elt_excel_defect_rate_cell', 'line:id,name,line_code'])
            ->find((int) $customerLabel->production_planning_id);

        if (! $planning) {
            throw new \RuntimeException('No matching label found for this serial number.', 422);
        }

        $loggedInUser = auth()->user();
        // [Kiran-Designx | 2026-07-27] Skip line gate when Operator has no line assigned (Quality-menu-only users)
        if ($loggedInUser && (int) $loggedInUser->role_id === 3 && (int) ($loggedInUser->line_id ?? 0) > 0) {
            if ((int) $planning->line_id !== (int) $loggedInUser->line_id) {
                throw new \RuntimeException('No matching label found for this serial number.', 422);
            }
        }

        if ($customerLabel->sequence_serial_number === null) {
            throw new \RuntimeException(
                'This customer label has no sequence serial number; cannot determine lot range.',
                422
            );
        }

        $anchorSsno = (int) $customerLabel->sequence_serial_number;
        $palletSize = (int) ($planning->pallet_size ?? 0);
        [$lotStart, $lotEnd] = $this->resolveLotSerialBounds($anchorSsno, $palletSize, $planning);

        if ($uploadType === CustomerLabelQualityUpload::TYPE_OQC) {
            $this->assertPreviousLotValidatedForCheckType(
                $planning,
                $lotStart,
                $palletSize,
                'status_oqc',
                'OQC'
            );
        } elseif ($uploadType === CustomerLabelQualityUpload::TYPE_ELT) {
            $this->assertPreviousLotValidatedForCheckType(
                $planning,
                $lotStart,
                $palletSize,
                'status_elt',
                'ELT'
            );
        }

        $model = $planning->production_model;

        if ($uploadType === CustomerLabelQualityUpload::TYPE_ELT) {
            $serialCell = $model?->elt_excel_serial_number_cell;
            $defectCell = $model?->elt_excel_defect_rate_cell;
        } else {
            $serialCell = $model?->excel_serial_number_cell;
            $defectCell = $model?->excel_defect_rate_cell;
        }

        if (
            $serialCell === null || trim((string) $serialCell) === '' ||
            $defectCell === null || trim((string) $defectCell) === ''
        ) {
            throw new \RuntimeException(
                'Please add Serial No & Defect Rate columns to production model.',
                422
            );
        }

        $tmpPath = $file->getRealPath();
        if ($tmpPath === false) {
            throw new \RuntimeException('Could not read the uploaded file.', 422);
        }

        $parsed = $this->excelReader->readSerialAndDefect($tmpPath, $serialCell, $defectCell);

        $excelSerial = $parsed['excel_serial_value'] ?? null;
        if ($excelSerial === null || trim($excelSerial) === '') {
            throw new \RuntimeException('Could not read serial number from the Excel file.', 422);
        }

        if (! $this->excelSerialMatchesCustomerLabel((string) $excelSerial, $customerLabel)) {
            throw new \RuntimeException(
                'Excel serial number does not match the scanned customer label.',
                422
            );
        }

        $finalStatus = $this->normalizeJudgementStatus($parsed['excel_defect_rate_value'] ?? null);
        if ($finalStatus === null) {
            throw new \RuntimeException(
                'Could not read a valid OK/NG judgement from the Excel defect-rate cell.',
                422
            );
        }

        $labelsInLot = CustomerLabel::query()
            ->where('production_planning_id', (int) $planning->id)
            ->whereNotNull('sequence_serial_number')
            ->whereRaw('CAST(sequence_serial_number AS UNSIGNED) BETWEEN ? AND ?', [$lotStart, $lotEnd])
            ->orderByRaw('CAST(sequence_serial_number AS UNSIGNED)')
            ->get();

        if ($labelsInLot->isEmpty()) {
            throw new \RuntimeException(
                'No customer labels found for this lot range in the selected planning.',
                422
            );
        }

        $labelsEligibleForQuality = $this->filterLotLabelsWithCompletedWipJourney(
            (int) $planning->id,
            $labelsInLot
        );

        if ($labelsEligibleForQuality->isEmpty()) {
            return [
                'upload_id' => null,
                'final_status' => $finalStatus,
                'labels_updated' => 0,
                'lot_start_serial' => $lotStart,
                'lot_end_serial' => $lotEnd,
                'production_planning_id' => (int) $planning->id,
                'upload_type' => $uploadType,
            ];
        }

        $hash = hash_file('sha256', $tmpPath);
        if ($hash === false) {
            throw new \RuntimeException('Could not hash the uploaded file.', 500);
        }

        $originalName = (string) ($file->getClientOriginalName() ?: 'upload.xlsx');
        $extension = strtolower((string) ($file->getClientOriginalExtension() ?: 'xlsx'));
        if (! in_array($extension, ['xlsx', 'xls'], true)) {
            $extension = 'xlsx';
        }

        $relativePath = 'quality_uploads/'.$uploadType.'/'.now()->format('Y/m').'/'.Str::uuid()->toString().'.'.$extension;

        $userId = (int) (auth()->id() ?? 0);
        if ($userId <= 0) {
            throw new \RuntimeException('Authenticated user is required.', 401);
        }

        $now = now();

        DB::beginTransaction();
        try {
            Storage::disk('local')->put($relativePath, file_get_contents($tmpPath));

            $upload = CustomerLabelQualityUpload::query()->create([
                'type' => $uploadType,
                'production_planning_id' => (int) $planning->id,
                'production_line_id' => $planning->line_id ? (int) $planning->line_id : null,
                'production_model_id' => $planning->production_model_id ? (int) $planning->production_model_id : null,
                'anchor_customer_label_id' => (int) $customerLabel->id,
                'anchor_customer_label' => (string) $customerLabel->customer_label,
                'anchor_sequence_serial_number' => $anchorSsno,
                'lot_start_serial' => $lotStart,
                'lot_end_serial' => $lotEnd,
                'pallet_size' => $palletSize,
                'excel_serial_number_cell' => $parsed['resolved_serial_cell'],
                'excel_defect_rate_cell' => $parsed['resolved_defect_cell'],
                'excel_serial_value' => $parsed['excel_serial_value'],
                'excel_defect_rate_value' => $parsed['excel_defect_rate_value'],
                'excel_lot_qty' => null,
                'excel_sample_qty' => null,
                'summary_status' => $finalStatus,
                'derived_status' => null,
                'final_status' => $finalStatus,
                'excel_original_name' => $originalName,
                'excel_stored_path' => $relativePath,
                'excel_file_hash' => $hash,
                'remarks' => null,
                'submitted_by' => $userId,
                'submitted_at' => $now,
            ]);

            $labelsUpdated = 0;

            foreach ($labelsEligibleForQuality as $label) {
                $this->persistQualityForLabel(
                    $label,
                    $planning,
                    $uploadType,
                    $finalStatus,
                    (int) $upload->id,
                    $now
                );
                $labelsUpdated++;
            }

            DB::commit();

            return [
                'upload_id' => (int) $upload->id,
                'final_status' => $finalStatus,
                'labels_updated' => $labelsUpdated,
                'lot_start_serial' => $lotStart,
                'lot_end_serial' => $lotEnd,
                'production_planning_id' => (int) $planning->id,
                'upload_type' => $uploadType,
            ];
        } catch (\Throwable $e) {
            DB::rollBack();
            if (Storage::disk('local')->exists($relativePath)) {
                Storage::disk('local')->delete($relativePath);
            }
            throw $e;
        }
    }

    /**
     * Persist one label's quality row. OQC and ELT each update only their own columns so the
     * processes remain independent and can be uploaded in any order.
     */
    private function persistQualityForLabel(
        CustomerLabel $label,
        ProductionPlanning $planning,
        string $uploadType,
        string $finalStatus,
        int $uploadId,
        $now
    ): void {
        $quality = CustomerLabelQuality::query()->firstOrNew([
            'customer_label_id' => (int) $label->id,
        ]);

        $quality->wip_label_id = (int) $label->wip_label_id;
        $quality->production_planning_id = (int) $planning->id;
        $quality->sequence_serial_number = $label->sequence_serial_number !== null
            ? (int) $label->sequence_serial_number
            : null;
        $quality->status_wip_journey = CustomerLabelQuality::STATUS_WIP_JOURNEY_COMPLETED;

        if ($uploadType === CustomerLabelQualityUpload::TYPE_OQC) {
            $quality->status_oqc = $finalStatus;
            $quality->status_oqc_upload_id = $uploadId;
            $quality->status_oqc_at = $now;
        } else {
            $quality->status_elt = $finalStatus;
            $quality->status_elt_upload_id = $uploadId;
            $quality->status_elt_at = $now;
        }

        $quality->save();
    }

    /**
     * The lot immediately before the current lotStart must already have the given check
     * (OQC or ELT) on every customer label that exists in that previous range for this planning.
     *
     * @param  'status_oqc'|'status_elt'  $statusColumn
     */
    private function assertPreviousLotValidatedForCheckType(
        ProductionPlanning $planning,
        int $lotStart,
        int $palletSize,
        string $statusColumn,
        string $checkLabel
    ): void {
        if (! in_array($statusColumn, ['status_oqc', 'status_elt'], true)) {
            throw new \InvalidArgumentException('Invalid sequential check column.', 500);
        }

        $planningId = (int) $planning->id;

        if ($palletSize <= 0) {
            // Entire planning quantity is a single lot; no sequential previous-lot gate.
            return;
        }

        // [Kiran-Designx | 2026-07-27] Previous lot is relative to planning first-label lots (not absolute 1-based buckets)
        $firstSeq = $this->resolvePlanningFirstSequenceSerial($planning);
        if ($lotStart <= $firstSeq) {
            return;
        }

        $prevEnd = $lotStart - 1;
        $prevStart = $lotStart - $palletSize;

        $hasLabelsInPreviousRange = CustomerLabel::query()
            ->where('production_planning_id', $planningId)
            ->whereNotNull('sequence_serial_number')
            ->whereRaw('CAST(sequence_serial_number AS UNSIGNED) BETWEEN ? AND ?', [$prevStart, $prevEnd])
            ->exists();

        if (! $hasLabelsInPreviousRange) {
            return;
        }

        $unvalidatedExists = CustomerLabel::query()
            ->where('production_planning_id', $planningId)
            ->whereNotNull('sequence_serial_number')
            ->whereRaw('CAST(sequence_serial_number AS UNSIGNED) BETWEEN ? AND ?', [$prevStart, $prevEnd])
            ->where(function ($q) use ($statusColumn) {
                $q->whereDoesntHave('quality')
                    ->orWhereHas('quality', function ($q2) use ($statusColumn) {
                        $q2->whereNull($statusColumn);
                    });
            })
            ->exists();

        if ($unvalidatedExists) {
            throw new \RuntimeException(
                'Upload blocked: the previous lot (sequence serial '.$prevStart.'–'.$prevEnd.') must be fully '.$checkLabel.'-validated before this lot. Complete '.$checkLabel.' for that range first.',
                422
            );
        }
    }

    /**
     * Only customer labels whose WIP label has completed all required production stages
     * are eligible for customer_label_qualities rows.
     *
     * @param  \Illuminate\Support\Collection<int, \App\Models\CustomerLabel>  $labelsInLot
     * @return \Illuminate\Support\Collection<int, \App\Models\CustomerLabel>
     */
    private function filterLotLabelsWithCompletedWipJourney(int $planningId, $labelsInLot)
    {
        return $labelsInLot->filter(function ($label) use ($planningId) {
            $wipLabelId = (int) ($label->wip_label_id ?? 0);
            if ($wipLabelId <= 0) {
                return false;
            }

            return $this->planningStageCompletionService->hasWipLabelCompletedAllRequiredPlanningStages(
                $planningId,
                $wipLabelId
            );
        })->values();
    }

    /**
     * Lot ranges are anchored to the first customer_labels.sequence_serial_number for this planning.
     * Pallet > 0: stepped by pallet size. Pallet = 0: one lot = firstSeq → firstSeq + quantity - 1.
     *
     * @return array{0: int, 1: int}
     */
    // [Kiran-Designx | 2026-07-29] pallet_size=0 lot also uses first generated sequence_serial_number (not starting_sequence)
    private function resolveLotSerialBounds(int $anchorSsno, int $palletSize, ProductionPlanning $planning): array
    {
        $firstSeq = $this->resolvePlanningFirstSequenceSerial($planning);

        if ($palletSize <= 0) {
            $quantity = max(1, (int) $planning->quantity);

            return [$firstSeq, $firstSeq + $quantity - 1];
        }

        $offset = max(0, $anchorSsno - $firstSeq);
        $bucket = intdiv($offset, $palletSize);
        $lotStart = $firstSeq + ($bucket * $palletSize);
        $lotEnd = $lotStart + $palletSize - 1;

        return [$lotStart, $lotEnd];
    }

    /**
     * Lowest sequence_serial_number among customer labels for this planning.
     * Falls back to planning.starting_sequence when no labels exist yet.
     */
    private function resolvePlanningFirstSequenceSerial(ProductionPlanning $planning): int
    {
        $min = CustomerLabel::query()
            ->where('production_planning_id', (int) $planning->id)
            ->whereNotNull('sequence_serial_number')
            ->min(DB::raw('CAST(sequence_serial_number AS UNSIGNED)'));

        if ($min !== null && (int) $min > 0) {
            return (int) $min;
        }

        $starting = (int) ($planning->starting_sequence ?? 0);

        return $starting > 0 ? $starting : 1;
    }

    private function excelSerialMatchesCustomerLabel(string $excelSerial, CustomerLabel $label): bool
    {
        $e = strtolower(trim($excelSerial));
        $full = strtolower(trim((string) $label->customer_label));
        if ($e === $full) {
            return true;
        }

        if ($label->sequence_serial_number !== null) {
            $seq = strtolower(trim((string) $label->sequence_serial_number));
            if ($seq !== '' && $e === $seq) {
                return true;
            }
        }

        if (strlen($e) >= 6 && str_contains($full, $e)) {
            return true;
        }

        return false;
    }

    /**
     * @return 'OK'|'NG'|null
     */
    private function normalizeJudgementStatus(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        $s = strtoupper(trim($raw));
        if ($s === '') {
            return null;
        }
        if (preg_match('/\b(NOK|NG|NO\s*GO|NOT\s*OK|FAIL)\b/', $s)) {
            return 'NG';
        }
        if (preg_match('/\b(OK|PASS)\b/', $s)) {
            return 'OK';
        }

        return null;
    }

}
