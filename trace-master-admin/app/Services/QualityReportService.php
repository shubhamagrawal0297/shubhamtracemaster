<?php
// ============================================================
// Author : Kiran-Designx
// Date : 2026-09-01
// Description : Quality Reports — Smog 6/12 Hours summary by model
// for all lines within a customer label created_at date range.
// ============================================================

namespace App\Services;

use App\Models\CustomerLabel;
use App\Models\CustomerLabelQualityUpload;
use App\Models\ProductionModel;
use App\Models\ProductionPlanningTraceMap;
use App\Models\WipLabelStageCheck;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class QualityReportService
{
    /**
     * @return array{
     *   rows: list<array{
     *     production_model_id: int,
     *     model_name: string,
     *     ttl_prod: int,
     *     smog_done: int,
     *     smog_pending: int,
     *     report: null
     *   }>,
     *   filters: array{from_date: string, to_date: string}
     * }
     */
    public function getSmogSummaryReport(string $fromDate, string $toDate, string $smogType): array
    {
        if (! in_array($smogType, ['smog_hours', 'smog_12_hours'], true)) {
            throw new InvalidArgumentException('Invalid smog report type.', 422);
        }

        $smogColumn = $smogType === 'smog_12_hours'
            ? 'customer_label_qualities.status_smog_12_hours'
            : 'customer_label_qualities.status_smog_hours';

        $from = Carbon::parse($fromDate)->startOfDay();
        $to = Carbon::parse($toDate)->endOfDay();

        $rows = CustomerLabel::query()
            ->join('production_models', 'production_models.id', '=', 'customer_labels.production_model_id')
            ->leftJoin('customer_label_qualities', 'customer_label_qualities.customer_label_id', '=', 'customer_labels.id')
            ->whereBetween('customer_labels.created_at', [$from, $to])
            ->whereNotNull('customer_labels.production_model_id')
            ->groupBy('customer_labels.production_model_id', 'production_models.name')
            ->orderBy('production_models.name')
            ->select([
                'customer_labels.production_model_id',
                'production_models.name as model_name',
                DB::raw('COUNT(customer_labels.id) as ttl_prod'),
                DB::raw("SUM(CASE WHEN {$smogColumn} IS NOT NULL THEN 1 ELSE 0 END) as smog_done"),
            ])
            ->get()
            ->map(function ($row) {
                $ttlProd = (int) $row->ttl_prod;
                $smogDone = (int) $row->smog_done;

                return [
                    'production_model_id' => (int) $row->production_model_id,
                    'model_name' => (string) $row->model_name,
                    'ttl_prod' => $ttlProd,
                    'smog_done' => $smogDone,
                    'smog_pending' => max($ttlProd - $smogDone, 0),
                    'report' => null,
                ];
            })
            ->values()
            ->all();

        return [
            'rows' => $rows,
            'filters' => [
                'from_date' => $fromDate,
                'to_date' => $toDate,
            ],
        ];
    }

    /**
     * @return array{
     *   header: array{
     *     report_title: string,
     *     date_range: string,
     *     total_qty: int,
     *     smog_done: int,
     *     smog_pending: int,
     *     op_name: string,
     *     brand: string,
     *     model: string,
     *     ng_machine: int,
     *     doc_no: string,
     *     issue_date: string,
     *     rev_no: string,
     *     rev_date: string
     *   },
     *   rows: list<array{
     *     customer_label: string,
     *     operator_name: string,
     *     date: string,
     *     status: string
     *   }>,
     *   filters: array{from_date: string, to_date: string, production_model_id: int}
     * }
     */
    public function getSmogDetailReport(
        string $fromDate,
        string $toDate,
        int $productionModelId,
        string $smogType
    ): array {
        if (! in_array($smogType, ['smog_hours', 'smog_12_hours'], true)) {
            throw new InvalidArgumentException('Invalid smog report type.', 422);
        }

        $model = ProductionModel::query()
            ->with('brand:id,name')
            ->find($productionModelId);

        if (! $model) {
            throw new InvalidArgumentException('Production model not found.', 404);
        }

        $smogStatusColumn = $smogType === 'smog_12_hours'
            ? 'customer_label_qualities.status_smog_12_hours'
            : 'customer_label_qualities.status_smog_hours';
        $smogAtColumn = $smogType === 'smog_12_hours'
            ? 'customer_label_qualities.status_smog_12_hours_at'
            : 'customer_label_qualities.status_smog_hours_at';
        $smogByColumn = $smogType === 'smog_12_hours'
            ? 'customer_label_qualities.status_smog_12_hours_by'
            : 'customer_label_qualities.status_smog_hours_by';

        $from = Carbon::parse($fromDate)->startOfDay();
        $to = Carbon::parse($toDate)->endOfDay();

        $baseQuery = CustomerLabel::query()
            ->leftJoin('customer_label_qualities', 'customer_label_qualities.customer_label_id', '=', 'customer_labels.id')
            ->where('customer_labels.production_model_id', $productionModelId)
            ->whereBetween('customer_labels.created_at', [$from, $to]);

        $ttlProd = (int) (clone $baseQuery)->count('customer_labels.id');
        $smogDone = (int) (clone $baseQuery)
            ->whereNotNull($smogStatusColumn)
            ->count('customer_labels.id');
        $smogPending = max($ttlProd - $smogDone, 0);

        $ngMachine = (int) (clone $baseQuery)
            ->where($smogStatusColumn, 'NG')
            ->count('customer_labels.id');

        $detailRows = CustomerLabel::query()
            ->join('customer_label_qualities', 'customer_label_qualities.customer_label_id', '=', 'customer_labels.id')
            ->leftJoin('users', 'users.id', '=', $smogByColumn)
            ->where('customer_labels.production_model_id', $productionModelId)
            ->whereBetween('customer_labels.created_at', [$from, $to])
            ->whereNotNull($smogStatusColumn)
            ->orderBy($smogAtColumn)
            ->orderBy('customer_labels.id')
            ->select([
                'customer_labels.id as customer_label_id',
                'customer_labels.wip_label_id',
                'customer_labels.production_planning_id',
                'customer_labels.customer_label',
                DB::raw("{$smogStatusColumn} as smog_status"),
                DB::raw("{$smogAtColumn} as smog_verified_at"),
                'users.name as operator_name',
            ])
            ->get();

        $lastStageScanByRowKey = $smogType === 'smog_hours'
            ? $this->buildLastStageScanLookupForDetailRows($detailRows)
            : [];

        $lastOperator = CustomerLabel::query()
            ->join('customer_label_qualities', 'customer_label_qualities.customer_label_id', '=', 'customer_labels.id')
            ->leftJoin('users', 'users.id', '=', $smogByColumn)
            ->where('customer_labels.production_model_id', $productionModelId)
            ->whereBetween('customer_labels.created_at', [$from, $to])
            ->whereNotNull($smogStatusColumn)
            ->orderByDesc($smogAtColumn)
            ->orderByDesc('customer_labels.id')
            ->value('users.name');

        $reportTitle = $smogType === 'smog_12_hours'
            ? '12 HR SMOG REPORT'
            : '6 HR SMOG REPORT';

        return [
            'header' => [
                'report_title' => $reportTitle,
                'date_range' => $this->formatReportDateRange($fromDate, $toDate),
                'total_qty' => $ttlProd,
                'smog_done' => $smogDone,
                'smog_pending' => $smogPending,
                'op_name' => (string) ($lastOperator ?? ''),
                'brand' => (string) ($model->brand?->name ?? ''),
                'model' => (string) $model->name,
                'ng_machine' => $ngMachine,
                'doc_no' => '',
                'issue_date' => Carbon::now()->format('d.m.Y'),
                'rev_no' => '',
                'rev_date' => '',
            ],
            'rows' => $detailRows->map(function ($row) use ($smogType, $lastStageScanByRowKey) {
                $verifiedAt = $row->smog_verified_at
                    ? Carbon::parse($row->smog_verified_at)
                    : null;

                $mapped = [
                    'customer_label' => (string) $row->customer_label,
                    'operator_name' => (string) ($row->operator_name ?? ''),
                    'date' => $verifiedAt ? $verifiedAt->format('d.m.Y') : '',
                    'date_iso' => $verifiedAt ? $verifiedAt->format('Y-m-d') : null,
                    'status' => (string) $row->smog_status,
                ];

                if ($smogType === 'smog_hours') {
                    $rowKey = $this->buildDetailRowLookupKey(
                        (int) ($row->wip_label_id ?? 0),
                        (int) ($row->production_planning_id ?? 0)
                    );
                    $lastStageScanAt = $lastStageScanByRowKey[$rowKey] ?? null;
                    $mapped['duration'] = $this->formatSmog6DurationLabel($lastStageScanAt, $verifiedAt);
                }

                return $mapped;
            })->values()->all(),
            'filters' => [
                'from_date' => $fromDate,
                'to_date' => $toDate,
                'production_model_id' => $productionModelId,
                'smog_type' => $smogType,
            ],
        ];
    }

    private function formatReportDateRange(string $fromDate, string $toDate): string
    {
        $from = Carbon::parse($fromDate)->format('d.m.Y');
        $to = Carbon::parse($toDate)->format('d.m.Y');

        return "{$from} - {$to}";
    }

    /**
     * @param  \Illuminate\Support\Collection<int, object>  $detailRows
     * @return array<string, Carbon>
     */
    // [Kiran-Designx | 2026-09-07] Batch-resolve last production stage scan per Smog 6 detail row
    private function buildLastStageScanLookupForDetailRows($detailRows): array
    {
        if ($detailRows->isEmpty()) {
            return [];
        }

        $planningIds = $detailRows
            ->pluck('production_planning_id')
            ->filter(fn ($id) => (int) $id > 0)
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        if ($planningIds === []) {
            return [];
        }

        $lastStageByPlanning = $this->resolveLastStageModelStageIdsForPlannings($planningIds);
        $wipLabelIds = $detailRows
            ->pluck('wip_label_id')
            ->filter(fn ($id) => (int) $id > 0)
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        if ($wipLabelIds === []) {
            return [];
        }

        $lastStageIds = array_values(array_unique(array_filter(array_values($lastStageByPlanning))));
        if ($lastStageIds === []) {
            return [];
        }

        $checks = WipLabelStageCheck::query()
            ->whereIn('production_planning_id', $planningIds)
            ->whereIn('wip_label_id', $wipLabelIds)
            ->whereIn('model_stage_id', $lastStageIds)
            ->whereIn('status', [
                WipLabelStageCheck::STATUS_PASSED,
                WipLabelStageCheck::STATUS_BYPASS,
            ])
            ->select([
                'wip_label_id',
                'production_planning_id',
                'model_stage_id',
                DB::raw('MAX(updated_at) as last_scan_at'),
            ])
            ->groupBy('wip_label_id', 'production_planning_id', 'model_stage_id')
            ->get();

        $lookup = [];

        foreach ($detailRows as $row) {
            $wipLabelId = (int) ($row->wip_label_id ?? 0);
            $planningId = (int) ($row->production_planning_id ?? 0);
            if ($wipLabelId <= 0 || $planningId <= 0) {
                continue;
            }

            $lastStageId = $lastStageByPlanning[$planningId] ?? null;
            if ($lastStageId === null) {
                continue;
            }

            $match = $checks->first(function ($check) use ($wipLabelId, $planningId, $lastStageId) {
                return (int) $check->wip_label_id === $wipLabelId
                    && (int) $check->production_planning_id === $planningId
                    && (int) $check->model_stage_id === $lastStageId;
            });

            if ($match?->last_scan_at === null) {
                continue;
            }

            $lookup[$this->buildDetailRowLookupKey($wipLabelId, $planningId)] = Carbon::parse($match->last_scan_at);
        }

        return $lookup;
    }

    /**
     * @param  list<int>  $planningIds
     * @return array<int, int>
     */
    private function resolveLastStageModelStageIdsForPlannings(array $planningIds): array
    {
        $traceMaps = ProductionPlanningTraceMap::query()
            ->whereIn('production_planning_id', $planningIds)
            ->orderBy('production_planning_id')
            ->orderByDesc('is_final_stage')
            ->orderByDesc('stage_sequence')
            ->get(['production_planning_id', 'model_stage_id', 'is_final_stage', 'stage_sequence']);

        $resolved = [];

        foreach ($planningIds as $planningId) {
            $planningMaps = $traceMaps->where('production_planning_id', $planningId)->values();
            if ($planningMaps->isEmpty()) {
                continue;
            }

            $finalStage = $planningMaps->firstWhere('is_final_stage', true);
            $resolved[$planningId] = (int) ($finalStage?->model_stage_id ?? $planningMaps->first()->model_stage_id);
        }

        return $resolved;
    }

    private function buildDetailRowLookupKey(int $wipLabelId, int $planningId): string
    {
        return "{$wipLabelId}:{$planningId}";
    }

    private function formatSmog6DurationLabel(?Carbon $lastStageScanAt, ?Carbon $smogVerifiedAt): string
    {
        if ($lastStageScanAt === null || $smogVerifiedAt === null) {
            return '';
        }

        $elapsedSeconds = max(0, $smogVerifiedAt->getTimestamp() - $lastStageScanAt->getTimestamp());

        return $this->formatElapsedHoursMinutes($elapsedSeconds);
    }

    private function formatElapsedHoursMinutes(int $totalSeconds): string
    {
        $hours = intdiv($totalSeconds, 3600);
        $minutes = intdiv($totalSeconds % 3600, 60);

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
     *     upload_id: int,
     *     production_planning_id: int,
     *     model_name: string,
     *     anchor_customer_label: string,
     *     prod_plan: int,
     *     status: string,
     *     excel_original_name: string,
     *     submitted_at: string|null
     *   }>,
     *   filters: array{from_date: string, to_date: string, upload_type: string}
     * }
     */
    // [Kiran-Designx | 2026-09-07] prod_plan uses full planning quantity; rows sorted for UI grouping
    public function getQualityUploadReport(string $fromDate, string $toDate, string $uploadType): array
    {
        if (! in_array($uploadType, [CustomerLabelQualityUpload::TYPE_OQC, CustomerLabelQualityUpload::TYPE_ELT], true)) {
            throw new InvalidArgumentException('Invalid quality upload report type.', 422);
        }

        $from = Carbon::parse($fromDate)->startOfDay();
        $to = Carbon::parse($toDate)->endOfDay();

        $rows = CustomerLabelQualityUpload::query()
            ->where('type', $uploadType)
            ->whereBetween('submitted_at', [$from, $to])
            ->whereHas('productionPlanning')
            ->with(['productionModel:id,name', 'productionPlanning:id,quantity'])
            ->orderBy('production_model_id')
            ->orderBy('production_planning_id')
            ->orderByDesc('submitted_at')
            ->orderByDesc('id')
            ->get()
            ->map(function (CustomerLabelQualityUpload $upload) {
                return [
                    'upload_id' => (int) $upload->id,
                    'production_planning_id' => (int) $upload->production_planning_id,
                    'model_name' => (string) ($upload->productionModel?->name ?? ''),
                    'anchor_customer_label' => (string) $upload->anchor_customer_label,
                    'prod_plan' => (int) ($upload->productionPlanning?->quantity ?? 0),
                    'status' => $this->formatUploadStatusLabel((string) $upload->final_status),
                    'excel_original_name' => (string) $upload->excel_original_name,
                    'submitted_at' => $upload->submitted_at?->toIso8601String(),
                ];
            })
            ->values()
            ->all();

        return [
            'rows' => $rows,
            'filters' => [
                'from_date' => $fromDate,
                'to_date' => $toDate,
                'upload_type' => $uploadType,
            ],
        ];
    }

    // [Kiran-Designx | 2026-09-07] Stream stored OQC/ELT Excel for report download (company-scoped via planning)
    public function downloadQualityUploadExcel(int $uploadId, string $uploadType): StreamedResponse
    {
        if (! in_array($uploadType, [CustomerLabelQualityUpload::TYPE_OQC, CustomerLabelQualityUpload::TYPE_ELT], true)) {
            throw new InvalidArgumentException('Invalid quality upload report type.', 422);
        }

        $upload = CustomerLabelQualityUpload::query()
            ->where('id', $uploadId)
            ->where('type', $uploadType)
            ->whereHas('productionPlanning')
            ->first();

        if (! $upload) {
            throw new InvalidArgumentException('Upload record not found.', 404);
        }

        $storedPath = (string) $upload->excel_stored_path;
        if ($storedPath === '' || ! Storage::disk('local')->exists($storedPath)) {
            throw new InvalidArgumentException('Uploaded Excel file not found on server.', 404);
        }

        $downloadName = (string) ($upload->excel_original_name ?: basename($storedPath));

        return Storage::disk('local')->download($storedPath, $downloadName);
    }

    private function formatUploadStatusLabel(string $finalStatus): string
    {
        return strtoupper(trim($finalStatus)) === 'OK' ? 'Pass' : 'Fail';
    }
}
