<?php

require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$modelId = (int) ($argv[1] ?? 12);
$printerId = (int) ($argv[2] ?? 12);
$period = \App\Support\ResetSerialPeriod::periodStartAt('monthly')?->format('Y-m-d H:i:s');

echo "timezone=" . config('app.timezone') . " period_start={$period}\n\n";

$rows = DB::select(
    'SELECT wl.id, wl.production_planning_id, wl.sequence_serial_number, wl.created_at
     FROM wip_labels wl
     INNER JOIN production_planning_trace_maps pptm
       ON pptm.production_planning_id = wl.production_planning_id
      AND pptm.model_stage_id = wl.model_stage_id
      AND pptm.production_model_id = ?
      AND pptm.printing_master_id = ?
     WHERE wl.production_model_id = ?
       AND wl.deleted_at IS NULL
     ORDER BY wl.id DESC
     LIMIT 20',
    [$modelId, $printerId, $modelId]
);

foreach ($rows as $r) {
    $inPeriod = $r->created_at >= $period ? 'CURRENT_PERIOD' : 'older';
    echo "{$inPeriod} id={$r->id} planning={$r->production_planning_id} ssno={$r->sequence_serial_number} at={$r->created_at}\n";
}
