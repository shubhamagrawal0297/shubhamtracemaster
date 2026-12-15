<?php
require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$maps = DB::table('production_planning_trace_maps')->whereIn('id', [33, 34, 35])->get();
echo json_encode($maps, JSON_PRETTY_PRINT);
