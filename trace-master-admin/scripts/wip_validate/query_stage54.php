<?php
require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
echo "Rules:\n" . json_encode(\App\Models\StageValidationRule::where('model_stage_id', 54)->get()->toArray(), JSON_PRETTY_PRINT);
echo "\nChecks:\n" . json_encode(DB::table('wip_label_stage_checks')->where('wip_label_id', 20)->where('model_stage_id', 54)->get()->toArray(), JSON_PRETTY_PRINT);
