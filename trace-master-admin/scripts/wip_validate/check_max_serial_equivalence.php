<?php

require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Support\MaxSequenceSerialForModelAndPrinter;
use Illuminate\Support\Facades\DB;

$pair = DB::selectOne(
    'SELECT cl.production_model_id AS model_id, cl.printing_master_id AS printer_id
     FROM customer_labels cl
     WHERE cl.production_model_id IS NOT NULL
       AND cl.printing_master_id IS NOT NULL
     LIMIT 1'
);

if (! $pair) {
    echo "No customer_labels sample found; skipping equivalence check.\n";
    exit(0);
}

$modelId = (int) $pair->model_id;
$printerId = (int) $pair->printer_id;

$newMax = MaxSequenceSerialForModelAndPrinter::resolve($modelId, $printerId, true, false, null);

$legacyCustomer = (int) (DB::selectOne(
    'SELECT COALESCE(MAX(CAST(cl.sequence_serial_number AS UNSIGNED)), 0) AS max_serial
     FROM customer_labels cl
     INNER JOIN production_plannings pp ON pp.id = cl.production_planning_id
     WHERE pp.production_model_id = ?
       AND cl.printing_master_id = ?
       AND cl.sequence_serial_number IS NOT NULL',
    [$modelId, $printerId]
)->max_serial ?? 0);

$legacyWip = (int) (DB::selectOne(
    'SELECT COALESCE(MAX(CAST(wl.sequence_serial_number AS UNSIGNED)), 0) AS max_serial
     FROM wip_labels wl
     INNER JOIN production_plannings pp ON pp.id = wl.production_planning_id
     INNER JOIN production_planning_trace_maps pptm
       ON pptm.production_planning_id = wl.production_planning_id
      AND pptm.model_stage_id = wl.model_stage_id
      AND pptm.production_model_id = ?
      AND pptm.printing_master_id = ?
      AND (pptm.deleted = 0 OR pptm.deleted IS NULL)
     WHERE pp.production_model_id = ?
       AND wl.sequence_serial_number IS NOT NULL',
    [$modelId, $printerId, $modelId]
)->max_serial ?? 0);

$legacyMax = max($legacyCustomer, $legacyWip);

echo json_encode([
    'production_model_id' => $modelId,
    'printing_master_id' => $printerId,
    'new_max' => $newMax,
    'legacy_max' => $legacyMax,
    'equivalent' => $newMax === $legacyMax,
], JSON_PRETTY_PRINT) . PHP_EOL;

exit($newMax === $legacyMax ? 0 : 1);
