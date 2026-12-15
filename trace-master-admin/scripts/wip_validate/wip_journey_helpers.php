<?php

/**
 * Shared helpers for manual WIP journey test scripts (not used by production).
 */

use App\Models\ProductionPlanningTraceMap;
use App\Models\StageValidationRule;
use App\Models\WipLabel;
use App\Models\WipLabelStageCheck;
use App\Services\MqttPrintNomenclatureService;
use App\Support\MaxSequenceSerialForModelAndPrinter;
use App\Support\ResetSerialPeriod;
use App\Support\WipPrintStageCheckKeys;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

function wip_journey_log(string $msg, array $ctx = []): void
{
    $line = '[' . date('H:i:s') . '] ' . $msg;
    if ($ctx !== []) {
        $line .= ' ' . json_encode($ctx, JSON_UNESCAPED_SLASHES);
    }
    echo $line . PHP_EOL;
}

/**
 * Same reset-serial policy normalization as production ({@see ResetSerialPeriod}).
 */
function wip_journey_reset_serial_policy(?string $resetSerial): string
{
    return ResetSerialPeriod::normalize($resetSerial);
}

/**
 * Resolves max SSNO for model + print type, honoring monthly/yearly period boundaries.
 */
function wip_journey_max_sequence_serial(
    int $productionModelId,
    int $printingMasterId,
    ?string $resetSerial = null,
    bool $lockForUpdate = false
): int {
    return MaxSequenceSerialForModelAndPrinter::resolve(
        $productionModelId,
        $printingMasterId,
        includeTrashed: true,
        lockForUpdate: $lockForUpdate,
        resetSerial: $resetSerial
    );
}

/**
 * Mirrors production next-SSNO calculation ({@see WipLabelService::generateSingleLabelForMqttStation}).
 *
 * @return array{
 *   production_model_id: int,
 *   printing_master_id: int,
 *   reset_serial: string,
 *   period_start: ?string,
 *   serial_start_number: mixed,
 *   base_serial_start: int,
 *   max_sequence_serial_in_period: int,
 *   max_sequence_serial_all_time: int,
 *   next_sequence_serial: int
 * }
 */
function wip_journey_serial_context(
    ProductionPlanningTraceMap $traceMap,
    bool $lockForUpdate = false
): array {
    $productionModelId = (int) ($traceMap->production_model_id ?? 0);
    $printingMasterId = (int) ($traceMap->printing_master_id ?? 0);
    $resetSerial = (string) ($traceMap->reset_serial ?? '');
    $spec = WipPrintStageCheckKeys::parseSerialStartSpec($traceMap);
    $baseSerialStart = (int) ($spec['base_numeric'] ?? 0);
    $periodStart = ResetSerialPeriod::periodStartAt($resetSerial);

    $maxInPeriod = 0;
    $maxAllTime = 0;
    if ($productionModelId > 0 && $printingMasterId > 0) {
        $maxInPeriod = MaxSequenceSerialForModelAndPrinter::resolve(
            $productionModelId,
            $printingMasterId,
            includeTrashed: false,
            lockForUpdate: $lockForUpdate,
            resetSerial: $resetSerial
        );
        $maxAllTime = MaxSequenceSerialForModelAndPrinter::resolve(
            $productionModelId,
            $printingMasterId,
            includeTrashed: false,
            lockForUpdate: false,
            resetSerial: 'none'
        );
    }

    $nextSequenceSerial = max($maxInPeriod + 1, $baseSerialStart > 0 ? $baseSerialStart : 1);

    return [
        'production_model_id' => $productionModelId,
        'printing_master_id' => $printingMasterId,
        'reset_serial' => wip_journey_reset_serial_policy($resetSerial),
        'period_start' => $periodStart?->format('Y-m-d H:i:s'),
        'serial_start_number' => $traceMap->serial_start_number,
        'base_serial_start' => $baseSerialStart,
        'max_sequence_serial_in_period' => $maxInPeriod,
        'max_sequence_serial_all_time' => $maxAllTime,
        'next_sequence_serial' => $nextSequenceSerial,
    ];
}

function wip_journey_log_serial_context(string $label, ProductionPlanningTraceMap $traceMap): void
{
    wip_journey_log($label, wip_journey_serial_context($traceMap));
}

