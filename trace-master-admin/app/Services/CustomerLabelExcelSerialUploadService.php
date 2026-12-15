<?php

// ============================================================
// Author : Kiran-Designx
// Date : 2026-07-01
// Description : Validates and persists customer label serial
//               numbers uploaded via Excel for production models
//               using the excel_upload generation type.
//               Validates MaterialCode against model_code,
//               pre-assigns SSNOs, and stores serials in batch.
// ============================================================

namespace App\Services;

use App\Models\CustomerLabel;
use App\Models\CustomerLabelExcelSerial;
use App\Models\CustomerLabelExcelUpload;
use App\Models\ModelStage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class CustomerLabelExcelSerialUploadService
{
    public function __construct(
        protected CustomerLabelExcelSerialReader $reader
    ) {}

    /**
     * @return array{
     *   batch_id: int,
     *   total_rows: int,
     *   starting_ssno: int,
     *   ending_ssno: int,
     *   total: int,
     *   consumed: int,
     *   remaining: int
     * }
     */
    public function upload(UploadedFile $file, int $modelStageId): array
    {
        $stage = ModelStage::with('productionModel:id,name,model_code,customer_serial_generation_type')
            ->find($modelStageId);

        if (! $stage) {
            throw new \RuntimeException('Stage not found.', 404);
        }

        $productionModel = $stage->productionModel;

        if (! $productionModel) {
            throw new \RuntimeException('Production model not found for this stage.', 422);
        }

        if (($productionModel->customer_serial_generation_type ?? 'standard') !== 'excel_upload') {
            throw new \RuntimeException(
                'This production model is not configured for Excel Upload serial generation.',
                422
            );
        }

        $modelCode = trim((string) ($productionModel->model_code ?? ''));
        if ($modelCode === '') {
            throw new \RuntimeException(
                'Model Code is not set on this production model. Please update the model before uploading.',
                422
            );
        }

        $tmpPath = $file->getRealPath();
        if (! $tmpPath) {
            throw new \RuntimeException('Could not read the uploaded file.', 422);
        }

        // Parse all rows from the Excel
        $excelRows = $this->reader->readRows($tmpPath);

        // Validate MaterialCode for every row against model_code
        foreach ($excelRows as $i => $row) {
            $excelMaterialCode = trim((string) ($row['material_code'] ?? ''));
            if (strcasecmp($excelMaterialCode, $modelCode) !== 0) {
                $rowNum = $i + 1;
                throw new \RuntimeException(
                    "Row {$rowNum}: MaterialCode \"{$excelMaterialCode}\" does not match the model code \"{$modelCode}\". Upload blocked.",
                    422
                );
            }
        }

        // [Kiran-Designx | 2026-07-01] Check for duplicates within the Excel itself before touching the DB
        $incomingSerials = array_column($excelRows, 'serial_no');
        $seen = [];
        $duplicatesInFile = [];
        foreach ($excelRows as $i => $row) {
            $sn = $row['serial_no'];
            if (isset($seen[$sn])) {
                $duplicatesInFile[] = "Row " . ($i + 1) . ": \"{$sn}\" (already seen at row {$seen[$sn]})";
            } else {
                $seen[$sn] = $i + 1;
            }
        }
        if (! empty($duplicatesInFile)) {
            $sample = implode('; ', array_slice($duplicatesInFile, 0, 3));
            $more = count($duplicatesInFile) > 3 ? ' and ' . (count($duplicatesInFile) - 3) . ' more' : '';
            throw new \RuntimeException(
                "Duplicate serial numbers found within the Excel file — nothing was inserted. {$sample}{$more}.",
                422
            );
        }

        // [Kiran-Designx | 2026-07-22] Serial numbers must be unique across the WHOLE table now,
        // not just within the same production_model_id — the same serial must never be reused
        // for any model.
        // [Kiran-Designx | 2026-07-23] Include existing model name(s) in the duplicate error message
        $existingRows = CustomerLabelExcelSerial::query()
            ->whereIn('serial_no', $incomingSerials)
            ->limit(3)
            ->get(['id', 'serial_no', 'production_model_id']);

        if ($existingRows->isNotEmpty()) {
            $modelNamesById = DB::table('production_models')
                ->whereIn('id', $existingRows->pluck('production_model_id')->unique()->filter()->all())
                ->pluck('name', 'id');

            $descriptions = $existingRows->map(function (CustomerLabelExcelSerial $row) use ($modelNamesById) {
                $modelName = $modelNamesById[(int) $row->production_model_id] ?? 'Unknown Model';

                return "\"{$row->serial_no}\" (Model: {$modelName})";
            })->all();

            $totalExisting = CustomerLabelExcelSerial::query()
                ->whereIn('serial_no', $incomingSerials)
                ->count();

            $sample = implode('; ', $descriptions);
            $more = $totalExisting > 3 ? ' and ' . ($totalExisting - 3) . ' more' : '';

            throw new \RuntimeException(
                "Duplicate serial numbers already exist in the database — nothing was inserted: {$sample}{$more}. Remove them from the Excel and re-upload.",
                422
            );
        }

        // [Kiran-Designx | 2026-07-22] Also block serials that have already been consumed into
        // customer_labels (printed) for any model/stage — report which model + stage used it.
        $this->assertNotAlreadyPrinted($incomingSerials);

        // Determine the next SSNO to continue from the last generated value
        $currentMax = $this->resolveCurrentMaxSsno((int) $productionModel->id);
        $nextSsno = $currentMax + 1;

        // Prepare file storage
        $extension = strtolower((string) ($file->getClientOriginalExtension() ?: 'xlsx'));
        if (! in_array($extension, ['xlsx', 'xls'], true)) {
            $extension = 'xlsx';
        }
        $relativePath = 'customer_label_excel/' . now()->format('Y/m') . '/' . Str::uuid() . '.' . $extension;
        $originalName = (string) ($file->getClientOriginalName() ?: 'upload.' . $extension);
        $hash = hash_file('sha256', $tmpPath) ?: null;

        $userId = (int) (auth()->id() ?? 0);
        $companyId = (int) ($stage->company_id ?? $productionModel->company_id ?? 0);
        $now = now();

        DB::beginTransaction();
        try {
            Storage::disk('local')->put($relativePath, file_get_contents($tmpPath));

            $batch = CustomerLabelExcelUpload::create([
                'company_id'          => $companyId,
                'production_model_id' => $productionModel->id,
                'model_stage_id'      => $modelStageId,
                'total_rows'          => count($excelRows),
                'excel_original_name' => $originalName,
                'excel_stored_path'   => $relativePath,
                'excel_file_hash'     => $hash,
                'uploaded_by'         => $userId,
                'uploaded_at'         => $now,
            ]);

            $insertRows = [];
            foreach ($excelRows as $idx => $row) {
                $ssno = $nextSsno + $idx;
                $insertRows[] = [
                    'company_id'              => $companyId,
                    'production_model_id'     => $productionModel->id,
                    'model_stage_id'          => $modelStageId,
                    'upload_batch_id'         => $batch->id,
                    'sno'                     => $row['sno'],
                    'serial_no'               => $row['serial_no'],
                    'm_lot_number'            => $row['m_lot_number'],
                    'sequence_serial_number'  => (string) $ssno,
                    'is_consumed'             => false,
                    'consumed_customer_label_id' => null,
                    'consumed_at'             => null,
                    'created_at'              => $now,
                    'updated_at'              => $now,
                ];
            }

            // Chunk inserts to avoid query size limits
            foreach (array_chunk($insertRows, 500) as $chunk) {
                CustomerLabelExcelSerial::insert($chunk);
            }

            DB::commit();

            $totalRows = count($excelRows);
            return [
                'batch_id'      => (int) $batch->id,
                'total_rows'    => $totalRows,
                'starting_ssno' => $nextSsno,
                'ending_ssno'   => $nextSsno + $totalRows - 1,
                'total'         => $totalRows,
                'consumed'      => 0,
                'remaining'     => $totalRows,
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
     * Get aggregated stats: total, consumed, remaining for a model+stage.
     *
     * @return array{total: int, consumed: int, remaining: int}
     */
    public function getStats(int $productionModelId, int $modelStageId): array
    {
        $total = CustomerLabelExcelSerial::query()
            ->where('production_model_id', $productionModelId)
            ->where('model_stage_id', $modelStageId)
            ->count();

        $consumed = CustomerLabelExcelSerial::query()
            ->where('production_model_id', $productionModelId)
            ->where('model_stage_id', $modelStageId)
            ->where('is_consumed', true)
            ->count();

        return [
            'total'     => $total,
            'consumed'  => $consumed,
            'remaining' => $total - $consumed,
        ];
    }

    /**
     * Paginated list of serials for a model+stage.
     *
     * [Kiran-Designx | 2026-07-22] Added optional $status filter ('available' | 'used') so the
     * UI can show available/used serials on top without loading the whole list client-side.
     *
     * @return array{data: array<int, array<string, mixed>>, total: int}
     */
    public function getSerials(
        int $productionModelId,
        int $modelStageId,
        int $limit,
        int $offset,
        ?string $status = null
    ): array {
        $query = CustomerLabelExcelSerial::query()
            ->where('production_model_id', $productionModelId)
            ->where('model_stage_id', $modelStageId);

        if ($status === 'available') {
            $query->where('is_consumed', false);
        } elseif ($status === 'used') {
            $query->where('is_consumed', true);
        }

        $query->orderBy('sno');

        $total = $query->count();

        $rows = $query->offset($offset)->limit($limit)->get()->map(fn ($r) => [
            'id'                     => $r->id,
            'sno'                    => $r->sno,
            'serial_no'              => $r->serial_no,
            'm_lot_number'           => $r->m_lot_number,
            'sequence_serial_number' => $r->sequence_serial_number,
            'is_consumed'            => (bool) $r->is_consumed,
            'consumed_customer_label_id' => $r->consumed_customer_label_id,
            'consumed_at'            => $r->consumed_at?->toDateTimeString(),
        ])->values()->all();

        return ['data' => $rows, 'total' => $total];
    }

    /**
     * [Kiran-Designx | 2026-07-22] Bulk-deletes uploaded Excel serials. Only rows that are
     * still available (is_consumed = false) AND belong to the caller's company are deleted —
     * already-used serials and rows from other companies are silently skipped (IDOR-safe).
     *
     * @param int[] $ids
     * @return array{deleted: int, skipped: int}
     */
    public function deleteSerials(array $ids, int $companyId): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if (empty($ids)) {
            return ['deleted' => 0, 'skipped' => 0];
        }

        $deletableIds = CustomerLabelExcelSerial::query()
            ->whereIn('id', $ids)
            ->where('company_id', $companyId)
            ->where('is_consumed', false)
            ->pluck('id')
            ->all();

        $deleted = 0;
        if (! empty($deletableIds)) {
            $deleted = CustomerLabelExcelSerial::query()
                ->whereIn('id', $deletableIds)
                ->delete();
        }

        return [
            'deleted' => $deleted,
            'skipped' => count($ids) - $deleted,
        ];
    }

    /**
     * [Kiran-Designx | 2026-07-22] Blocks the upload if any incoming serial has already
     * been printed/consumed into customer_labels (for ANY model/stage), reporting the
     * exact model name and stage name it was already used against.
     */
    private function assertNotAlreadyPrinted(array $incomingSerials): void
    {
        $matches = CustomerLabel::query()
            ->with(['productionModel:id,name', 'modelStage.stage:id,name'])
            ->whereIn('customer_label', $incomingSerials)
            ->limit(3)
            ->get(['id', 'customer_label', 'production_model_id', 'model_stage_id']);

        if ($matches->isEmpty()) {
            return;
        }

        $descriptions = $matches->map(function (CustomerLabel $label) {
            $modelName = $label->productionModel->name ?? 'Unknown Model';
            $stageName = $label->modelStage?->stage?->name ?? 'Unknown Stage';

            return "\"{$label->customer_label}\" (Model: {$modelName}, Stage: {$stageName})";
        })->all();

        $totalMatches = CustomerLabel::query()
            ->whereIn('customer_label', $incomingSerials)
            ->count();

        $sample = implode('; ', $descriptions);
        $more = $totalMatches > 3 ? ' and ' . ($totalMatches - 3) . ' more' : '';

        throw new \RuntimeException(
            "Serial number(s) already exist in Customer Labels (already printed) — nothing was inserted: {$sample}{$more}. Remove them from the Excel and re-upload.",
            422
        );
    }

    /**
     * Highest SSNO currently in customer_labels or customer_label_excel_serials
     * for the given production_model_id. Used to continue the sequence.
     */
    private function resolveCurrentMaxSsno(int $productionModelId): int
    {
        $maxFromLabels = (int) DB::selectOne(
            "SELECT COALESCE(MAX(CAST(sequence_serial_number AS UNSIGNED)), 0) AS m
             FROM customer_labels
             WHERE production_model_id = ?
               AND sequence_serial_number IS NOT NULL
               AND deleted_at IS NULL",
            [$productionModelId]
        )?->m;

        $maxFromExcel = (int) DB::selectOne(
            "SELECT COALESCE(MAX(CAST(sequence_serial_number AS UNSIGNED)), 0) AS m
             FROM customer_label_excel_serials
             WHERE production_model_id = ?
               AND sequence_serial_number IS NOT NULL",
            [$productionModelId]
        )?->m;

        return max($maxFromLabels, $maxFromExcel);
    }
}
