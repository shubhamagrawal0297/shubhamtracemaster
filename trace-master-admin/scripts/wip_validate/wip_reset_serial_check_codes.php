<?php

require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$rows = DB::table('wip_labels')
    ->where('production_planning_id', 3)
    ->whereNull('deleted_at')
    ->orderBy('id')
    ->get(['id', 'wip_code', 'sequence_serial_number', 'created_at']);

foreach ($rows as $r) {
    echo "id={$r->id} ssno={$r->sequence_serial_number} code={$r->wip_code} at={$r->created_at}\n";
}