function wip_journey_stage_is_wip(int $productionPlanningId, int $modelStageId): bool
{
    return ProductionPlanningTraceMap::query()
        ->where('production_planning_id', $productionPlanningId)
        ->where('model_stage_id', $modelStageId)
        ->where('is_wip_stage', true)
        ->exists();
}

/**
 * WIP stage: print-action only (WIP code is the printed value).
 * Non-WIP stage: mqtt-print (generates customer_labels + CSSNO) then print-action.
 */
function wip_journey_process_print_check(
    WipLabel $label,
    WipLabelStageCheck $check,
    int $productionPlanningId,
    int $modelStageId,
    \App\Http\Controllers\Api\StationValidationController $stationController
): Response {
    if ((string) $check->check_type !== 'print') {
        throw new InvalidArgumentException('Not a print station check');
    }

    $isWipStage = wip_journey_stage_is_wip($productionPlanningId, $modelStageId);

    if (! $isWipStage) {
        $printTraceMap = $check->trace_map_id
            ? ProductionPlanningTraceMap::query()->find((int) $check->trace_map_id)
            : ProductionPlanningTraceMap::query()
                ->where('production_planning_id', $productionPlanningId)
                ->where('model_stage_id', $modelStageId)
                ->where('printing_master_id', (int) ($check->printing_master_id ?? 0))
                ->orderBy('id')
                ->first();
        if ($printTraceMap) {
            wip_journey_log_serial_context('    CSSNO serial context (before customer label)', $printTraceMap);
        }

        $mqttReq = Request::create('/api/v1/planning-scan/mqtt-print', 'POST', [
            'wip_label_id' => (int) $label->id,
            'production_planning_id' => $productionPlanningId,
            'model_stage_id' => $modelStageId,
            'station_id' => (int) $check->id,
        ]);
        $mqttRes = $stationController->mqttPrint($mqttReq);
        $mqttBody = json_decode($mqttRes->getContent(), true);
        wip_journey_log('    mqtt-print (customer label)', [
            'http' => $mqttRes->getStatusCode(),
            'station_id' => $check->id,
            'body' => $mqttBody,
        ]);

        if ($mqttRes->getStatusCode() >= 400) {
            $traceMaps = ProductionPlanningTraceMap::query()
                ->where('production_planning_id', $productionPlanningId)
                ->where('model_stage_id', $modelStageId)
                ->orderBy('stage_sequence')
                ->orderBy('id')
                ->get();

            /** @var MqttPrintNomenclatureService $nomenclature */
            $nomenclature = app(MqttPrintNomenclatureService::class);
            $cssNo = $nomenclature->generateAndPersistCssNoForMqttPrint(
                $label,
                $traceMaps,
                $check->fresh()
            );
            wip_journey_log('    customer label generated via nomenclature (MQTT publish failed/skipped)', [
                'css_no' => $cssNo,
                'customer_label_row' => DB::table('customer_labels')
                    ->where('station_id', (int) $check->id)
                    ->value('customer_label'),
            ]);
        } else {
            $cssNo = DB::table('customer_labels')
                ->where('station_id', (int) $check->id)
                ->value('customer_label');
            wip_journey_log('    customer_labels row', ['station_id' => $check->id, 'customer_label' => $cssNo]);
        }
    }

    $printReq = Request::create('/api/v1/planning-scan/print-action', 'POST', [
        'wip_label_id' => (int) $label->id,
        'model_stage_id' => $modelStageId,
        'station_id' => (int) $check->id,
        'status' => 'success',
    ]);

    return $stationController->printAction($printReq);
}

