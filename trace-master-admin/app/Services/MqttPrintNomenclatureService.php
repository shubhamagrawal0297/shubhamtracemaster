<?php

namespace App\Services;

use App\Models\CustomerLabel;
use App\Models\CustomerLabelExcelSerial;
use App\Models\NomenclatureField;
use App\Models\PrintingMaster;
use App\Models\ProductionModel;
use App\Models\ProductionPlanning;
use App\Models\ProductionPlanningTraceMap;
use App\Models\WipLabel;
use App\Models\WipLabelStageCheck;
use App\Support\LabelCodeAvailability;
use App\Support\MaxSequenceSerialForModelAndPrinter;
use App\Support\PrintStageReuseSupport;
use App\Support\WipPrintStageCheckKeys;
use Illuminate\Support\Collection;
use Throwable;
use Illuminate\Support\Facades\DB;

/**
 * Builds CSSNO for MQTT print on non-WIP stages using the station's printing_master_id,
 * nomenclature from the linked printing master (segment order/codes only), and segment values
 * resolved from production_planning_trace_maps snapshot columns.
 */
class MqttPrintNomenclatureService
{
    /** @var array<int, string> */
    private const DISABLED_CODES = ['YA', 'MALPH', 'WA', 'SRL', 'RS', 'ST', 'INT', 'DT'];

    /** @var array<int, string> */
    private const DISABLED_COLUMN_KEYS = [
        'year_alphabet',
        'month_alphabet',
        'week_alphabet',
        'serial_limit',
        'reset_serial',
        'status',
        'inverter_type',
        'ac_type',
    ];

