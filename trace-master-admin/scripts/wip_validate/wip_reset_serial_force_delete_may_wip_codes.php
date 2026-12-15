<?php

/**
 * TEST ONLY: hard-delete wip_labels whose wip_code contains May segment (105) for planning 3.
 */

require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$count = DB::delete(
    "DELETE FROM wip_labels WHERE production_planning_id = 3 AND wip_code LIKE '%1052026%'"
);

echo "Hard-deleted {$count} wip_labels (May-pattern wip_code)\n";
