<?php

namespace App\Support;

use App\Models\ModelStagePrintConfig;
use App\Models\ProductionPlanningTraceMap;
use App\Models\WipLabelStageCheck;
use Illuminate\Support\Collection;

/**
 * Resolve "reuse prior stage label" print configuration for trace maps and runtime checks.
 */
class PrintStageReuseSupport
{
    public static function isReusePrintKind(?string $printKind): bool
    {
        return $printKind === ModelStagePrintConfig::PRINT_KIND_PREVIOUS_STAGE_LABEL;
    }

    /**
     * @param  object|array<string, mixed>  $row
     */
    public static function printKindFromRow(object|array $row): string
    {
        $raw = is_array($row) ? ($row['print_kind'] ?? null) : ($row->print_kind ?? null);

        return $raw !== null && $raw !== ''
            ? (string) $raw
            : ModelStagePrintConfig::PRINT_KIND_NEW_LABEL;
    }

    /**
     * @param  object|array<string, mixed>  $row
     */
    public static function isReuseTraceRow(object|array $row): bool
    {
        return self::isReusePrintKind(self::printKindFromRow($row));
    }

    /**
     * @param  object|array<string, mixed>  $row
     */
    public static function sourceModelStageIdFromRow(object|array $row): int
    {
        $raw = is_array($row)
            ? ($row['source_model_stage_id'] ?? 0)
            : ($row->source_model_stage_id ?? 0);

        return (int) $raw;
    }

    /**
     * @param  object|array<string, mixed>  $row
     */
    public static function sourcePrintingMasterIdFromRow(object|array $row): int
    {
        $raw = is_array($row)
            ? ($row['source_printing_master_id'] ?? 0)
            : ($row->source_printing_master_id ?? 0);

        return (int) $raw;
    }

    /**
     * Printing master used for labels, MQTT payload, and station checklist display.
     *
     * @param  object|array<string, mixed>  $row
     */
    public static function effectivePrintingMasterIdFromRow(object|array $row): int
    {
        if (self::isReuseTraceRow($row)) {
            $srcPm = self::sourcePrintingMasterIdFromRow($row);
            if ($srcPm > 0) {
                return $srcPm;
            }
        }

        $raw = is_array($row) ? ($row['printing_master_id'] ?? 0) : ($row->printing_master_id ?? 0);

        return (int) $raw;
    }

    /**
     * @return array<string, mixed>
     */
    public static function snapshotFieldsFromPrintConfig(?ModelStagePrintConfig $pc): array
    {
        if (! $pc) {
            return [
                'print_kind' => ModelStagePrintConfig::PRINT_KIND_NEW_LABEL,
                'printing_master_id' => null,
                'source_model_stage_id' => null,
                'source_printing_master_id' => null,
                'serial_start_number' => null,
            ];
        }

        $printKind = $pc->print_kind ?? ModelStagePrintConfig::PRINT_KIND_NEW_LABEL;
        $isReuse = $pc->isReusePreviousStageLabel();
        $effectivePmId = $isReuse
            ? (int) ($pc->source_printing_master_id ?? 0)
            : (int) ($pc->printing_master_id ?? 0);

        return [
            'print_kind' => $printKind,
            'printing_master_id' => $effectivePmId > 0 ? $effectivePmId : null,
            'source_model_stage_id' => $isReuse ? (int) ($pc->source_model_stage_id ?? 0) : null,
            'source_printing_master_id' => $isReuse ? (int) ($pc->source_printing_master_id ?? 0) : null,
            'serial_start_number' => $isReuse
                ? null
                : ($pc->serial_start_number !== null && $pc->serial_start_number !== ''
                    ? (string) $pc->serial_start_number
                    : null),
        ];
    }

    public static function parsePrintConfigIdFromReferenceKey(?string $referenceKey): int
    {
        if (preg_match('/^print:\d+:(\d+)$/', trim((string) $referenceKey), $m)) {
            return (int) $m[1];
        }

        return 0;
    }