    /**
     * Persists generated CSSNO on the print station row (wip_label_stage_checks.id) then returns it.
     * Reuses non-empty actual_value when already set (e.g. reprint).
     *
     * Mirrors the WIP-side uniqueness pattern in {@see WipLabelService::generateSingleLabelForMqttStation}:
     *   1. Wrap in DB::transaction.
     *   2. lockForUpdate on the print station row + on the CSSNO snapshot for the
     *      `(production_model_id, printing_master_id)` scope to serialize concurrent prints.
     *   3. Build one candidate from the configured `serial_start` / snapshot cursor; return 409 if
     *      that code already exists in the model+printer snapshot, `wip_labels`, or `customer_labels`.
     */
    public function generateAndPersistCssNoForMqttPrint(
        WipLabel $wipLabel,
        Collection $traceMaps,
        WipLabelStageCheck $printStationCheck
    ): string {
        $existing = trim((string) ($printStationCheck->actual_value ?? ''));
        if ($existing !== '') {
            return $existing;
        }

        $printingMasterId = (int) ($printStationCheck->printing_master_id ?? 0);
        if ($printingMasterId <= 0) {
            throw new \Exception('Print station row is missing printing_master_id.', 422);
        }

        $printingMaster = PrintingMaster::query()->find($printingMasterId);
        if (! $printingMaster) {
            throw new \Exception('Printing master not found for this print station.', 404);
        }

        // Resolve production_model_id from the WIP label's planning to scope uniqueness model-wise.
        $productionModelId = (int) ProductionPlanning::query()
            ->where('id', (int) $wipLabel->production_planning_id)
            ->value('production_model_id');
        if ($productionModelId <= 0) {
            throw new \Exception('Production model not resolvable for this WIP label.', 422);
        }

        // [Kiran-Designx | 2026-07-20] Excel upload must run BEFORE nomenclature check — Excel models
        // often have empty printing-master nomenclature; serials come from uploaded Excel only.
        $productionModel = ProductionModel::query()
            ->select(['id', 'customer_serial_generation_type'])
            ->find($productionModelId);
        if ($productionModel && $productionModel->customer_serial_generation_type === 'excel_upload') {
            return $this->generateExcelSerialCssNo($wipLabel, $printStationCheck, $productionModelId);
        }

        $baseTraceMap = $this->pickTraceMapRowForPrintingMaster($traceMaps, $printingMasterId);

        $nomenclature = trim((string) ($printingMaster->nomenclature ?? ''));
        if ($nomenclature === '') {
            throw new \Exception('Printing master has no nomenclature configured.', 422);
        }

        $traceMap = $baseTraceMap->replicate();
        $traceMap->printing_master_id = $printingMasterId;

        $fieldsByCode = $this->resolveNomenclatureFieldsByCode($nomenclature);
        $terminalSerialConfig = $this->resolveTerminalSerialConfig(
            $traceMap,
            $nomenclature,
            $fieldsByCode,
            $productionModelId,
            $printingMasterId
        );

        $baseSequence = (int) ($wipLabel->sequence_no ?? 0);
        if ($baseSequence <= 0) {
            $baseSequence = (int) ($baseTraceMap->planning_starting_sequence ?? 0) + 1;
        }
        $baseSerialStart = (int) ($terminalSerialConfig['base_numeric'] ?? 0);

        return DB::transaction(function () use (
            $wipLabel,
            $printStationCheck,
            $printingMaster,
            $printingMasterId,
            $productionModelId,
            $traceMap,
            $nomenclature,
            $fieldsByCode,
            $terminalSerialConfig,
            $baseSequence,
            $baseSerialStart
        ) {
            // Re-fetch + lock the station row inside the transaction so a concurrent reprint
            // request for the same station serializes here and we can safely no-op on it.
            $lockedStationCheck = WipLabelStageCheck::query()
                ->lockForUpdate()
                ->find((int) $printStationCheck->id);
            if (! $lockedStationCheck) {
                throw new \Exception('Print station row not found while locking.', 404);
            }
            $alreadySet = trim((string) ($lockedStationCheck->actual_value ?? ''));
            if ($alreadySet !== '') {
                // Reprint / repeat call: ensure the dedicated `customer_labels` row exists
                // (also covers backfill for stations whose CSSNO was generated before this
                // table was introduced). Generation lifecycle status is set; printAction
                // is what flips is_printed/printed_at/print_count on `customer_labels`.
                $sequenceSerialNumber = $this->extractSequenceSerialNumber(
                    $alreadySet,
                    $traceMap,
                    $nomenclature,
                    $baseSequence,
                    $terminalSerialConfig,
                    $fieldsByCode,
                    $printingMaster,
                    null
                );

                $this->ensureCustomerLabelRecord(
                    $wipLabel,
                    $lockedStationCheck,
                    $printingMasterId,
                    $productionModelId,
                    $alreadySet,
                    null,
                    $sequenceSerialNumber
                );

                return $alreadySet;
            }

            // Snapshot every existing CSSNO for this printer across plannings of the same model
            // (incl. soft-deleted rows) and lockForUpdate to serialize concurrent generation
            // for the same (production_model_id, printing_master_id) scope.
            $existingCssNos = WipLabelStageCheck::query()
                ->withTrashed()
                ->where('check_type', 'print')
                ->where('printing_master_id', $printingMasterId)
                ->where('id', '!=', (int) $lockedStationCheck->id)
                ->whereNotNull('actual_value')
                ->where('actual_value', '!=', '')
                ->whereIn('production_planning_id', function ($q) use ($productionModelId) {
                    $q->select('id')
                        ->from('production_plannings')
                        ->where('production_model_id', $productionModelId);
                })
                ->lockForUpdate()
                ->pluck('actual_value')
                ->all();
            $existingLookup = array_fill_keys($existingCssNos, true);

            $lastKnownSequenceSerial = MaxSequenceSerialForModelAndPrinter::resolve(
                $productionModelId,
                $printingMasterId,
                includeTrashed: true,
                lockForUpdate: true,
                resetSerial: (string) ($traceMap->reset_serial ?? $printingMaster->reset_serial ?? '')
            );
            $nextSequenceSerial = max($lastKnownSequenceSerial + 1, $baseSerialStart > 0 ? $baseSerialStart : 1);

            $terminalEnabled = ($terminalSerialConfig['enabled'] ?? false) === true;
            $winningAttempt = 0;
            $terminalSerialSegment = null;
            $candidateSequenceSerial = $nextSequenceSerial;
            if ($terminalEnabled) {
                $terminalSerialSegment = WipPrintStageCheckKeys::formatSerialWithPadding(
                    $baseSerialStart,
                    (int) ($terminalSerialConfig['padding_width'] ?? 0),
                    max($candidateSequenceSerial - $baseSerialStart, 0)
                );
            }

            $cssNo = $this->generateCodeFromTraceMap(
                $traceMap,
                $nomenclature,
                $baseSequence,
                $terminalSerialConfig['column_key'] ?? null,
                $terminalSerialSegment,
                $fieldsByCode,
                $printingMaster
            );

            if ($cssNo === '') {
                throw new \Exception('Failed to generate CSSNO for this print station.', 422);
            }

            if (isset($existingLookup[$cssNo])) {
                throw LabelCodeAvailability::duplicateException();
            }

            LabelCodeAvailability::assertAvailable($cssNo);

            $winningTerminalSerialValue = $terminalSerialSegment;
            $winningSequenceSerialNumber = $candidateSequenceSerial;

            $lockedStationCheck->actual_value = $cssNo;
            $lockedStationCheck->save();

            $sequenceSerialNumber = $this->extractSequenceSerialNumber(
                $cssNo,
                $traceMap,
                $nomenclature,
                $baseSequence + $winningAttempt,
                $terminalSerialConfig,
                $fieldsByCode,
                $printingMaster,
                $winningTerminalSerialValue
            );
            if ($sequenceSerialNumber === null || trim($sequenceSerialNumber) === '') {
                $sequenceSerialNumber = $terminalEnabled
                    ? WipPrintStageCheckKeys::formatSerialWithPadding(
                        $baseSerialStart,
                        (int) ($terminalSerialConfig['padding_width'] ?? 0),
                        max($winningSequenceSerialNumber - $baseSerialStart, 0)
                    )
                    : (string) $winningSequenceSerialNumber;
            }
            $this->ensureCustomerLabelRecord(
                $wipLabel,
                $lockedStationCheck,
                $printingMasterId,
                $productionModelId,
                $cssNo,
                $terminalEnabled ? ($baseSequence + $winningAttempt) : null,
                $sequenceSerialNumber
            );

            return $cssNo;
        });
    }