function wip_journey_resolve_prior_label_code(WipLabel $label, WipLabelStageCheck $check): string
{
    $srcStageId = (int) ($check->source_model_stage_id ?? 0);
    $printingMasterId = (int) ($check->printing_master_id ?? 0);

    if ($srcStageId > 0 && $printingMasterId > 0) {
        $sourceMaps = ProductionPlanningTraceMap::query()
            ->where('production_planning_id', (int) $check->production_planning_id)
            ->where('model_stage_id', $srcStageId)
            ->orderBy('id')
            ->get();

        foreach (\App\Support\WipPrintStageCheckKeys::expectedPrintStations($srcStageId, $sourceMaps) as $station) {
            if ((int) ($station['printing_master_id'] ?? 0) !== $printingMasterId) {
                continue;
            }
            $printCheck = WipLabelStageCheck::query()
                ->where('wip_label_id', (int) $label->id)
                ->where('model_stage_id', $srcStageId)
                ->where('check_type', 'print')
                ->where('reference_key', $station['reference_key'])
                ->first();

            if ($printCheck) {
                $fromCustomer = DB::table('customer_labels')
                    ->where('station_id', (int) $printCheck->id)
                    ->value('customer_label');
                if (is_string($fromCustomer) && trim($fromCustomer) !== '') {
                    return trim($fromCustomer);
                }
                $fromCheck = trim((string) ($printCheck->actual_value ?? ''));
                if ($fromCheck !== '') {
                    return $fromCheck;
                }
            }
        }
    }

    return (string) $label->wip_code;
}

/**
 * Mirrors {@see \App\Http\Controllers\Api\StationValidationController::validatePartScanAgainstTraceMap}.
 *
 * @return array{passed: bool, reason: ?string}
 */
function wip_journey_validate_part_scan_against_trace_map(
    ProductionPlanningTraceMap $row,
    string $scannedPartCode
): array {
    if ($row->part_string_count !== null) {
        $expected = (int) $row->part_string_count;
        $actualLen = strlen($scannedPartCode);
        if ($actualLen !== $expected) {
            return [
                'passed' => false,
                'reason' => sprintf(
                    'The scanned part code must be exactly %d characters long; received %d.',
                    $expected,
                    $actualLen
                ),
            ];
        }
    }

    $definedSerialNo = trim((string) ($row->part_serial_no_logic ?? ''));
    if ($definedSerialNo !== '') {
        if (strpos($scannedPartCode, $definedSerialNo) === false) {
            return [
                'passed' => false,
                'reason' => sprintf(
                    'The scanned part code must contain the configured serial number %s.',
                    $definedSerialNo
                ),
            ];
        }
    }

    $serialStart = trim((string) ($row->part_serial_start ?? ''));
    $serialEnd = trim((string) ($row->part_serial_end ?? ''));
    if ($serialStart !== '' && $serialEnd !== '') {
        if (
            ! str_starts_with($scannedPartCode, $serialStart)
            || ! str_ends_with($scannedPartCode, $serialEnd)
        ) {
            return [
                'passed' => false,
                'reason' => sprintf(
                    'The scanned part code must start with "%s" and end with "%s".',
                    $serialStart,
                    $serialEnd
                ),
            ];
        }
    }

    return ['passed' => true, 'reason' => null];
}

/**
 * Mirrors {@see \App\Http\Controllers\Api\StationValidationController::ensureSerializedRmPartScanIsUnique}.
 */
function wip_journey_part_scan_is_unique_in_planning(
    int $productionPlanningId,
    int $wipLabelId,
    int $modelStageId,
    int $partId,
    string $scannedPartCode,
    ProductionPlanningTraceMap $traceMap
): array {
    if ((int) ($traceMap->part_is_serialize_rm ?? 0) !== 1) {
        return ['passed' => true, 'reason' => null];
    }

    // [Kiran-Designx | 2026-07-24] Serialize RM uniqueness is table-wide (not scoped to planning/stage)
    $duplicateExists = WipLabelStageCheck::query()
        ->where('check_type', 'part')
        ->where('part_id', $partId)
        ->where('actual_value', $scannedPartCode)
        ->whereIn('status', [
            WipLabelStageCheck::STATUS_PASSED,
            WipLabelStageCheck::STATUS_BYPASS,
        ])
        ->where('wip_label_id', '!=', $wipLabelId)
        ->exists();

    if ($duplicateExists) {
        return [
            'passed' => false,
            'reason' => 'Scanned part number should be unique',
        ];
    }

    return ['passed' => true, 'reason' => null];
}

/**
 * Full pre-flight for a part scan (trace-map rules + planning-wide RM uniqueness).
 *
 * @return array{passed: bool, reason: ?string}
 */
