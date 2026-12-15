<?php

require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\WipLabel;

$deleted = WipLabel::query()
    ->where('production_planning_id', 3)
    ->where('wip_code', 'like', '%1052026%')
    ->delete();

echo "Soft-deleted {$deleted} wip_labels with May (05) segment in wip_code\n";