    /**
     * Reuse the CSSNO already printed at a prior stage (no new nomenclature / serial allocation).
     *
     * Persists {@see WipLabelStageCheck::$actual_value} on this station for MQTT / checklist only.
     * Does not insert or update {@see CustomerLabel}: the source stage print station remains
     * the canonical customer_labels row for that code.
     */
    public function persistReusedCssNoForMqttPrint(
        WipLabel $wipLabel,
        WipLabelStageCheck $printStationCheck,
        int $productionPlanningId,
        int $sourceModelStageId,
        int $sourcePrintingMasterId
    ): string {
        $printingMasterId = $sourcePrintingMasterId;

        return DB::transaction(function () use (
            $wipLabel,
            $printStationCheck,
            $productionPlanningId,
            $sourceModelStageId,
            $printingMasterId
        ) {
            $lockedStationCheck = WipLabelStageCheck::query()
                ->lockForUpdate()
                ->find((int) $printStationCheck->id);
            if (! $lockedStationCheck) {
                throw new \Exception('Print station row not found while locking.', 404);
            }

            $alreadySet = trim((string) ($lockedStationCheck->actual_value ?? ''));
            if ($alreadySet !== '') {
                return $alreadySet;
            }

            $sourceTraceMaps = ProductionPlanningTraceMap::query()
                ->where('production_planning_id', $productionPlanningId)
                ->where('model_stage_id', $sourceModelStageId)
                ->orderBy('id')
                ->get();

            $sourcePrintCheck = PrintStageReuseSupport::resolveSourcePrintCheck(
                (int) $wipLabel->id,
                $sourceModelStageId,
                $printingMasterId,
                $sourceTraceMaps
            );

            if (! $sourcePrintCheck || ! WipLabelStageCheck::isPassEquivalent((int) $sourcePrintCheck->status)) {
                throw new \Exception(
                    'Complete printing at the prior stage before printing this label.',
                    422
                );
            }

            $cssNo = trim((string) ($sourcePrintCheck->actual_value ?? ''));
            if ($cssNo === '') {
                throw new \Exception('No printed code at prior stage to reuse.', 422);
            }

            $lockedStationCheck->actual_value = $cssNo;
            $lockedStationCheck->printing_master_id = $printingMasterId > 0 ? $printingMasterId : null;
            $lockedStationCheck->source_model_stage_id = $sourceModelStageId;
            $lockedStationCheck->save();

            return $cssNo;
        });
    }

    /**
     * Key = nomenclature field column_key (e.g. model_code, year, serial_start_number);
     * value = resolved segment as printed in {@see $cssNo}.
     *
     * Used on MQTT print payloads so subscribers need not parse the concatenated CSSNO string.
     *
     * @return array<string, string>
     */
    public function buildCssnoNomenclatureDataForMqttPayload(
        WipLabel $wipLabel,
        Collection $traceMaps,
        ?WipLabelStageCheck $printStationCheck,
        bool $isWipStage,
        string $cssNo
    ): array {
        if ($traceMaps->isEmpty()) {
            return [];
        }

        $printingMasterId = 0;
        if ($printStationCheck !== null && (int) ($printStationCheck->printing_master_id ?? 0) > 0) {
            $printingMasterId = (int) $printStationCheck->printing_master_id;
        } else {
            foreach (WipPrintStageCheckKeys::expectedPrintStations((int) $wipLabel->model_stage_id, $traceMaps) as $st) {
                $pm = (int) ($st['printing_master_id'] ?? 0);
                if ($pm > 0) {
                    $printingMasterId = $pm;
                    break;
                }
            }
            if ($printingMasterId <= 0) {
                $fallback = (int) ($traceMaps->first()->printing_master_id ?? 0);
                if ($fallback > 0) {
                    $printingMasterId = $fallback;
                }
            }
        }

        if ($printingMasterId <= 0) {
            return [];
        }

        try {
            $baseTraceMap = $this->pickTraceMapRowForPrintingMaster($traceMaps, $printingMasterId);
        } catch (Throwable) {
            return [];
        }

        $printingMaster = PrintingMaster::query()->find($printingMasterId);
        if (! $printingMaster) {
            return [];
        }

        $nomenclature = trim((string) ($printingMaster->nomenclature ?? ''));
        if ($nomenclature === '') {
            return [];
        }

        $productionModelId = (int) ProductionPlanning::query()
            ->where('id', (int) $wipLabel->production_planning_id)
            ->value('production_model_id');
        if ($productionModelId <= 0) {
            return [];
        }

        $wipLabel = WipLabel::query()->find((int) $wipLabel->id) ?? $wipLabel;

        $traceMap = $baseTraceMap->replicate();
        $traceMap->printing_master_id = $printingMasterId;

        $fieldsByCode = $this->resolveNomenclatureFieldsByCode($nomenclature);
        $terminalSerialConfig = $this->resolveTerminalSerialConfig(
            $traceMap,
            $nomenclature,
            $fieldsByCode,
            $productionModelId,
            $printingMasterId
        );

        $sequence = (int) ($wipLabel->sequence_no ?? 0);
        if ($sequence <= 0) {
            $sequence = (int) ($baseTraceMap->planning_starting_sequence ?? 0) + 1;
        }

        $terminalEnabled = ($terminalSerialConfig['enabled'] ?? false) === true;
        $terminalSerialColumnKey = $terminalEnabled ? ($terminalSerialConfig['column_key'] ?? null) : null;
        $storedSequenceSerial = $this->resolveStoredSequenceSerialNumberForMqttPayload(
            $wipLabel,
            $printStationCheck,
            $printingMasterId
        );
        $terminalSerialSegment = $storedSequenceSerial;

        if ($terminalEnabled && ($terminalSerialSegment === null || $terminalSerialSegment === '')
            && trim($cssNo) !== '') {
            $parsed = $this->extractTerminalSerialSegmentFromCssNo(
                trim($cssNo),
                $terminalSerialConfig
            );
            if ($parsed !== null && $parsed !== '') {
                $terminalSerialSegment = $parsed;
            }
        }

        $map = $this->buildNomenclatureColumnKeyValueMap(
            $traceMap,
            $nomenclature,
            $sequence,
            $terminalSerialColumnKey,
            $terminalSerialSegment,
            $fieldsByCode,
            $printingMaster
        );

        if ($terminalEnabled) {
            $serialForPayload = $storedSequenceSerial ?? $terminalSerialSegment;
            if ($serialForPayload !== null && $serialForPayload !== '') {
                $map['serial_start_number'] = $serialForPayload;

                return $map;
            }
        }

        return $this->padSerialStartNumberInNomenclatureMap($map, $terminalSerialConfig);
    }

