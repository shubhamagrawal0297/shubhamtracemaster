<?php

namespace App\Support;

use App\Models\ModelStagePrintConfig;

/**
 * Derive print-station checklist reference keys from {@see ProductionPlanningTraceMap} rows:
 * {@see model_stage_print_config_id} + {@see printing_master_id} (no JSON snapshot).
 */
class WipPrintStageCheckKeys
{
    /**
     * @param  iterable<int, object|array<string, mixed>>  $traceMapRows
     * @return list<array{
     *     reference_key: string,
     *     printing_master_id: int|null,
     *     print_kind: string,
     *     source_model_stage_id: int|null,
     *     source_printing_master_id: int|null
     * }>
     */
    public static function expectedPrintStations(int $modelStageId, iterable $traceMapRows): array
    {
        $configsByPcId = [];
        foreach ($traceMapRows as $row) {
            $pcId = (int) (is_array($row)
                ? ($row['model_stage_print_config_id'] ?? 0)
                : ($row->model_stage_print_config_id ?? 0));
            if ($pcId <= 0) {
                continue;
            }
            $pmId = PrintStageReuseSupport::effectivePrintingMasterIdFromRow($row);
            $pmId = $pmId > 0 ? $pmId : null;
            if (! isset($configsByPcId[$pcId])) {
                $configsByPcId[$pcId] = [
                    'id' => $pcId,
                    'printing_master_id' => $pmId,
                    'print_kind' => PrintStageReuseSupport::printKindFromRow($row),
                    'source_model_stage_id' => PrintStageReuseSupport::isReuseTraceRow($row)
                        ? (PrintStageReuseSupport::sourceModelStageIdFromRow($row) ?: null)
                        : null,
                    'source_printing_master_id' => PrintStageReuseSupport::isReuseTraceRow($row)
                        ? (PrintStageReuseSupport::sourcePrintingMasterIdFromRow($row) ?: null)
                        : null,
                ];
            }
        }

        ksort($configsByPcId);
        $configs = array_values($configsByPcId);

        if ($configs === []) {
            return [];
        }
        if (count($configs) === 1) {
            $cfg = $configs[0];
            if (! is_array($cfg)) {
                return [];
            }
            $pmId = isset($cfg['printing_master_id']) && $cfg['printing_master_id'] !== null && $cfg['printing_master_id'] !== ''
                ? (int) $cfg['printing_master_id']
                : null;

            return [
                self::stationDescriptor(
                    $modelStageId,
                    'print:' . $modelStageId,
                    $pmId,
                    (string) ($cfg['print_kind'] ?? ModelStagePrintConfig::PRINT_KIND_NEW_LABEL),
                    $cfg['source_model_stage_id'] ?? null,
                    $cfg['source_printing_master_id'] ?? null
                ),
            ];
        }

        $out = [];
        foreach ($configs as $idx => $cfg) {
            if (! is_array($cfg)) {
                continue;
            }
            $pcId = (int) ($cfg['id'] ?? 0);
            $suffix = $pcId > 0 ? $pcId : $idx;
            $pmId = isset($cfg['printing_master_id']) && $cfg['printing_master_id'] !== null && $cfg['printing_master_id'] !== ''
                ? (int) $cfg['printing_master_id']
                : null;
            $out[] = self::stationDescriptor(
                $modelStageId,
                'print:' . $modelStageId . ':' . $suffix,
                $pmId,
                (string) ($cfg['print_kind'] ?? ModelStagePrintConfig::PRINT_KIND_NEW_LABEL),
                $cfg['source_model_stage_id'] ?? null,
                $cfg['source_printing_master_id'] ?? null
            );
        }

        return $out;
    }

    /**
     * @return array{
     *     reference_key: string,
     *     printing_master_id: int|null,
     *     print_kind: string,
     *     source_model_stage_id: int|null,
     *     source_printing_master_id: int|null
     * }
     */
    private static function stationDescriptor(
        int $modelStageId,
        string $referenceKey,
        ?int $printingMasterId,
        string $printKind,
        ?int $sourceModelStageId,
        ?int $sourcePrintingMasterId
    ): array {
        return [
            'reference_key' => $referenceKey,
            'printing_master_id' => $printingMasterId,
            'print_kind' => $printKind,
            'source_model_stage_id' => $sourceModelStageId,
            'source_printing_master_id' => $sourcePrintingMasterId,
        ];
    }

    /**
     * @param  iterable<int, object|array<string, mixed>>  $traceMapRows
     * @return list<string>
     */
    public static function expectedPrintReferenceKeys(int $modelStageId, iterable $traceMapRows): array
    {
        return array_values(array_map(
            static fn (array $x) => $x['reference_key'],
            self::expectedPrintStations($modelStageId, $traceMapRows)
        ));
    }

    /**
     * @return array{base_numeric: int, padding_width: int}
     */
    public static function parseSerialStartSpec(object|array $traceMap): array
    {
        $raw = is_array($traceMap)
            ? ($traceMap['serial_start_number'] ?? null)
            : ($traceMap->serial_start_number ?? null);
        if ($raw === null || $raw === '') {
            return ['base_numeric' => 0, 'padding_width' => 0];
        }

        $s = trim((string) $raw);
        if ($s === '') {
            return ['base_numeric' => 0, 'padding_width' => 0];
        }

        if (preg_match('/^\d+$/', $s)) {
            return [
                'base_numeric' => (int) $s,
                'padding_width' => strlen($s),
            ];
        }

        $digits = preg_replace('/\D/', '', $s) ?? '';

        return [
            'base_numeric' => $digits !== '' ? (int) $digits : 0,
            'padding_width' => max(strlen($s), strlen((string) ((int) $digits))),
        ];
    }

    public static function serialStartFromPrintConfigsForTrace(object|array $traceMap): int
    {
        return self::parseSerialStartSpec($traceMap)['base_numeric'];
    }

    /**
     * Padded decimal serial segment for nomenclature (SSNO). When width is exceeded (e.g. 9999 + 1),
     * the string grows without truncation.
     */
    public static function formatSerialWithPadding(int $baseNumeric, int $paddingWidth, int $offset): string
    {
        $value = $baseNumeric + $offset;
        if ($paddingWidth <= 0) {
            return (string) $value;
        }

        return str_pad((string) $value, $paddingWidth, '0', STR_PAD_LEFT);
    }
}
