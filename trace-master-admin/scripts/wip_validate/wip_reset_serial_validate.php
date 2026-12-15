<?php

/**
 * Inspect or smoke-test reset-serial SSNO resolution for an MQTT WIP trace map.
 *
 * Usage:
 *   php scripts/wip_validate/wip_reset_serial_validate.php <production_planning_id> [company_id] [line_code] [stage_code]
 *   php scripts/wip_validate/wip_reset_serial_validate.php <production_planning_id> [company_id] [line_code] [stage_code] --generate
 *
 * Example:
 *   php scripts/wip_validate/wip_reset_serial_validate.php 2 1 1 1
 *   php scripts/wip_validate/wip_reset_serial_validate.php 2 1 1 1 --generate
 */

use App\Models\ProductionPlanningTraceMap;
use App\Models\WipLabel;
use App\Services\WipLabelService;

require __DIR__ . '/../../vendor/autoload.php';

$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

require __DIR__ . '/wip_journey_helpers.php';

$doGenerate = in_array('--generate', $argv, true);
$positional = [];
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--generate') {
        continue;
    }
    $positional[] = $arg;
}

$planningId = (int) ($positional[0] ?? 0);
$companyId = (int) ($positional[1] ?? 1);
$lineCode = trim((string) ($positional[2] ?? '1'));
$stageCode = trim((string) ($positional[3] ?? '1'));

if ($planningId <= 0) {
    fwrite(STDERR, "Usage: php scripts/wip_validate/wip_reset_serial_validate.php <production_planning_id> [company_id] [line_code] [stage_code] [--generate]\n");
    exit(1);
}

try {
    $lineCodeCandidates = array_values(array_unique(array_filter([
        $lineCode,
        strtoupper($lineCode),
        strtolower($lineCode),
    ])));
    $stageCodeCandidates = array_values(array_unique(array_filter([
        $stageCode,
        strtoupper($stageCode),
        strtolower($stageCode),
    ])));
    $numericLineId = ctype_digit($lineCode) ? (int) $lineCode : null;
    $numericStageId = ctype_digit($stageCode) ? (int) $stageCode : null;
    $normalizedLineCode = strtolower($lineCode);
    $normalizedStageCode = strtolower($stageCode);

    $rows = ProductionPlanningTraceMap::query()
        ->where('company_id', $companyId)
        ->where('production_planning_id', $planningId)
        ->where('is_wip_stage', true)
        ->whereRaw('LOWER(COALESCE(stage_validation_type, "")) = ?', ['mqtt'])
        ->where(function ($q) use ($lineCodeCandidates, $normalizedLineCode, $numericLineId) {
            $q->whereIn('line_code', $lineCodeCandidates)
                ->orWhereRaw('LOWER(COALESCE(line_code, "")) = ?', [$normalizedLineCode]);
            if ($numericLineId !== null) {
                $q->orWhere('line_id', $numericLineId);
            }
        })
        ->where(function ($q) use ($stageCodeCandidates, $normalizedStageCode, $numericStageId) {
            $q->whereIn('stage_code', $stageCodeCandidates)
                ->orWhereRaw('LOWER(COALESCE(stage_code, "")) = ?', [$normalizedStageCode]);
            if ($numericStageId !== null) {
                $q->orWhere('stage_id', $numericStageId)
                    ->orWhere('model_stage_id', $numericStageId);
            }
        })
        ->orderBy('stage_sequence')
        ->orderBy('id')
        ->get();

    if ($rows->isEmpty()) {
        throw new RuntimeException(
            "No MQTT WIP trace map for planning {$planningId}, line {$lineCode}, stage {$stageCode}"
        );
    }

    $primary = $rows->first();
    $stageRows = $rows
        ->where('production_planning_id', $primary->production_planning_id)
        ->where('model_stage_id', $primary->model_stage_id)
        ->values();

    wip_journey_log('Reset serial validation', [
        'production_planning_id' => $planningId,
        'trace_map_id' => $primary->id,
        'printing_master_id' => $primary->printing_master_id,
        'printing_master_name' => $primary->name,
        'app_timezone' => config('app.timezone'),
    ]);

    wip_journey_log_serial_context('Expected next SSNO (production rules)', $primary);

    if (! $doGenerate) {
        wip_journey_log('Tip: pass --generate to create one MQTT WIP and verify stored sequence_serial_number');
        exit(0);
    }

    /** @var WipLabelService $wipService */
    $wipService = app(WipLabelService::class);
    $before = wip_journey_serial_context($primary);
    $gen = $wipService->generateSingleLabelForMqttStation($primary, $stageRows);
    $label = $gen['generated_records'][0] ?? null;
    if (! $label instanceof WipLabel) {
        throw new RuntimeException('WIP generation did not return a label');
    }

    $after = wip_journey_serial_context($primary);
    $stored = trim((string) ($label->sequence_serial_number ?? ''));
    $expectedNumeric = (int) $before['next_sequence_serial'];

    wip_journey_log('Generated WIP', [
        'wip_label_id' => $label->id,
        'wip_code' => $label->wip_code,
        'sequence_serial_number' => $stored,
        'expected_next_before_generate' => $expectedNumeric,
        'matches_expected' => $stored !== ''
            ? ((int) preg_replace('/\D/', '', $stored) === $expectedNumeric
                || (int) $stored === $expectedNumeric)
            : null,
    ]);
    wip_journey_log_serial_context('Serial context after generate', $primary);

    if ((int) $after['max_sequence_serial_in_period'] < $expectedNumeric && $stored === '') {
        wip_journey_log('WARNING: label has no sequence_serial_number; terminal serial may be disabled in nomenclature');
    }
} catch (Throwable $e) {
    echo 'ERROR: ' . $e->getMessage() . PHP_EOL;
    exit(1);
}