    /**
     * SSNO segment for MQTT payloads: prefer persisted {@see CustomerLabel::$sequence_serial_number}
     * or {@see WipLabel::$sequence_serial_number} (never the configured trace-map start).
     */
    private function resolveStoredSequenceSerialNumberForMqttPayload(
        WipLabel $wipLabel,
        ?WipLabelStageCheck $printStationCheck,
        int $printingMasterId
    ): ?string {
        if ($printStationCheck !== null) {
            $fromStation = CustomerLabel::query()
                ->where('station_id', (int) $printStationCheck->id)
                ->value('sequence_serial_number');
            $trimmed = trim((string) ($fromStation ?? ''));
            if ($trimmed !== '') {
                return $trimmed;
            }
        }

        $fromWip = trim((string) ($wipLabel->sequence_serial_number ?? ''));
        if ($fromWip !== '') {
            return $fromWip;
        }

        $customerQuery = CustomerLabel::query()
            ->where('wip_label_id', (int) $wipLabel->id)
            ->whereNotNull('sequence_serial_number')
            ->where('sequence_serial_number', '!=', '');

        if ($printingMasterId > 0) {
            $customerQuery->where('printing_master_id', $printingMasterId);
        }

        $fromCustomer = trim((string) ($customerQuery->orderByDesc('id')->value('sequence_serial_number') ?? ''));
        if ($fromCustomer !== '') {
            return $fromCustomer;
        }

        return null;
    }

    /**
     * Last-resort: trailing digits from CSSNO with SSNO padding width (avoids matching year "2026").
     */
    private function extractTerminalSerialSegmentFromCssNo(string $cssNo, array $terminalSerialConfig): ?string
    {
        $cssNo = trim($cssNo);
        if ($cssNo === '') {
            return null;
        }

        $width = (int) ($terminalSerialConfig['padding_width'] ?? 0);
        if ($width > 0 && strlen($cssNo) >= $width) {
            $tail = substr($cssNo, -$width);
            if (preg_match('/^\d+$/', $tail)) {
                return $tail;
            }
        }

        if (preg_match('/(\d+)$/', $cssNo, $matches)) {
            return $matches[1];
        }

        return null;
    }

    /**
     * Align {@see serial_start_number} with the padded segment printed in CSSNO (DB may store "6" vs "006").
     *
     * @param  array<string, string>  $map
     * @return array<string, string>
     */
    private function padSerialStartNumberInNomenclatureMap(array $map, array $terminalSerialConfig): array
    {
        if (($terminalSerialConfig['enabled'] ?? false) !== true) {
            return $map;
        }

        $key = 'serial_start_number';
        if (! array_key_exists($key, $map)) {
            return $map;
        }

        $raw = trim((string) ($map[$key] ?? ''));
        if ($raw === '' || ! ctype_digit($raw)) {
            return $map;
        }

        $base = (int) ($terminalSerialConfig['base_numeric'] ?? 0);
        $width = (int) ($terminalSerialConfig['padding_width'] ?? 0);

        // Value is already the padded segment printed on the label (e.g. "001"), not a bare counter.
        if ($width > 0 && strlen($raw) >= $width) {
            $map[$key] = $raw;

            return $map;
        }

        $numeric = (int) $raw;
        $offset = max($numeric - $base, 0);
        $map[$key] = WipPrintStageCheckKeys::formatSerialWithPadding($base, $width, $offset);

        return $map;
    }

    /**
     * @return array<string, string>
     */
    private function buildNomenclatureColumnKeyValueMap(
        ProductionPlanningTraceMap $traceMap,
        string $nomenclature,
        int $sequence,
        ?string $terminalSerialColumnKey,
        ?string $terminalSerialSegment,
        $fieldsByCode,
        ?PrintingMaster $printingMaster
    ): array {
        if (trim($nomenclature) === '') {
            return [];
        }

        $codes = array_values(array_filter(array_map('trim', explode('-', $nomenclature))));
        $codes = array_values(array_filter($codes, fn (string $code) => ! $this->isDisabledCode($code)));
        if ($codes === []) {
            return [];
        }

        if ($fieldsByCode === null) {
            $fieldsByCode = NomenclatureField::query()
                ->whereIn('code', $codes)
                ->get()
                ->keyBy('code');
        }

        $out = [];
        foreach ($codes as $code) {
            $field = $fieldsByCode->get($code);
            if (! $field || empty($field->column_key)) {
                continue;
            }

            $columnKey = trim((string) $field->column_key);
            if ($columnKey === '') {
                continue;
            }

            $out[$columnKey] = $this->resolveNomenclatureValueFromTraceMap(
                (string) $code,
                $columnKey,
                $traceMap,
                $sequence,
                $terminalSerialColumnKey,
                $terminalSerialSegment,
                $printingMaster
            );
        }

        return $out;
    }

