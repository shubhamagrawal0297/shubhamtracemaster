<?php

namespace App\Services;

use App\Models\CustomerLabel;
use App\Models\CustomerLabelQuality;
use App\Models\CustomerLabelQualityUpload;
use App\Models\Line;
use App\Models\ProductionPlanning;
use App\Models\ProductionPlanningTraceMap;
use App\Models\WipLabelStageCheck;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class QualityService
{
    private const DEFAULT_SMOG_HOURS_DURATION = '06:00:00';

    private const MAX_SMOG_HOURS_DURATION_MINUTES = 360;

    private const FULL_SMOG_HOURS_DURATION_SECONDS = 21600;

    public function __construct(protected CustomerLabelQualityExcelUploadService $qualityExcelUploadService)
    {
    }

    /**
     * @param  string|null  $checkType  Optional 'oqc' | 'elt' | 'smog_hours'. When provided, only counts for that check are loaded
     *                                   and returned (the other counts are zero), keeping the API focused and fast.
     */
    public function getLinesWithPlannings(?string $checkType = null): array
    {
        $this->assertValidQualityCheckType($checkType);

        $loggedInUser = auth()->user();

        $linesQuery = Line::query()
            ->select(['id', 'name', 'line_code'])
            ->where('status', 1)
            ->orderBy('name');

        // [Kiran-Designx | 2026-07-27] Only restrict Operator to a line when line_id is assigned; Quality-only users see all lines
        if ($loggedInUser && (int) $loggedInUser->role_id === 3 && (int) ($loggedInUser->line_id ?? 0) > 0) {
            $linesQuery->where('id', $loggedInUser->line_id);
        }

        $lines = $linesQuery->get();
        [$allPlannings, $oqcCountsByPlanning, $eltCountsByPlanning, $smogCountsByPlanning] = $this->loadQualityPlanningContext($checkType);
        $planningsByLine = $allPlannings->groupBy('line_id');

        return $lines->map(function (Line $line) use ($planningsByLine, $oqcCountsByPlanning, $eltCountsByPlanning, $smogCountsByPlanning, $checkType) {
            $plannings = ($planningsByLine->get($line->id) ?? collect())
                ->map(fn (ProductionPlanning $planning) => $this->formatPlanningRow(
                    $planning,
                    $oqcCountsByPlanning,
                    $eltCountsByPlanning,
                    $checkType,
                    $smogCountsByPlanning
                ))
                ->values()
                ->all();

            return [
                'line_id' => (int) $line->id,
                'line_name' => (string) $line->name,
                'line_code' => (string) ($line->line_code ?? ''),
                'plannings' => $plannings,
            ];
        })->values()->all();
    }

    /**
     * Flat list of production plannings across all lines (OQC / ELT quality screens).
     *
     * @param  'oqc'|'elt'|null  $checkType
     * @return list<array<string, mixed>>
     */
    public function getPlannings(?string $checkType = null): array
    {
        if ($checkType !== null && ! in_array($checkType, ['oqc', 'elt'], true)) {
            throw new \InvalidArgumentException('Invalid check_type. Allowed: oqc, elt.', 422);
        }

        [$allPlannings, $oqcCountsByPlanning, $eltCountsByPlanning] = $this->loadQualityPlanningContext($checkType);

        return $allPlannings
            ->map(fn (ProductionPlanning $planning) => $this->formatPlanningRow(
                $planning,
                $oqcCountsByPlanning,
                $eltCountsByPlanning,
                $checkType
            ))
            ->values()
            ->all();
    }

    private function assertValidQualityCheckType(?string $checkType): void
    {
        if ($checkType !== null && ! in_array($checkType, ['oqc', 'elt', 'smog_hours', 'smog_12_hours'], true)) {
            throw new \InvalidArgumentException('Invalid check_type. Allowed: oqc, elt, smog_hours, smog_12_hours.', 422);
        }
    }

    /**
     * @return array{0: \Illuminate\Support\Collection<int, ProductionPlanning>, 1: array<int, array{lot_ok: int, lot_ng: int}>, 2: array<int, array{lot_ok: int, lot_ng: int}>, 3: array<int, array{label_ok: int, label_ng: int}>}
     */
    private function loadQualityPlanningContext(?string $checkType): array
    {
        $loggedInUser = auth()->user();

        $planningsQuery = ProductionPlanning::query()
            ->with(['production_model:id,name', 'line:id,name,line_code'])
            ->orderByDesc('id');

        // [Kiran-Designx | 2026-07-27] Only restrict Operator to a line when line_id is assigned; Quality-only users see all plannings
        if ($loggedInUser && (int) $loggedInUser->role_id === 3 && (int) ($loggedInUser->line_id ?? 0) > 0) {
            $planningsQuery->where('line_id', $loggedInUser->line_id);
        }

        $allPlannings = $planningsQuery->get();
        $planningIds = $allPlannings->pluck('id')->map(fn ($id) => (int) $id)->all();

        $oqcCountsByPlanning = [];
        $eltCountsByPlanning = [];
        $smogCountsByPlanning = [];
        if ($checkType === 'oqc') {
            $oqcCountsByPlanning = $this->lotCountsByPlanning($planningIds, 'status_oqc');
        } elseif ($checkType === 'elt') {
            $eltCountsByPlanning = $this->lotCountsByPlanning($planningIds, 'status_elt');
        } elseif ($checkType === 'smog_hours') {
            $smogCountsByPlanning = $this->smogLabelCountsByPlanning($planningIds);
        } else {
            $oqcCountsByPlanning = $this->lotCountsByPlanning($planningIds, 'status_oqc');
            $eltCountsByPlanning = $this->lotCountsByPlanning($planningIds, 'status_elt');
        }

        return [$allPlannings, $oqcCountsByPlanning, $eltCountsByPlanning, $smogCountsByPlanning];
    }

    /**
     * @param  array<int, int>  $planningIds
     * @param  'status_oqc'|'status_elt'  $statusColumn
     * @return array<int, array{lot_ok: int, lot_ng: int}>
     */
    private function lotCountsByPlanning(array $planningIds, string $statusColumn): array
    {
        if ($planningIds === []) {
            return [];
        }
        if (! in_array($statusColumn, ['status_oqc', 'status_elt'], true)) {
            return [];
        }

        // [Kiran-Designx | 2026-07-27] Pallet lots bucket from planning first-seq; pallet_size=0 stays a single lot (bucket 0)
        $bucketExpr = 'CASE WHEN pp.pallet_size > 0 THEN FLOOR((CAST(clq.sequence_serial_number AS UNSIGNED) - COALESCE(fs.first_seq, 1)) / pp.pallet_size) ELSE 0 END';

        $firstSeqSub = DB::table('customer_labels')
            ->select('production_planning_id', DB::raw('MIN(CAST(sequence_serial_number AS UNSIGNED)) as first_seq'))
            ->whereIn('production_planning_id', $planningIds)
            ->whereNotNull('sequence_serial_number')
            ->whereNull('deleted_at')
            ->groupBy('production_planning_id');

        $rows = DB::table('customer_label_qualities as clq')
            ->join('production_plannings as pp', 'pp.id', '=', 'clq.production_planning_id')
            ->leftJoinSub($firstSeqSub, 'fs', function ($join) {
                $join->on('fs.production_planning_id', '=', 'clq.production_planning_id');
            })
            ->whereIn('clq.production_planning_id', $planningIds)
            ->whereNotNull('clq.'.$statusColumn)
            ->whereNotNull('clq.sequence_serial_number')
            ->whereNull('pp.deleted_at')
            ->select(
                'clq.production_planning_id',
                DB::raw($bucketExpr.' as bucket'),
                DB::raw("MAX(CASE WHEN clq.$statusColumn = 'NG' THEN 1 ELSE 0 END) as has_ng"),
                DB::raw("MAX(CASE WHEN clq.$statusColumn = 'OK' THEN 1 ELSE 0 END) as has_ok")
            )
            ->groupBy('clq.production_planning_id', DB::raw($bucketExpr))
            ->get();

        $counts = [];
        foreach ($rows as $row) {
            $pid = (int) $row->production_planning_id;
            if (! isset($counts[$pid])) {
                $counts[$pid] = ['lot_ok' => 0, 'lot_ng' => 0];
            }
            if ((int) $row->has_ng === 1) {
                $counts[$pid]['lot_ng']++;
            } elseif ((int) $row->has_ok === 1) {
                $counts[$pid]['lot_ok']++;
            }
        }

        return $counts;
    }

    /**
     * @param  string|null  $checkType  Optional context: 'oqc' | 'elt'. Drives which summary block is returned
     *                                   under the generic 'check' key plus a screen-specific 'is_blocked' hint.
     */
    public function scanCustomerLabel(string $scannedLabel, ?string $checkType = null): array
    {
        $scanned = trim($scannedLabel);
        if ($scanned === '') {
            throw new \InvalidArgumentException('Customer serial number is required.', 422);
        }

        if ($checkType !== null && $checkType !== 'oqc' && $checkType !== 'elt' && $checkType !== 'smog_hours' && $checkType !== 'smog_12_hours') {
            throw new \InvalidArgumentException('Invalid check_type. Allowed: oqc, elt, smog_hours, smog_12_hours.', 422);
        }

        $customerLabel = CustomerLabel::query()
            ->where('customer_label', $scanned)
            ->first();

        if (! $customerLabel) {
            throw new \RuntimeException('No matching label found for this serial number.', 422);
        }

        $planning = ProductionPlanning::query()
            ->with(['production_model:id,name', 'line:id,name,line_code'])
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

        if ($checkType === 'oqc') {
            $oqcCounts = $this->lotCountsByPlanning([(int) $planning->id], 'status_oqc');
            $oqcSummary = $this->buildLotSummaryForLabel($customerLabel, $planning, 'status_oqc');

            return [
                'check_type' => 'oqc',
                'customer_label_id' => (int) $customerLabel->id,
                'customer_label' => (string) $customerLabel->customer_label,
                'sequence_serial_number' => $customerLabel->sequence_serial_number !== null
                    ? (string) $customerLabel->sequence_serial_number
                    : null,
                'production_planning_id' => (int) $planning->id,
                'line_id' => (int) $planning->line_id,
                'line_name' => (string) ($planning->line?->name ?? ''),
                'line_code' => (string) ($planning->line?->line_code ?? ''),
                'planning' => $this->formatPlanningRow($planning, $oqcCounts, []),
                'check' => $oqcSummary,
                'oqc' => $oqcSummary,
            ];
        }

        if ($checkType === 'elt') {
            $eltCounts = $this->lotCountsByPlanning([(int) $planning->id], 'status_elt');
            $eltSummary = $this->buildLotSummaryForLabel($customerLabel, $planning, 'status_elt');

            return [
                'check_type' => 'elt',
                'customer_label_id' => (int) $customerLabel->id,
                'customer_label' => (string) $customerLabel->customer_label,
                'sequence_serial_number' => $customerLabel->sequence_serial_number !== null
                    ? (string) $customerLabel->sequence_serial_number
                    : null,
                'production_planning_id' => (int) $planning->id,
                'line_id' => (int) $planning->line_id,
                'line_name' => (string) ($planning->line?->name ?? ''),
                'line_code' => (string) ($planning->line?->line_code ?? ''),
                'planning' => $this->formatPlanningRow($planning, [], $eltCounts, 'elt'),
                'check' => $eltSummary,
                'elt' => $eltSummary,
            ];
        }

        if ($checkType === 'smog_hours') {
            $this->assertSmogHoursDurationElapsed($customerLabel, $planning);
            $smogSummary = $this->buildSmogHoursSummaryForLabel($customerLabel);

            return [
                'check_type' => 'smog_hours',
                'customer_label_id' => (int) $customerLabel->id,
                'customer_label' => (string) $customerLabel->customer_label,
                'sequence_serial_number' => $customerLabel->sequence_serial_number !== null
                    ? (string) $customerLabel->sequence_serial_number
                    : null,
                'production_planning_id' => (int) $planning->id,
                'line_id' => (int) $planning->line_id,
                'line_name' => (string) ($planning->line?->name ?? ''),
                'line_code' => (string) ($planning->line?->line_code ?? ''),
                'planning' => $this->formatPlanningRow($planning, [], [], 'smog_hours'),
                'check' => $smogSummary,
                'smog_hours' => $smogSummary,
            ];
        }

        if ($checkType === 'smog_12_hours') {
            $this->assertSmog6HoursCompleted($customerLabel);
            $smogSummary = $this->buildSmog12HoursSummaryForLabel($customerLabel);

            return [
                'check_type' => 'smog_12_hours',
                'customer_label_id' => (int) $customerLabel->id,
                'customer_label' => (string) $customerLabel->customer_label,
                'sequence_serial_number' => $customerLabel->sequence_serial_number !== null
                    ? (string) $customerLabel->sequence_serial_number
                    : null,
                'production_planning_id' => (int) $planning->id,
                'line_id' => (int) $planning->line_id,
                'line_name' => (string) ($planning->line?->name ?? ''),
                'line_code' => (string) ($planning->line?->line_code ?? ''),
                'planning' => $this->formatPlanningRow($planning, [], [], 'smog_12_hours'),
                'check' => $smogSummary,
                'smog_12_hours' => $smogSummary,
            ];
        }

        $oqcCounts = $this->lotCountsByPlanning([(int) $planning->id], 'status_oqc');
        $eltCounts = $this->lotCountsByPlanning([(int) $planning->id], 'status_elt');
        $oqcSummary = $this->buildLotSummaryForLabel($customerLabel, $planning, 'status_oqc');
        $eltSummary = $this->buildLotSummaryForLabel($customerLabel, $planning, 'status_elt');

        return [
            'check_type' => null,
            'customer_label_id' => (int) $customerLabel->id,
            'customer_label' => (string) $customerLabel->customer_label,
            'sequence_serial_number' => $customerLabel->sequence_serial_number !== null
                ? (string) $customerLabel->sequence_serial_number
                : null,
            'production_planning_id' => (int) $planning->id,
            'line_id' => (int) $planning->line_id,
            'line_name' => (string) ($planning->line?->name ?? ''),
            'line_code' => (string) ($planning->line?->line_code ?? ''),
            'planning' => $this->formatPlanningRow($planning, $oqcCounts, $eltCounts),
            'oqc' => $oqcSummary,
            'elt' => $eltSummary,
        ];
    }

    /**
     * @return array{
     *   is_validated: bool,
     *   status: 'OK'|'NG'|null,
     *   validated_at: string|null,
     *   was_previously_ng: bool
     * }
     */
    private function buildSmogHoursSummaryForLabel(CustomerLabel $customerLabel): array
    {
        $quality = $customerLabel->quality()->first();
        if (! $quality || $quality->status_smog_hours === null) {
            return [
                'is_validated' => false,
                'status' => null,
                'validated_at' => null,
                'was_previously_ng' => false,
            ];
        }

        $status = (string) $quality->status_smog_hours;

        return [
            'is_validated' => true,
            'status' => $status,
            'validated_at' => $quality->status_smog_hours_at?->toIso8601String(),
            'was_previously_ng' => strtoupper($status) === 'NG',
        ];
    }

    /**
     * @return array{
     *   is_validated: bool,
     *   status: 'OK'|'NG'|'BYPASS'|null,
     *   validated_at: string|null,
     *   was_previously_ng: bool
     * }
     */
    private function buildSmog12HoursSummaryForLabel(CustomerLabel $customerLabel): array
    {
        $quality = $customerLabel->quality()->first();
        if (! $quality || $quality->status_smog_12_hours === null) {
            return [
                'is_validated' => false,
                'status' => null,
                'validated_at' => null,
                'was_previously_ng' => false,
            ];
        }

        $status = (string) $quality->status_smog_12_hours;

        return [
            'is_validated' => true,
            'status' => $status,
            'validated_at' => $quality->status_smog_12_hours_at?->toIso8601String(),
            'was_previously_ng' => strtoupper($status) === 'NG',
        ];
    }

    private function assertSmog6HoursCompleted(CustomerLabel $customerLabel): void
    {
        $quality = $customerLabel->quality()->first();
        if (! $quality || $quality->status_smog_hours === null) {
            throw new \RuntimeException(
                'Smog 6 Hours must be completed before Smog 12 Hours scanning.',
                422
            );
        }
    }

    /**
     * @param  'status_oqc'|'status_elt'  $statusColumn
     * @return array{
     *   is_validated: bool,
     *   status: 'OK'|'NG'|null,
     *   lot_start_serial: int|null,
     *   lot_end_serial: int|null,
     *   labels_validated_count: int|null,
     *   validated_at: string|null
     * }
     */
    private function buildLotSummaryForLabel(CustomerLabel $customerLabel, ProductionPlanning $planning, string $statusColumn): array
    {
        if (! in_array($statusColumn, ['status_oqc', 'status_elt'], true)) {
            throw new \InvalidArgumentException('Invalid status column.', 500);
        }

        $atColumn = $statusColumn === 'status_oqc' ? 'status_oqc_at' : 'status_elt_at';

        $quality = $customerLabel->quality()->first();
        if (! $quality || $quality->{$statusColumn} === null) {
            return [
                'is_validated' => false,
                'status' => null,
                'lot_start_serial' => null,
                'lot_end_serial' => null,
                'labels_validated_count' => null,
                'validated_at' => null,
            ];
        }

        [$lotStart, $lotEnd] = $this->resolveLotSerialBoundsForLabel($customerLabel, $planning);

        $labelsValidatedCount = ($lotStart !== null && $lotEnd !== null)
            ? $this->countValidatedLabelsInLotRange(
                (int) $planning->id,
                $lotStart,
                $lotEnd,
                $statusColumn
            )
            : null;

        return [
            'is_validated' => true,
            'status' => (string) $quality->{$statusColumn},
            'lot_start_serial' => $lotStart,
            'lot_end_serial' => $lotEnd,
            'labels_validated_count' => $labelsValidatedCount,
            'validated_at' => $quality->{$atColumn}?->toIso8601String(),
        ];
    }

    /**
     * Lot ranges are anchored to the first customer_labels.sequence_serial_number for this planning.
     * Pallet > 0: stepped by pallet size. Pallet = 0: one lot = firstSeq → firstSeq + quantity - 1.
     *
     * @return array{0: int|null, 1: int|null}
     */
    // [Kiran-Designx | 2026-07-29] pallet_size=0 lot also uses first generated sequence_serial_number (not starting_sequence)
    private function resolveLotSerialBoundsForLabel(CustomerLabel $customerLabel, ProductionPlanning $planning): array
    {
        if ($customerLabel->sequence_serial_number === null) {
            return [null, null];
        }

        $anchorSsno = (int) $customerLabel->sequence_serial_number;
        $palletSize = (int) ($planning->pallet_size ?? 0);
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

    /**
     * @param  'status_oqc'|'status_elt'  $statusColumn
     */
    private function countValidatedLabelsInLotRange(
        int $planningId,
        int $lotStart,
        int $lotEnd,
        string $statusColumn
    ): int {
        if (! in_array($statusColumn, ['status_oqc', 'status_elt'], true)) {
            return 0;
        }

        return (int) CustomerLabelQuality::query()
            ->where('production_planning_id', $planningId)
            ->whereNotNull($statusColumn)
            ->whereNotNull('sequence_serial_number')
            ->whereRaw('CAST(sequence_serial_number AS UNSIGNED) BETWEEN ? AND ?', [$lotStart, $lotEnd])
            ->count();
    }

    /**
     * @return array{
     *   upload_id: int,
     *   final_status: string,
     *   labels_updated: int,
     *   lot_start_serial: int,
     *   lot_end_serial: int,
     *   production_planning_id: int,
     *   upload_type: string
     * }
     */
    public function submitOqcExcel(UploadedFile $file, string $scannedCustomerLabel): array
    {
        return $this->qualityExcelUploadService->submitFromExcel(
            $file,
            $scannedCustomerLabel,
            CustomerLabelQualityUpload::TYPE_OQC
        );
    }

    /**
     * Same Excel contract as OQC; updates `status_elt*` on customer_label_qualities.
     *
     * @return array{
     *   upload_id: int,
     *   final_status: string,
     *   labels_updated: int,
     *   lot_start_serial: int,
     *   lot_end_serial: int,
     *   production_planning_id: int,
     *   upload_type: string
     * }
     */
    public function submitEltExcel(UploadedFile $file, string $scannedCustomerLabel): array
    {
        return $this->qualityExcelUploadService->submitFromExcel(
            $file,
            $scannedCustomerLabel,
            CustomerLabelQualityUpload::TYPE_ELT
        );
    }

    /**
     * Save Smog 6 Hours status for a customer label. Independent of OQC and ELT.
     *
     * @return array{
     *   customer_label_id: int,
     *   customer_label: string,
     *   production_planning_id: int,
     *   line_id: int,
     *   status: 'OK'|'NG',
     *   is_completed: bool,
     *   message: string,
     *   completed_at: string|null
     * }
     */
    public function submitSmogHoursScan(string $scannedLabel, string $status, ?string $remark = null): array
    {
        $scanned = trim($scannedLabel);
        if ($scanned === '') {
            throw new \InvalidArgumentException('Customer serial number is required.', 422);
        }

        $smogStatus = strtoupper(trim($status));
        if (! in_array($smogStatus, ['OK', 'NG'], true)) {
            throw new \InvalidArgumentException('Smog status must be OK or NG.', 422);
        }

        $customerLabel = CustomerLabel::query()
            ->where('customer_label', $scanned)
            ->first();

        if (! $customerLabel) {
            throw new \RuntimeException('No matching label found for this serial number.', 422);
        }

        $planning = ProductionPlanning::query()
            ->with(['production_model:id,name', 'line:id,name,line_code'])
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

        $userId = (int) (auth()->id() ?? 0);
        if ($userId <= 0) {
            throw new \RuntimeException('Authenticated user is required.', 401);
        }

        $quality = CustomerLabelQuality::query()->firstOrNew([
            'customer_label_id' => (int) $customerLabel->id,
        ]);

        $wasPreviouslyNg = $quality->exists
            && strtoupper((string) $quality->status_smog_hours) === 'NG';

        $this->assertSmogHoursDurationElapsed($customerLabel, $planning);

        $now = now();

        $remarkText = trim((string) ($remark ?? ''));

        if ($smogStatus === 'OK' && $wasPreviouslyNg && $remarkText === '') {
            throw new \InvalidArgumentException(
                'Remark is required when changing Smog 6 Hours from NG to OK.',
                422
            );
        }

        $autoBypassSmog12 = $smogStatus === 'OK' && $this->shouldAutoBypassSmog12Hours($planning);

        DB::transaction(function () use (
            $quality,
            $customerLabel,
            $planning,
            $smogStatus,
            $remarkText,
            $wasPreviouslyNg,
            $autoBypassSmog12,
            $userId,
            $now
        ) {
            $quality->wip_label_id = (int) ($customerLabel->wip_label_id ?? 0) ?: null;
            $quality->production_planning_id = (int) $planning->id;
            $quality->sequence_serial_number = $customerLabel->sequence_serial_number !== null
                ? (int) $customerLabel->sequence_serial_number
                : null;
            $quality->status_smog_hours = $smogStatus;
            if ($smogStatus === 'NG' && $remarkText !== '') {
                $quality->status_smog_hours_remarks = $remarkText;
            } elseif ($smogStatus === 'OK' && $wasPreviouslyNg && $remarkText !== '') {
                $quality->status_smog_hours_remarks = $remarkText;
            } else {
                $quality->status_smog_hours_remarks = null;
            }
            $quality->status_smog_hours_by = $userId;
            $quality->status_smog_hours_at = $now;

            if ($autoBypassSmog12) {
                $quality->status_smog_12_hours = 'BYPASS';
                $quality->status_smog_12_hours_remarks = null;
                $quality->status_smog_12_hours_by = $userId;
                $quality->status_smog_12_hours_at = $now;
            }

            $quality->save();
        });

        $message = match (true) {
            $smogStatus === 'OK' && $autoBypassSmog12 => 'Smog 6 Hours marked OK. Smog 12 Hours automatically bypassed.',
            $smogStatus === 'OK' => 'Smog 6 Hours marked OK.',
            default => 'Smog 6 Hours marked NG.',
        };

        return [
            'customer_label_id' => (int) $customerLabel->id,
            'customer_label' => (string) $customerLabel->customer_label,
            'production_planning_id' => (int) $planning->id,
            'line_id' => (int) $planning->line_id,
            'status' => $smogStatus,
            'is_completed' => true,
            'message' => $message,
            'completed_at' => $now->toIso8601String(),
        ];
    }

    /**
     * Save Smog 12 Hours status for a customer label. Requires Smog 6 Hours completion; no duration check.
     *
     * @return array{
     *   customer_label_id: int,
     *   customer_label: string,
     *   production_planning_id: int,
     *   line_id: int,
     *   status: 'OK'|'NG'|'BYPASS',
     *   is_completed: bool,
     *   message: string,
     *   completed_at: string|null
     * }
     */
    public function submitSmog12HoursScan(string $scannedLabel, string $status, ?string $remark = null): array
    {
        $scanned = trim($scannedLabel);
        if ($scanned === '') {
            throw new \InvalidArgumentException('Customer serial number is required.', 422);
        }

        $smogStatus = strtoupper(trim($status));
        if (! in_array($smogStatus, ['OK', 'NG', 'BYPASS'], true)) {
            throw new \InvalidArgumentException('Smog status must be OK, NG, or BYPASS.', 422);
        }

        $customerLabel = CustomerLabel::query()
            ->where('customer_label', $scanned)
            ->first();

        if (! $customerLabel) {
            throw new \RuntimeException('No matching label found for this serial number.', 422);
        }

        $planning = ProductionPlanning::query()
            ->with(['production_model:id,name', 'line:id,name,line_code'])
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

        $userId = (int) (auth()->id() ?? 0);
        if ($userId <= 0) {
            throw new \RuntimeException('Authenticated user is required.', 401);
        }

        $this->assertSmog6HoursCompleted($customerLabel);

        $quality = CustomerLabelQuality::query()->firstOrNew([
            'customer_label_id' => (int) $customerLabel->id,
        ]);

        $wasPreviouslyNg = $quality->exists
            && strtoupper((string) $quality->status_smog_12_hours) === 'NG';

        $now = now();

        $remarkText = trim((string) ($remark ?? ''));

        if ($smogStatus === 'OK' && $wasPreviouslyNg && $remarkText === '') {
            throw new \InvalidArgumentException(
                'Remark is required when changing Smog 12 Hours from NG to OK.',
                422
            );
        }

        DB::transaction(function () use (
            $quality,
            $customerLabel,
            $planning,
            $smogStatus,
            $remarkText,
            $wasPreviouslyNg,
            $userId,
            $now
        ) {
            $quality->wip_label_id = (int) ($customerLabel->wip_label_id ?? 0) ?: null;
            $quality->production_planning_id = (int) $planning->id;
            $quality->sequence_serial_number = $customerLabel->sequence_serial_number !== null
                ? (int) $customerLabel->sequence_serial_number
                : null;
            $quality->status_smog_12_hours = $smogStatus;
            if ($smogStatus === 'NG' && $remarkText !== '') {
                $quality->status_smog_12_hours_remarks = $remarkText;
            } elseif ($smogStatus === 'OK' && $wasPreviouslyNg && $remarkText !== '') {
                $quality->status_smog_12_hours_remarks = $remarkText;
            } else {
                $quality->status_smog_12_hours_remarks = null;
            }
            $quality->status_smog_12_hours_by = $userId;
            $quality->status_smog_12_hours_at = $now;
            $quality->save();
        });

        $message = match ($smogStatus) {
            'OK' => 'Smog 12 Hours marked OK.',
            'BYPASS' => 'Smog 12 Hours marked BYPASS.',
            default => 'Smog 12 Hours marked NG.',
        };

        return [
            'customer_label_id' => (int) $customerLabel->id,
            'customer_label' => (string) $customerLabel->customer_label,
            'production_planning_id' => (int) $planning->id,
            'line_id' => (int) $planning->line_id,
            'status' => $smogStatus,
            'is_completed' => true,
            'message' => $message,
            'completed_at' => $now->toIso8601String(),
        ];
    }

    /**
     * Smog 6 Hours is allowed only after the configured duration has fully elapsed since
     * the WIP label's last production stage scan (wip_label_stage_checks.updated_at).
     */
    private function assertSmogHoursDurationElapsed(CustomerLabel $customerLabel, ProductionPlanning $planning): void
    {
        $wipLabelId = (int) ($customerLabel->wip_label_id ?? 0);
        if ($wipLabelId <= 0) {
            throw new \RuntimeException(
                'Smog 6 Hours blocked: WIP label is not linked to this customer label.',
                422
            );
        }

        $productionPlanningId = (int) ($customerLabel->production_planning_id ?? 0);
        if ($productionPlanningId <= 0) {
            throw new \RuntimeException(
                'Smog 6 Hours blocked: production planning is not linked to this customer label.',
                422
            );
        }

        $lastModelStageId = $this->resolveLastStageModelStageId($productionPlanningId);
        if ($lastModelStageId === null) {
            throw new \RuntimeException(
                'Smog 6 Hours blocked: last production stage is not configured for this planning.',
                422
            );
        }

        $lastStageScanAt = $this->resolveLastStageScanAt(
            $wipLabelId,
            $productionPlanningId,
            $lastModelStageId
        );

        if ($lastStageScanAt === null) {
            throw new \RuntimeException(
                'Smog 6 Hours blocked: last production stage has not been scanned yet.',
                422
            );
        }

        $requiredSeconds = $this->smogHoursDurationToSeconds(
            $this->formatSmogHoursDuration($planning->smog_hours_duration)
        );
        $elapsedSeconds = now()->getTimestamp() - $lastStageScanAt->getTimestamp();

        if ($elapsedSeconds <= $requiredSeconds) {
            $remainingSeconds = max(1, $requiredSeconds - $elapsedSeconds + 1);
            throw new \RuntimeException(
                'Smog 6 Hours blocked: configured duration ('
                .$this->formatDurationLabel($this->formatSmogHoursDuration($planning->smog_hours_duration))
                .') has not elapsed since the last production stage scan. Try again in '
                .$this->formatDurationLabel($this->secondsToDurationString($remainingSeconds))
                .'.',
                422
            );
        }
    }

    private function resolveLastStageModelStageId(int $productionPlanningId): ?int
    {
        $finalStageId = ProductionPlanningTraceMap::query()
            ->where('production_planning_id', $productionPlanningId)
            ->where('is_final_stage', true)
            ->orderByDesc('stage_sequence')
            ->value('model_stage_id');

        if ($finalStageId !== null) {
            return (int) $finalStageId;
        }

        $lastStageId = ProductionPlanningTraceMap::query()
            ->where('production_planning_id', $productionPlanningId)
            ->orderByDesc('stage_sequence')
            ->value('model_stage_id');

        return $lastStageId !== null ? (int) $lastStageId : null;
    }

    private function resolveLastStageScanAt(
        int $wipLabelId,
        int $productionPlanningId,
        int $modelStageId
    ): ?Carbon {
        $timestamp = WipLabelStageCheck::query()
            ->where('wip_label_id', $wipLabelId)
            ->where('production_planning_id', $productionPlanningId)
            ->where('model_stage_id', $modelStageId)
            ->whereIn('status', [
                WipLabelStageCheck::STATUS_PASSED,
                WipLabelStageCheck::STATUS_BYPASS,
            ])
            ->max('updated_at');

        if ($timestamp === null) {
            return null;
        }

        return Carbon::parse($timestamp);
    }

    private function smogHoursDurationToSeconds(string $duration): int
    {
        $normalized = $this->formatSmogHoursDuration($duration);
        [$hours, $minutes, $seconds] = array_map('intval', explode(':', $normalized));

        return ($hours * 3600) + ($minutes * 60) + $seconds;
    }

    private function secondsToDurationString(int $totalSeconds): string
    {
        $totalSeconds = max(0, $totalSeconds);
        $hours = intdiv($totalSeconds, 3600);
        $minutes = intdiv($totalSeconds % 3600, 60);
        $seconds = $totalSeconds % 60;

        return sprintf('%02d:%02d:%02d', $hours, $minutes, $seconds);
    }

    private function formatDurationLabel(string $duration): string
    {
        $normalized = $this->formatSmogHoursDuration($duration);
        [$hours, $minutes] = array_map('intval', explode(':', $normalized));

        if ($hours === 0 && $minutes === 0) {
            return '0 minutes';
        }
        if ($hours === 0) {
            return $minutes === 1 ? '1 minute' : "{$minutes} minutes";
        }
        if ($minutes === 0) {
            return $hours === 1 ? '1 hour' : "{$hours} hours";
        }

        $hourLabel = $hours === 1 ? '1 hour' : "{$hours} hours";
        $minuteLabel = $minutes === 1 ? '1 minute' : "{$minutes} minutes";

        return "{$hourLabel} {$minuteLabel}";
    }

    /**
     * @return array{
     *   rows: list<array{
     *     customer_label_id: int,
     *     customer_label: string,
     *     smog_status: string,
     *     smog_verified_at: string|null,
     *     operator_name: string|null,
     *     remark: string|null
     *   }>,
     *   total: int,
     *   limit: int,
     *   offset: int
     * }
     */
    public function getSmogHoursScans(int $limit = 10, int $offset = 0, string $search = ''): array
    {
        $loggedInUser = auth()->user();
        $limit = max(1, min($limit, 100));
        $offset = max(0, $offset);
        $search = trim($search);

        $query = CustomerLabelQuality::query()
            ->leftJoin('customer_labels', 'customer_labels.id', '=', 'customer_label_qualities.customer_label_id')
            ->leftJoin('users as smog_hours_users', 'smog_hours_users.id', '=', 'customer_label_qualities.status_smog_hours_by')
            ->select('customer_label_qualities.*', 'customer_labels.customer_label as _customer_label')
            ->with('smogHoursByUser:id,name')
            ->whereNotNull('status_smog_hours')
            ->whereNotNull('status_smog_hours_at')
            ->when($loggedInUser && (int) $loggedInUser->role_id === 3 && (int) ($loggedInUser->line_id ?? 0) > 0, function ($q) use ($loggedInUser) {
                $q->whereHas('productionPlanning', function ($planningQuery) use ($loggedInUser) {
                    $planningQuery->where('line_id', (int) $loggedInUser->line_id);
                });
            })
            ->when($search !== '', function ($q) use ($search) {
                $like = '%'.addcslashes($search, '%_\\').'%';
                $q->where(function ($inner) use ($like) {
                    $inner->where('customer_labels.customer_label', 'like', $like)
                        ->orWhere('customer_label_qualities.status_smog_hours', 'like', $like)
                        ->orWhere('customer_label_qualities.status_smog_hours_remarks', 'like', $like)
                        ->orWhere('smog_hours_users.name', 'like', $like)
                        ->orWhereRaw("DATE_FORMAT(customer_label_qualities.status_smog_hours_at, '%d %b %Y') like ?", [$like])
                        ->orWhereRaw("DATE_FORMAT(customer_label_qualities.status_smog_hours_at, '%Y-%m-%d') like ?", [$like]);
                });
            });

        $total = (clone $query)->count('customer_label_qualities.id');

        $rows = $query
            ->orderByDesc('customer_label_qualities.status_smog_hours_at')
            ->orderByDesc('customer_label_qualities.id')
            ->offset($offset)
            ->limit($limit)
            ->get()
            ->map(fn (CustomerLabelQuality $quality) => [
                'customer_label_id' => (int) $quality->customer_label_id,
                'customer_label' => (string) ($quality->_customer_label ?? ''),
                'smog_status' => (string) $quality->status_smog_hours,
                'smog_verified_at' => $quality->status_smog_hours_at?->toIso8601String(),
                'operator_name' => $quality->smogHoursByUser?->name
                    ? (string) $quality->smogHoursByUser->name
                    : null,
                'remark' => $quality->status_smog_hours_remarks !== null
                    ? (string) $quality->status_smog_hours_remarks
                    : null,
            ])
            ->values()
            ->all();

        return [
            'rows' => $rows,
            'total' => $total,
            'limit' => $limit,
            'offset' => $offset,
            'search' => $search,
        ];
    }

    /**
     * @return array{
     *   rows: list<array{
     *     customer_label_id: int,
     *     customer_label: string,
     *     smog_status: string,
     *     smog_verified_at: string|null,
     *     operator_name: string|null,
     *     remark: string|null
     *   }>,
     *   total: int,
     *   limit: int,
     *   offset: int
     * }
     */
    public function getSmog12HoursScans(int $limit = 10, int $offset = 0, string $search = ''): array
    {
        $loggedInUser = auth()->user();
        $limit = max(1, min($limit, 100));
        $offset = max(0, $offset);
        $search = trim($search);

        $query = CustomerLabelQuality::query()
            ->leftJoin('customer_labels', 'customer_labels.id', '=', 'customer_label_qualities.customer_label_id')
            ->leftJoin('users as smog_12_hours_users', 'smog_12_hours_users.id', '=', 'customer_label_qualities.status_smog_12_hours_by')
            ->select('customer_label_qualities.*', 'customer_labels.customer_label as _customer_label')
            ->with('smog12HoursByUser:id,name')
            ->whereNotNull('status_smog_12_hours')
            ->whereNotNull('status_smog_12_hours_at')
            ->when($loggedInUser && (int) $loggedInUser->role_id === 3 && (int) ($loggedInUser->line_id ?? 0) > 0, function ($q) use ($loggedInUser) {
                $q->whereHas('productionPlanning', function ($planningQuery) use ($loggedInUser) {
                    $planningQuery->where('line_id', (int) $loggedInUser->line_id);
                });
            })
            ->when($search !== '', function ($q) use ($search) {
                $like = '%'.addcslashes($search, '%_\\').'%';
                $q->where(function ($inner) use ($like) {
                    $inner->where('customer_labels.customer_label', 'like', $like)
                        ->orWhere('customer_label_qualities.status_smog_12_hours', 'like', $like)
                        ->orWhere('customer_label_qualities.status_smog_12_hours_remarks', 'like', $like)
                        ->orWhere('smog_12_hours_users.name', 'like', $like)
                        ->orWhereRaw("DATE_FORMAT(customer_label_qualities.status_smog_12_hours_at, '%d %b %Y') like ?", [$like])
                        ->orWhereRaw("DATE_FORMAT(customer_label_qualities.status_smog_12_hours_at, '%Y-%m-%d') like ?", [$like]);
                });
            });

        $total = (clone $query)->count('customer_label_qualities.id');

        $rows = $query
            ->orderByDesc('customer_label_qualities.status_smog_12_hours_at')
            ->orderByDesc('customer_label_qualities.id')
            ->offset($offset)
            ->limit($limit)
            ->get()
            ->map(fn (CustomerLabelQuality $quality) => [
                'customer_label_id' => (int) $quality->customer_label_id,
                'customer_label' => (string) ($quality->_customer_label ?? ''),
                'smog_status' => (string) $quality->status_smog_12_hours,
                'smog_verified_at' => $quality->status_smog_12_hours_at?->toIso8601String(),
                'operator_name' => $quality->smog12HoursByUser?->name
                    ? (string) $quality->smog12HoursByUser->name
                    : null,
                'remark' => $quality->status_smog_12_hours_remarks !== null
                    ? (string) $quality->status_smog_12_hours_remarks
                    : null,
            ])
            ->values()
            ->all();

        return [
            'rows' => $rows,
            'total' => $total,
            'limit' => $limit,
            'offset' => $offset,
            'search' => $search,
        ];
    }

    /**
     * @param  array<int, int>  $planningIds
     * @return array<int, array{label_ok: int, label_ng: int}>
     */
    private function smogLabelCountsByPlanning(array $planningIds): array
    {
        if ($planningIds === []) {
            return [];
        }

        $rows = CustomerLabelQuality::query()
            ->whereIn('production_planning_id', $planningIds)
            ->whereNotNull('status_smog_hours')
            ->select(
                'production_planning_id',
                'status_smog_hours',
                DB::raw('COUNT(*) as label_count')
            )
            ->groupBy('production_planning_id', 'status_smog_hours')
            ->get();

        $counts = [];
        foreach ($rows as $row) {
            $pid = (int) $row->production_planning_id;
            if (! isset($counts[$pid])) {
                $counts[$pid] = ['label_ok' => 0, 'label_ng' => 0];
            }
            if ((string) $row->status_smog_hours === 'NG') {
                $counts[$pid]['label_ng'] += (int) $row->label_count;
            } elseif ((string) $row->status_smog_hours === 'OK') {
                $counts[$pid]['label_ok'] += (int) $row->label_count;
            }
        }

        return $counts;
    }

    /**
     * @param  array<int, array{lot_ok: int, lot_ng: int}>  $oqcCountsByPlanning
     * @param  array<int, array{lot_ok: int, lot_ng: int}>  $eltCountsByPlanning
     * @param  array<int, array{label_ok: int, label_ng: int}>  $smogCountsByPlanning
     * @param  string|null  $checkType  When provided, also exposes generic 'lot_ok' / 'lot_ng' keys for that check.
     */
    private function formatPlanningRow(
        ProductionPlanning $planning,
        array $oqcCountsByPlanning = [],
        array $eltCountsByPlanning = [],
        ?string $checkType = null,
        array $smogCountsByPlanning = []
    ): array {
        $statusMeta = $this->planningStatusMeta((int) $planning->status);
        $palletSize = (int) ($planning->pallet_size ?? 0);
        $oqcCounts = $oqcCountsByPlanning[(int) $planning->id] ?? ['lot_ok' => 0, 'lot_ng' => 0];
        $eltCounts = $eltCountsByPlanning[(int) $planning->id] ?? ['lot_ok' => 0, 'lot_ng' => 0];
        $smogCounts = $smogCountsByPlanning[(int) $planning->id] ?? ['label_ok' => 0, 'label_ng' => 0];

        $genericLotOk = match ($checkType) {
            'oqc' => (int) $oqcCounts['lot_ok'],
            'elt' => (int) $eltCounts['lot_ok'],
            'smog_hours' => (int) $smogCounts['label_ok'],
            default => (int) $oqcCounts['lot_ok'],
        };
        $genericLotNg = match ($checkType) {
            'oqc' => (int) $oqcCounts['lot_ng'],
            'elt' => (int) $eltCounts['lot_ng'],
            'smog_hours' => (int) $smogCounts['label_ng'],
            default => (int) $oqcCounts['lot_ng'],
        };

        return [
            'production_planning_id' => (int) $planning->id,
            'line_id' => (int) $planning->line_id,
            'line_name' => (string) ($planning->line?->name ?? ''),
            'line_code' => (string) ($planning->line?->line_code ?? ''),
            'erp_journal_no' => (int) $planning->id,
            'model_name' => (string) ($planning->production_model?->name ?? ''),
            'quantity' => (int) $planning->quantity,
            'pallet_size' => $palletSize,
            'sample_qty' => $this->resolveSampleQty($planning->quantity, $palletSize),
            'lot_ok' => $genericLotOk,
            'lot_ng' => $genericLotNg,
            'lot_ok_oqc' => (int) $oqcCounts['lot_ok'],
            'lot_ng_oqc' => (int) $oqcCounts['lot_ng'],
            'lot_ok_elt' => (int) $eltCounts['lot_ok'],
            'lot_ng_elt' => (int) $eltCounts['lot_ng'],
            'label_ok_smog' => (int) $smogCounts['label_ok'],
            'label_ng_smog' => (int) $smogCounts['label_ng'],
            'smog_hours_duration' => $this->formatSmogHoursDuration($planning->smog_hours_duration),
            'check_type' => $checkType,
            'status' => $statusMeta['status'],
            'status_name' => $statusMeta['status_name'],
            'created_at' => $planning->created_at?->toIso8601String() ?? '',
        ];
    }

    private function resolveSampleQty(int $quantity, int $palletSize): int
    {
        if ($palletSize <= 0) {
            return $quantity > 0 ? 1 : 0;
        }

        $sampleQty = $quantity / $palletSize;

        return max(1, (int) $sampleQty);
    }

    /**
     * @return array{status: string, status_name: string}
     */
    private function planningStatusMeta(int $status): array
    {
        return match ($status) {
            1 => ['status' => 'active', 'status_name' => 'Active'],
            2 => ['status' => 'completed', 'status_name' => 'Completed'],
            0 => ['status' => 'pending', 'status_name' => 'Pending'],
            3 => ['status' => 'inactive', 'status_name' => 'Inactive'],
            default => ['status' => 'inactive', 'status_name' => 'Inactive'],
        };
    }

    /**
     * @return array{production_planning_id: int, smog_hours_duration: string}
     */
    public function updateSmogHoursDuration(int $planningId, string $duration): array
    {
        $normalized = $this->normalizeSmogHoursDurationInput($duration);

        $planning = ProductionPlanning::query()->find($planningId);
        if (! $planning) {
            throw new \RuntimeException('Production planning not found.', 404);
        }

        // [Kiran-Designx | 2026-07-27] Removed Operator line_id gate so any Quality-access user can update Smog duration
        $planning->smog_hours_duration = $normalized;
        $planning->save();

        return [
            'production_planning_id' => (int) $planning->id,
            'smog_hours_duration' => $this->formatSmogHoursDuration($planning->smog_hours_duration),
        ];
    }

    private function normalizeSmogHoursDurationInput(string $duration): string
    {
        $value = trim($duration);
        if ($value === '') {
            throw new \InvalidArgumentException('Smog 6 Hours duration is required.', 422);
        }

        if (! preg_match('/^(\d{1,2}):(\d{2})(?::(\d{2}))?$/', $value, $matches)) {
            throw new \InvalidArgumentException('Invalid duration format. Use HH:MM:SS.', 422);
        }

        $hours = (int) $matches[1];
        $minutes = (int) $matches[2];
        $seconds = isset($matches[3]) ? (int) $matches[3] : 0;

        if ($hours < 0 || $minutes < 0 || $minutes > 59 || $seconds !== 0) {
            throw new \InvalidArgumentException('Invalid Smog 6 Hours duration.', 422);
        }

        $totalMinutes = ($hours * 60) + $minutes;
        if ($totalMinutes > self::MAX_SMOG_HOURS_DURATION_MINUTES) {
            throw new \InvalidArgumentException('Maximum allowed Smog 6 Hours duration is 6 hours.', 422);
        }

        return sprintf('%02d:%02d:00', $hours, $minutes);
    }

    private function formatSmogHoursDuration(mixed $duration): string
    {
        $value = trim((string) ($duration ?? ''));
        if ($value === '') {
            return self::DEFAULT_SMOG_HOURS_DURATION;
        }

        if (preg_match('/^(\d{1,2}):(\d{2})(?::(\d{2}))?$/', $value, $matches)) {
            return sprintf('%02d:%02d:00', (int) $matches[1], (int) $matches[2]);
        }

        return self::DEFAULT_SMOG_HOURS_DURATION;
    }

    /**
     * When Smog 6 Hours duration is configured below the full 6-hour window,
     * Smog 12 Hours is auto-bypassed on Smog 6 OK.
     */
    private function shouldAutoBypassSmog12Hours(ProductionPlanning $planning): bool
    {
        $configuredSeconds = $this->smogHoursDurationToSeconds(
            $this->formatSmogHoursDuration($planning->smog_hours_duration)
        );

        return $configuredSeconds < self::FULL_SMOG_HOURS_DURATION_SECONDS;
    }
}
