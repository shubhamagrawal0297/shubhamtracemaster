<?php

require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$wipNull = (int) DB::table('wip_labels')->whereNull('production_model_id')->count();
$customerNull = (int) DB::table('customer_labels')->whereNull('production_model_id')->count();
$wipMismatch = (int) DB::table('wip_labels as wl')
    ->join('production_plannings as pp', 'pp.id', '=', 'wl.production_planning_id')
    ->whereNotNull('wl.production_model_id')
    ->whereColumn('wl.production_model_id', '!=', 'pp.production_model_id')
    ->count();
$customerMismatch = (int) DB::table('customer_labels as cl')
    ->join('production_plannings as pp', 'pp.id', '=', 'cl.production_planning_id')
    ->whereNotNull('cl.production_model_id')
    ->whereColumn('cl.production_model_id', '!=', 'pp.production_model_id')
    ->count();

echo json_encode([
    'wip_null_production_model_id' => $wipNull,
    'customer_null_production_model_id' => $customerNull,
    'wip_mismatch_with_planning' => $wipMismatch,
    'customer_mismatch_with_planning' => $customerMismatch,
], JSON_PRETTY_PRINT) . PHP_EOL;