function wip_journey_validate_part_scan_for_test(
    ProductionPlanningTraceMap $traceMap,
    string $scannedPartCode,
    int $productionPlanningId,
    int $wipLabelId,
    int $modelStageId,
    int $partId
): array {
    $format = wip_journey_validate_part_scan_against_trace_map($traceMap, $scannedPartCode);
    if (! $format['passed']) {
        return $format;
    }

    return wip_journey_part_scan_is_unique_in_planning(
        $productionPlanningId,
        $wipLabelId,
        $modelStageId,
        $partId,
        $scannedPartCode,
        $traceMap
    );
}

/**
 * Build a part code that satisfies trace-map rules and is unique when part_is_serialize_rm = 1.
 */
function wip_journey_build_part_code(
    ?ProductionPlanningTraceMap $traceMap,
    int $productionPlanningId = 0,
    int $wipLabelId = 0,
    int $modelStageId = 0,
    int $partId = 0
): string {
    if (! $traceMap) {
        return 'PART-TEST-001';
    }

    $partId = $partId > 0
        ? $partId
        : (int) ($traceMap->part_id ?? 0);

    for ($attempt = 0; $attempt < 5000; $attempt++) {
        $candidate = wip_journey_assemble_part_code_candidate($traceMap, $attempt);
        $validation = wip_journey_validate_part_scan_for_test(
            $traceMap,
            $candidate,
            $productionPlanningId,
            $wipLabelId,
            $modelStageId,
            $partId
        );
        if ($validation['passed']) {
            return $candidate;
        }
    }

    throw new RuntimeException(
        'Could not build a unique valid part code for part_id ' . $partId
        . ' (trace_map_id ' . $traceMap->id . ')'
    );
}

/**
 * @internal
 */
function wip_journey_assemble_part_code_candidate(ProductionPlanningTraceMap $traceMap, int $sequence): string
{
    $start = trim((string) ($traceMap->part_serial_start ?? ''));
    $end = trim((string) ($traceMap->part_serial_end ?? ''));
    $logic = trim((string) ($traceMap->part_serial_no_logic ?? $traceMap->part_nomenclature_value ?? 'X'));

    $len = $traceMap->part_string_count !== null
        ? (int) $traceMap->part_string_count
        : null;

    // If configured serial logic itself already satisfies all active rules,
    // use it directly on first attempt (manual scans commonly use this exact value).
    if (
        $sequence === 0
        && $logic !== ''
        && ($len === null || strlen($logic) === $len)
        && ($start === '' || str_starts_with($logic, $start))
        && ($end === '' || str_ends_with($logic, $end))
    ) {
        return $logic;
    }

    if ($start !== '' && $end !== '') {
        $totalLen = $len ?? (strlen($start) + strlen($logic) + strlen($end));
        $middleLen = max(0, $totalLen - strlen($start) - strlen($end));
        $suffix = str_pad((string) $sequence, 4, '0', STR_PAD_LEFT);
        $middle = $logic;
        if ($middleLen > strlen($logic)) {
            $middle .= str_repeat('0', $middleLen - strlen($logic));
        }
        if (strlen($middle) > $middleLen) {
            $middle = substr($middle, 0, $middleLen);
        }
        if ($logic !== '' && $middleLen >= strlen($logic) && strpos($middle, $logic) === false) {
            $middle = substr($logic . str_repeat('0', $middleLen), 0, $middleLen);
        }
        if ($sequence > 0 && $middleLen > 0) {
            $tail = substr($suffix, -min(strlen($suffix), $middleLen));
            $middle = substr($middle, 0, max(0, $middleLen - strlen($tail))) . $tail;
            if ($logic !== '' && strpos($middle, $logic) === false) {
                $middle = substr($logic . $tail, 0, $middleLen);
            }
        }

        return substr($start . $middle . $end, 0, $totalLen);
    }

    $totalLen = $len ?? max(strlen($logic) + 4, 10);
    $suffix = str_pad((string) $sequence, max(1, $totalLen - strlen($logic)), '0', STR_PAD_LEFT);
    $code = substr($logic . $suffix, 0, $totalLen);

    return $code;
}

function wip_journey_mqtt_rule_name(StageValidationRule $rule): string
{
    $name = trim((string) ($rule->rule_name ?? ''));
    if ($name !== '') {
        return $name;
    }

    return trim((string) ($rule->parameter_key ?? 'rule'));
}
