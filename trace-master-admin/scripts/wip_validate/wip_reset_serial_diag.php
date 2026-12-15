<?php

require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Support\MaxSequenceSerialForModelAndPrinter;
use App\Support\ResetSerialPeriod;

$modelId = 12;
$printerId = 12;
$period = ResetSerialPeriod::periodStartAt('monthly')->format('Y-m-d H:i:s');

echo "max period (excl trashed): " . MaxSequenceSerialForModelAndPrinter::resolve($modelId, $printerId, false, false, 'monthly') . "\n";
echo "max period (incl trashed): " . MaxSequenceSerialForModelAndPrinter::resolve($modelId, $printerId, true, false, 'monthly') . "\n";

echo "\nMay customer_labels:\n";
foreach (DB::select(
    'SELECT id, customer_label, sequence_serial_number, created_at, deleted_at FROM customer_labels cl
     WHERE cl.production_model_id = ? AND cl.printing_master_id = ? AND cl.created_at >= ?',
    [$modelId, $printerId, $period]
) as $r) {
    echo json_encode($r) . "\n";
}