    /**
     * Upsert the {@see CustomerLabel} row for this print station check.
     *
     * Keyed on `station_id` (= `wip_label_stage_checks.id`) which is unique per active row
     * via the table's `customer_labels_station_unique` index. Status starts at
     * {@see CustomerLabel::STATUS_GENERATED}; downstream stage scans flip it to
     * {@see CustomerLabel::STATUS_SCANNED} via `StationValidationController::priorLabelScan`.
     */
    /**
     * Excel-upload generation path.
     *
     * Picks the next unconsumed row from customer_label_excel_serials (ordered by sno),
     * uses its serial_no directly as the customer label value, and marks it consumed.
     * The standard nomenclature / serial-cursor logic is bypassed entirely.
     *
     * Concurrent safety: the station check row and the selected excel serial row are both
     * locked via lockForUpdate inside a single transaction.
     */
    // [Kiran-Designx | 2026-07-02] New method — handles excel_upload serial consumption at print time
    private function generateExcelSerialCssNo(
        WipLabel $wipLabel,
        WipLabelStageCheck $printStationCheck,
        int $productionModelId
    ): string {
        return DB::transaction(function () use ($wipLabel, $printStationCheck, $productionModelId) {
            // Lock the station check row to serialize concurrent print requests.
            $lockedCheck = WipLabelStageCheck::query()
                ->lockForUpdate()
                ->find((int) $printStationCheck->id);
            if (! $lockedCheck) {
                throw new \Exception('Print station row not found while locking.', 404);
            }

            // Race-condition guard: another request already set the value in the window
            // between the outer non-transactional check and acquiring this lock.
            $alreadySet = trim((string) ($lockedCheck->actual_value ?? ''));
            if ($alreadySet !== '') {
                $this->ensureCustomerLabelRecord(
                    $wipLabel,
                    $lockedCheck,
                    (int) ($lockedCheck->printing_master_id ?? 0),
                    $productionModelId,
                    $alreadySet,
                    null,
                    null,
                    null
                );

                return $alreadySet;
            }

            $modelStageId = (int) $lockedCheck->model_stage_id;

            // Pick the next unconsumed serial in upload order (sno), locked to prevent
            // a second concurrent print from consuming the same row.
            $excelSerial = CustomerLabelExcelSerial::query()
                ->where('production_model_id', $productionModelId)
                ->where('model_stage_id', $modelStageId)
                ->where('is_consumed', false)
                ->orderBy('sno')
                ->lockForUpdate()
                ->first();

            if (! $excelSerial) {
                throw new \Exception(
                    'No remaining Excel serials for this model and stage. '
                    . 'Please upload a new Excel file from the stage configuration.',
                    422
                );
            }

            $cssNo              = (string) $excelSerial->serial_no;
            $sequenceSerialNumber = (trim((string) ($excelSerial->sequence_serial_number ?? '')) !== '')
                ? (string) $excelSerial->sequence_serial_number
                : null;
            $mLotNumber = $excelSerial->m_lot_number;

            // Safety-net uniqueness check (upload service already blocks duplicates at
            // upload time, but guards against edge cases such as manual DB edits).
            LabelCodeAvailability::assertAvailable($cssNo);

            // Persist the CSSNO on the station check row.
            $lockedCheck->actual_value = $cssNo;
            $lockedCheck->save();

            // Insert the customer_labels row.
            $this->ensureCustomerLabelRecord(
                $wipLabel,
                $lockedCheck,
                (int) ($lockedCheck->printing_master_id ?? 0),
                $productionModelId,
                $cssNo,
                null,
                $sequenceSerialNumber,
                $mLotNumber
            );

            // Mark the excel serial as consumed and link it to the customer_labels row.
            $consumedLabelId = CustomerLabel::query()
                ->where('station_id', (int) $lockedCheck->id)
                ->value('id');
            $excelSerial->is_consumed               = true;
            $excelSerial->consumed_at               = now();
            $excelSerial->consumed_customer_label_id = $consumedLabelId;
            $excelSerial->save();

            return $cssNo;
        });
    }

    // [Kiran-Designx | 2026-07-02] Added optional $mLotNumber — stored when label is generated via excel_upload type
    private function ensureCustomerLabelRecord(
        WipLabel $wipLabel,
        WipLabelStageCheck $stationCheck,
        int $printingMasterId,
        int $productionModelId,
        string $customerLabel,
        ?int $sequenceNo,
        ?string $sequenceSerialNumber,
        ?string $mLotNumber = null
    ): void {
        try {
            $exists = CustomerLabel::query()
                ->where('station_id', (int) $stationCheck->id)
                ->exists();

            if (! $exists) {
                CustomerLabel::create([
                    'station_id'             => (int) $stationCheck->id,
                    'company_id'             => $wipLabel->company_id !== null ? (int) $wipLabel->company_id : null,
                    'production_planning_id' => (int) $stationCheck->production_planning_id,
                    'production_model_id'    => ($productionModelId > 0
                        ? $productionModelId
                        : (int) ($wipLabel->production_model_id ?? 0)) ?: null,
                    'wip_label_id'           => (int) $wipLabel->id,
                    'model_stage_id'         => (int) $stationCheck->model_stage_id,
                    'stage_id'               => (int) $stationCheck->stage_id,
                    'printing_master_id'     => $printingMasterId > 0 ? $printingMasterId : null,
                    'customer_label'         => $customerLabel,
                    'sequence_no'            => $sequenceNo,
                    'sequence_serial_number' => $sequenceSerialNumber,
                    'm_lot_number'           => $mLotNumber,
                    'status'                 => CustomerLabel::STATUS_GENERATED,
                ]);
            }
            // Record already exists (reprint): nothing to update here.
            // is_printed, printed_at, print_count are handled by printAction.
        } catch (Throwable $e) {
            if ($this->isDuplicateCustomerLabelException($e)) {
                throw LabelCodeAvailability::duplicateException($e);
            }

            throw $e;
        }
    }