    /**
     * @param  Collection<int, ProductionPlanningTraceMap>  $traceMaps
     * @return array{print_kind: string, source_model_stage_id: int, source_printing_master_id: int}|null
     */
    public static function reuseTargetsForPrintStation(
        WipLabelStageCheck $printStationCheck,
        Collection $traceMaps
    ): ?array {
        $context = self::resolvePrintConfigContext($printStationCheck, $traceMaps);
        if ($context === null || ! self::isReusePrintKind($context['print_kind'] ?? null)) {
            return null;
        }

        $srcStage = (int) ($context['source_model_stage_id'] ?? 0);
        $srcPm = (int) ($context['source_printing_master_id'] ?? 0);
        if ($srcStage <= 0 || $srcPm <= 0) {
            throw new \Exception('Reuse print configuration is missing source stage or printing type.', 422);
        }

        return [
            'print_kind' => ModelStagePrintConfig::PRINT_KIND_PREVIOUS_STAGE_LABEL,
            'source_model_stage_id' => $srcStage,
            'source_printing_master_id' => $srcPm,
        ];
    }

    /**
     * @param  Collection<int, ProductionPlanningTraceMap>  $traceMaps
     * @return array{print_kind: string, source_model_stage_id: ?int, source_printing_master_id: ?int, printing_master_id: ?int}|null
     */
    public static function resolvePrintConfigContext(
        WipLabelStageCheck $printStationCheck,
        Collection $traceMaps
    ): ?array {
        $pcId = self::parsePrintConfigIdFromReferenceKey($printStationCheck->reference_key);
        if ($pcId > 0) {
            $traceRow = $traceMaps->first(
                static fn ($r) => (int) ($r->model_stage_print_config_id ?? 0) === $pcId
            );
            if ($traceRow) {
                return [
                    'print_kind' => self::printKindFromRow($traceRow),
                    'source_model_stage_id' => self::sourceModelStageIdFromRow($traceRow) ?: null,
                    'source_printing_master_id' => self::sourcePrintingMasterIdFromRow($traceRow) ?: null,
                    'printing_master_id' => self::effectivePrintingMasterIdFromRow($traceRow) ?: null,
                ];
            }

            $pc = ModelStagePrintConfig::query()->find($pcId);
            if ($pc) {
                $snap = self::snapshotFieldsFromPrintConfig($pc);

                return [
                    'print_kind' => $snap['print_kind'],
                    'source_model_stage_id' => $snap['source_model_stage_id'],
                    'source_printing_master_id' => $snap['source_printing_master_id'],
                    'printing_master_id' => $snap['printing_master_id'],
                ];
            }
        }

        $pmFromCheck = (int) ($printStationCheck->printing_master_id ?? 0);
        if ($pmFromCheck > 0) {
            $traceRow = $traceMaps->first(
                static fn ($r) => self::effectivePrintingMasterIdFromRow($r) === $pmFromCheck
            );
            if ($traceRow) {
                return [
                    'print_kind' => self::printKindFromRow($traceRow),
                    'source_model_stage_id' => self::sourceModelStageIdFromRow($traceRow) ?: null,
                    'source_printing_master_id' => self::sourcePrintingMasterIdFromRow($traceRow) ?: null,
                    'printing_master_id' => self::effectivePrintingMasterIdFromRow($traceRow) ?: null,
                ];
            }
        }

        return null;
    }

    /**
     * @param  Collection<int, ProductionPlanningTraceMap>  $sourceTraceMaps
     */
    public static function resolveSourcePrintCheck(
        int $wipLabelId,
        int $sourceModelStageId,
        int $sourcePrintingMasterId,
        Collection $sourceTraceMaps
    ): ?WipLabelStageCheck {
        $printRef = null;
        foreach (WipPrintStageCheckKeys::expectedPrintStations($sourceModelStageId, $sourceTraceMaps) as $station) {
            if ((int) ($station['printing_master_id'] ?? 0) === $sourcePrintingMasterId) {
                $printRef = $station['reference_key'];
                break;
            }
        }

        if ($printRef === null) {
            return null;
        }

        return WipLabelStageCheck::query()
            ->where('wip_label_id', $wipLabelId)
            ->where('model_stage_id', $sourceModelStageId)
            ->where('check_type', 'print')
            ->where('reference_key', $printRef)
            ->first();
    }
}
