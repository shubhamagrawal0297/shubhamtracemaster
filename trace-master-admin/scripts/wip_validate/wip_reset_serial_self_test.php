<?php

/**
 * Self-test monthly reset serial for planning 3 (or argv planning id).
 * Usage: php scripts/wip_validate/wip_reset_serial_self_test.php [planning_id]
 */

use App\Models\ProductionPlanningTraceMap;
use App\Models\WipLabel;
use App\Services\WipLabelService;
use App\Support\MaxSequenceSerialForModelAndPrinter;
use App\Support\ResetSerialPeriod;
use Illuminate\Support\Facades\DB;

require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
require __DIR__ . '/wip_journey_helpers.php';

$planningId = (int) ($argv[1] ?? 3);
$failed = 0;

function assert_true(bool $cond, string $msg): void
{
    global $failed;
    if ($cond) {
        wip_journey_log('PASS', ['check' => $msg]);
        return;
    }
    $failed++;
    wip_journey_log('FAIL', ['check' => $msg]);
}

wip_journey_log('=== Reset serial self-test ===', [
    'planning_id' => $planningId,
    'timezone' => config('app.timezone'),
    'now' => now()->toDateTimeString(),
]);

$primary = ProductionPlanningTraceMap::query()
    ->where('production_planning_id', $planningId)
    ->where('is_wip_stage', true)
    ->orderBy('stage_sequence')
    ->orderBy('id')
    ->first();

if (! $primary) {
    fwrite(STDERR, "No WIP trace map for planning {$planningId}\n");
    exit(1);
}

$modelId = (int) $primary->production_model_id;
$printerId = (int) $primary->printing_master_id;
$resetSerial = (string) ($primary->reset_serial ?? '');

wip_journey_log('Trace map', [
    'trace_map_id' => $primary->id,
    'production_model_id' => $modelId,
    'printing_master_id' => $printerId,
    'reset_serial' => $resetSerial,
    'serial_start_number' => $primary->serial_start_number,
]);

assert_true(
    ResetSerialPeriod::normalize($resetSerial) === 'monthly',
    'reset_serial on trace map is monthly (required for this test)'
);

$periodStart = ResetSerialPeriod::periodStartAt($resetSerial);
assert_true($periodStart !== null, 'period_start is set for monthly');

$maxAll = MaxSequenceSerialForModelAndPrinter::resolve($modelId, $printerId, true, false, 'none');
$maxPeriod = MaxSequenceSerialForModelAndPrinter::resolve($modelId, $printerId, true, false, $resetSerial);

wip_journey_log('Max serial comparison', [
    'max_all_time' => $maxAll,
    'max_in_current_period' => $maxPeriod,
    'period_start' => $periodStart->format('Y-m-d H:i:s'),
]);

$mayWipCount = DB::table('wip_labels as wl')
    ->join('production_planning_trace_maps as pptm', function ($j) use ($modelId, $printerId) {
        $j->on('pptm.production_planning_id', '=', 'wl.production_planning_id')
            ->on('pptm.model_stage_id', '=', 'wl.model_stage_id')
            ->where('pptm.production_model_id', $modelId)
            ->where('pptm.printing_master_id', $printerId);
    })
    ->where('wl.production_model_id', $modelId)
    ->where('wl.created_at', '>=', $periodStart)
    ->whereNull('wl.deleted_at')
    ->count();

wip_journey_log('WIP labels in current period (model+printer scope)', ['count' => $mayWipCount]);

$ctx = wip_journey_serial_context($primary);
$expectedNext = (int) $ctx['next_sequence_serial'];
$expectedStored = str_pad((string) $expectedNext, max(3, strlen((string) ($primary->serial_start_number ?? '1'))), '0', STR_PAD_LEFT);

if ($maxPeriod > 0) {
    wip_journey_log('NOTE', [
        'msg' => 'Current month already has labels — next serial continues in-period (not a fresh reset).',
        'hint' => 'Run: php scripts/wip_validate/wip_reset_serial_clear_current_period.php ' . $modelId . ' ' . $printerId,
    ]);
}

if ($maxPeriod === 0 && $maxAll > 0) {
    assert_true(true, 'period max is 0 while all-time max > 0 — monthly window excludes older labels');
} elseif ($maxPeriod === 0 && $maxAll === 0) {
    wip_journey_log('NOTE', ['msg' => 'No prior labels; first serial in period']);
}

$stageRows = ProductionPlanningTraceMap::query()
    ->where('production_planning_id', $planningId)
    ->where('model_stage_id', $primary->model_stage_id)
    ->orderBy('stage_sequence')
    ->orderBy('id')
    ->get();

/** @var WipLabelService $wipService */
$wipService = app(WipLabelService::class);
$gen = $wipService->generateSingleLabelForMqttStation($primary, $stageRows);
$label = $gen['generated_records'][0] ?? null;

assert_true($label instanceof WipLabel, 'WIP label generated');

$stored = trim((string) ($label->sequence_serial_number ?? ''));
$storedNumeric = (int) preg_replace('/\D/', '', $stored);

wip_journey_log('Generated label', [
    'wip_label_id' => $label->id,
    'wip_code' => $label->wip_code,
    'sequence_serial_number' => $stored,
    'expected_next' => $expectedNext,
    'expected_padded_like' => $expectedStored,
]);

assert_true($stored !== '', 'sequence_serial_number is stored');
assert_true(
    $storedNumeric === $expectedNext,
    "stored SSNO numeric ({$storedNumeric}) equals expected next ({$expectedNext})"
);

if ($maxPeriod === 0) {
    assert_true(
        $storedNumeric === (int) ($ctx['base_serial_start'] > 0 ? $ctx['base_serial_start'] : 1),
        'with empty current period, serial equals serial_start_number base'
    );
}

$maxAfter = MaxSequenceSerialForModelAndPrinter::resolve($modelId, $printerId, true, false, $resetSerial);
assert_true(
    $maxAfter === $storedNumeric,
    "after generate, period max ({$maxAfter}) equals stored serial ({$storedNumeric})"
);

wip_journey_log('=== Summary ===', [
    'failed' => $failed,
    'result' => $failed === 0 ? 'ALL PASSED' : 'SOME FAILED',
]);

exit($failed === 0 ? 0 : 1);