    private function isDuplicateCustomerLabelException(Throwable $e): bool
    {
        $message = strtolower($e->getMessage());

        if (! str_contains($message, 'duplicate entry')) {
            return false;
        }

        return str_contains($message, 'customer_label')
            || str_contains($message, 'uq_customer_labels_customer_label')
            || str_contains($message, 'uq_customer_labels_station_id')
            || str_contains($message, 'station_id');
    }

    /**
     * Resolve the SSNO serial segment string as printed on the customer label (leading zeros preserved).
     */
    private function extractSequenceSerialNumber(
        string $customerLabel,
        ProductionPlanningTraceMap $traceMap,
        string $nomenclature,
        int $sequence,
        array $terminalSerialConfig,
        $fieldsByCode,
        ?PrintingMaster $printingMaster,
        ?string $terminalSerialSegment
    ): ?string {
        $customerLabel = trim($customerLabel);
        if ($customerLabel === '') {
            return null;
        }

        $codes = $this->filteredNomenclatureCodes($nomenclature);
        if ($codes === []) {
            return null;
        }

        $ssnoIndex = $this->ssnoSegmentIndex($codes, $fieldsByCode);
        if ($ssnoIndex === null) {
            return null;
        }

        $terminalColumnKey = ($terminalSerialConfig['enabled'] ?? false)
            ? ($terminalSerialConfig['column_key'] ?? null)
            : null;

        // Reprint/backfill: no computed segment — parse from persisted label, not WIP sequence_no.
        if ($terminalSerialSegment === null || trim($terminalSerialSegment) === '') {
            $prefix = '';
            foreach ($codes as $index => $code) {
                if ($index === $ssnoIndex) {
                    break;
                }

                $field = $fieldsByCode->get($code);
                if (! $field || empty($field->column_key)) {
                    continue;
                }

                $prefix .= $this->resolveNomenclatureValueFromTraceMap(
                    (string) $code,
                    (string) $field->column_key,
                    $traceMap,
                    $sequence,
                    $terminalColumnKey,
                    $terminalSerialSegment,
                    $printingMaster
                );
            }

            if ($prefix !== '' && str_starts_with($customerLabel, $prefix)) {
                $fromLabel = $this->parseSequenceSerialNumber(substr($customerLabel, strlen($prefix)));
                if ($fromLabel !== null) {
                    return $fromLabel;
                }
            }
        }

        $ssnoCode = $codes[$ssnoIndex];
        $segmentValue = $this->resolveNomenclatureValueFromTraceMap(
            (string) $ssnoCode,
            'serial_start_number',
            $traceMap,
            $sequence,
            $terminalColumnKey,
            $terminalSerialSegment,
            $printingMaster
        );

        $parsed = $this->parseSequenceSerialNumber($segmentValue);
        if ($parsed !== null) {
            return $parsed;
        }

        $prefix = '';
        foreach ($codes as $index => $code) {
            if ($index === $ssnoIndex) {
                break;
            }

            $field = $fieldsByCode->get($code);
            if (! $field || empty($field->column_key)) {
                continue;
            }

            $prefix .= $this->resolveNomenclatureValueFromTraceMap(
                (string) $code,
                (string) $field->column_key,
                $traceMap,
                $sequence,
                ($terminalSerialConfig['enabled'] ?? false) ? ($terminalSerialConfig['column_key'] ?? null) : null,
                $terminalSerialSegment,
                $printingMaster
            );
        }

        if ($prefix !== '' && str_starts_with($customerLabel, $prefix)) {
            return $this->parseSequenceSerialNumber(substr($customerLabel, strlen($prefix)));
        }

        return null;
    }

    /**
     * @return array<int, string>
     */
    private function filteredNomenclatureCodes(string $nomenclature): array
    {
        $codes = array_values(array_filter(array_map('trim', explode('-', $nomenclature))));
        $codes = array_values(array_filter($codes, fn (string $code) => ! $this->isDisabledCode($code)));

        return $codes;
    }

    /**
     * @param  array<int, string>  $codes
     */
    private function ssnoSegmentIndex(array $codes, $fieldsByCode): ?int
    {
        $ssnoIndex = null;

        foreach ($codes as $index => $code) {
            $field = $fieldsByCode->get($code);
            if ($field && trim((string) $field->column_key) === 'serial_start_number') {
                $ssnoIndex = $index;
            }
        }

        return $ssnoIndex;
    }

    private function parseSequenceSerialNumber(?string $value): ?string
    {
        $value = trim((string) $value);
        if ($value === '' || ! preg_match('/\d/', $value)) {
            return null;
        }

        if (preg_match('/^\d+$/', $value)) {
            return $value;
        }

        if (preg_match('/(\d+)$/', $value, $matches)) {
            return $matches[1];
        }

        return null;
    }

    /**
     * Trace-map row for this planning/stage whose printing_master_id matches the station checklist.
     */
    private function pickTraceMapRowForPrintingMaster(Collection $traceMaps, int $printingMasterId): ProductionPlanningTraceMap
    {
        $row = $traceMaps
            ->filter(static fn (ProductionPlanningTraceMap $r) => (int) ($r->printing_master_id ?? 0) === $printingMasterId)
            ->sortBy('id')
            ->first();

        if (! $row) {
            throw new \Exception('No trace map row found for this printing_master_id.', 404);
        }

        return $row;
    }

    /**
     * Builds the print code from nomenclature: missing or empty field values become empty string
     * segments (no error). Uses fallback WIP-style code only when every segment is empty.
     */
    private function generateCodeFromTraceMap(
        ProductionPlanningTraceMap $traceMap,
        string $nomenclature,
        int $sequence,
        ?string $terminalSerialColumnKey,
        ?string $terminalSerialSegment,
        $fieldsByCode = null,
        ?PrintingMaster $printingMaster = null
    ): string {
        if (trim($nomenclature) === '') {
            return $this->generateFallbackCodeFromTraceMap($traceMap, $sequence);
        }

        $codes = array_values(array_filter(array_map('trim', explode('-', $nomenclature))));
        $codes = array_values(array_filter($codes, fn (string $code) => ! $this->isDisabledCode($code)));
        if (empty($codes)) {
            return $this->generateFallbackCodeFromTraceMap($traceMap, $sequence);
        }

        if ($fieldsByCode === null) {
            $fieldsByCode = NomenclatureField::query()
                ->whereIn('code', $codes)
                ->get()
                ->keyBy('code');
        }

        $segments = [];
        foreach ($codes as $code) {
            $field = $fieldsByCode->get($code);
            if (! $field || empty($field->column_key)) {
                $segments[] = '';

                continue;
            }

            $segments[] = $this->resolveNomenclatureValueFromTraceMap(
                (string) $code,
                (string) $field->column_key,
                $traceMap,
                $sequence,
                $terminalSerialColumnKey,
                $terminalSerialSegment,
                $printingMaster
            );
        }

        $joined = implode('', $segments);
        if ($joined === '') {
            return $this->generateFallbackCodeFromTraceMap($traceMap, $sequence);
        }

        return $joined;
    }

    private function resolveNomenclatureFieldsByCode(string $nomenclature)
    {
        $codes = array_values(array_filter(array_map('trim', explode('-', $nomenclature))));
        $codes = array_values(array_filter($codes, fn (string $code) => ! $this->isDisabledCode($code)));
        if (empty($codes)) {
            return collect();
        }

        return NomenclatureField::query()
            ->whereIn('code', $codes)
            ->get()
            ->keyBy('code');
    }

    private function resolveNomenclatureValueFromTraceMap(
        string $token,
        string $columnKey,
        ProductionPlanningTraceMap $traceMap,
        int $sequence,
        ?string $terminalSerialColumnKey,
        ?string $terminalSerialSegment,
        ?PrintingMaster $printingMaster = null
    ): string {
        $columnKey = trim($columnKey);
        if ($this->isDisabledColumnKey($columnKey)) {
            return '';
        }

        $configured = $this->fixedValueFromPrintingMasterConfigByToken($printingMaster, $token);
        if ($configured !== '') {
            return $configured;
        }

        if (strtoupper(trim($token)) === 'W' || $columnKey === 'week') {
            return $this->isoWeekSegmentFromSystemDate();
        }

        if (! $this->tokenAllowsTraceMapFallback($token)) {
            return '';
        }

        if ($columnKey === 'serial_start_number' && $terminalSerialColumnKey === 'serial_start_number') {
            if ($terminalSerialSegment !== null && $terminalSerialSegment !== '') {
                return (string) $terminalSerialSegment;
            }

            return (string) $sequence;
        }

        if ($columnKey === 'serial_start_number' && $terminalSerialColumnKey !== 'serial_start_number') {
            $spec = WipPrintStageCheckKeys::parseSerialStartSpec($traceMap);

            return WipPrintStageCheckKeys::formatSerialWithPadding(
                $spec['base_numeric'],
                $spec['padding_width'],
                0
            );
        }

        $value = data_get($traceMap, $columnKey);
        if (is_null($value)) {
            $value = data_get($traceMap, 'model_' . $columnKey);
        }

        if (is_null($value)) {
            $value = match ($columnKey) {
                'line_code' => (string) ($traceMap->line_code ?? ''),
                'line_name' => (string) ($traceMap->line_name ?? ''),
                'stage_code' => (string) ($traceMap->stage_code ?? ''),
                'stage_name' => (string) ($traceMap->stage_name ?? ''),
                'inverter_type' => (string) ($traceMap->model_inverter_code ?? ''),
                'inverter_code' => (string) ($traceMap->model_inverter_code ?? ''),
                'ac_type' => (string) ($traceMap->model_ac_type_code ?? ''),
                'ac_type_code' => (string) ($traceMap->model_ac_type_code ?? ''),
                'brand' => (string) ($traceMap->model_brand_id ?? ''),
                'model_code_rating' => (string) ($traceMap->model_code_rating ?? $traceMap->model_code ?? ''),
                'model_code' => (string) ($traceMap->model_code ?? ''),
                'kit_number' => (string) ($traceMap->model_kit_number ?? ''),
                'factory_code' => (string) ($traceMap->factory_code ?? ''),
                'location_code' => (string) ($traceMap->location_code ?? ''),
                'year' => (string) ($traceMap->year ?? ''),
                'year_alphabet' => (string) ($traceMap->year_alphabet ?? ''),
                'month' => (string) ($traceMap->month ?? ''),
                'month_alphabet' => (string) ($traceMap->month_alphabet ?? ''),
                'week' => (string) ($traceMap->week ?? ''),
                'week_alphabet' => (string) ($traceMap->week_alphabet ?? ''),
                'day' => (string) ($traceMap->day ?? ''),
                'special_character' => (string) ($traceMap->special_character ?? ''),
                'serial_limit' => (string) ($traceMap->serial_limit ?? ''),
                'reset_serial' => (string) ($traceMap->reset_serial ?? ''),
                'wip_prefix' => (string) ($traceMap->wip_prefix ?? 'WIP'),
                'printing_category' => (string) ($traceMap->printing_category_id ?? ''),
                'customer_serial_number' => '',
                default => null,
            };
        }

        return trim((string) ($value ?? ''));
    }

    private function resolveTerminalSerialConfig(
        ProductionPlanningTraceMap $traceMap,
        string $nomenclature,
        $fieldsByCode,
        int $productionModelId,
        int $printingMasterId
    ): array {
        $codes = array_values(array_filter(array_map('trim', explode('-', $nomenclature))));
        $codes = array_values(array_filter($codes, fn (string $code) => ! $this->isDisabledCode($code)));
        if (empty($codes)) {
            return ['enabled' => false, 'column_key' => null, 'base_numeric' => 0, 'padding_width' => 0];
        }

        $hasTerminalSerialToken = false;
        foreach ($codes as $code) {
            $field = $fieldsByCode->get($code);
            $columnKey = trim((string) ($field->column_key ?? $code));
            if ($columnKey === 'serial_start_number') {
                $hasTerminalSerialToken = true;
                break;
            }
        }
        if (! $hasTerminalSerialToken) {
            return ['enabled' => false, 'column_key' => null, 'base_numeric' => 0, 'padding_width' => 0];
        }

        $spec = $this->resolveSerialStartSpecFromTraceMaps($productionModelId, $printingMasterId, $traceMap);

        return [
            'enabled' => true,
            'column_key' => 'serial_start_number',
            'base_numeric' => $spec['base_numeric'],
            'padding_width' => $spec['padding_width'],
        ];
    }

    /**
     * Resolve SSNO base from production_planning_trace_maps for a
     * (production_model_id, printing_master_id) pair; fallback to current trace row.
     *
     * @return array{base_numeric: int, padding_width: int}
     */
    private function resolveSerialStartSpecFromTraceMaps(
        int $productionModelId,
        int $printingMasterId,
        ProductionPlanningTraceMap $fallbackTraceMap
    ): array {
        if ($productionModelId > 0 && $printingMasterId > 0) {
            $serialStart = ProductionPlanningTraceMap::query()
                ->where('production_model_id', $productionModelId)
                ->where('printing_master_id', $printingMasterId)
                ->whereNotNull('serial_start_number')
                ->where('serial_start_number', '!=', '')
                ->orderByDesc('production_planning_id')
                ->orderByDesc('id')
                ->value('serial_start_number');

            if ($serialStart !== null && trim((string) $serialStart) !== '') {
                return WipPrintStageCheckKeys::parseSerialStartSpec([
                    'serial_start_number' => (string) $serialStart,
                ]);
            }
        }

        return WipPrintStageCheckKeys::parseSerialStartSpec($fallbackTraceMap);
    }

    private function generateFallbackCodeFromTraceMap(ProductionPlanningTraceMap $traceMap, int $sequence): string
    {
        $prefix = 'WIP';
        $lineCode = str_pad((string) ($traceMap->line_id ?? 0), 3, '0', STR_PAD_LEFT);
        $modelCode = str_pad((string) ($traceMap->production_model_id ?? 0), 2, '0', STR_PAD_LEFT);
        $year = date('y');
        $sequenceStr = str_pad((string) $sequence, 5, '0', STR_PAD_LEFT);

        return $prefix . $lineCode . $modelCode . $year . $sequenceStr;
    }

    private function isDisabledCode(string $code): bool
    {
        return in_array(strtoupper(trim($code)), self::DISABLED_CODES, true);
    }

    private function isDisabledColumnKey(string $columnKey): bool
    {
        return in_array(trim($columnKey), self::DISABLED_COLUMN_KEYS, true);
    }

    private function currentMonthKey(): string
    {
        return now()->format('Y-m');
    }

    private function isoWeekSegmentFromSystemDate(): string
    {
        return str_pad((string) now(config('app.timezone'))->isoWeek(), 2, '0', STR_PAD_LEFT);
    }

    private function fixedValueFromPrintingMasterConfigByToken(?PrintingMaster $printingMaster, string $token): string
    {
        if (! $printingMaster) {
            return '';
        }
        $config = $printingMaster->nomenclature_config_json;
        if (is_string($config)) {
            $config = json_decode($config, true);
        }
        if (! is_array($config)) {
            return '';
        }
        $monthKey = $this->currentMonthKey();
        $monthRow = $config['month_configs'][$monthKey] ?? null;
        if (! is_array($monthRow)) {
            return '';
        }
        $segment = $monthRow['values'][$token] ?? null;
        if (! is_array($segment)) {
            return '';
        }
        return trim((string) ($segment['fixedValue'] ?? ''));
    }

    private function tokenAllowsTraceMapFallback(string $token): bool
    {
        return in_array(strtoupper(trim($token)), ['MC', 'MCR', 'INC', 'DTC', 'KIT', 'SSNO', 'LC', 'WIP'], true);
    }
}
