<?php

/**
 * Move labels in the current monthly period to April (test only).
 * Scope: production_model_id + printing_master_id (same as reset-serial max query).
 *
 * Usage: php scripts/wip_validate/wip_reset_serial_clear_current_period.php <model_id> <printing_master_id>
 */

require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
require __DIR__ . '/wip_journey_helpers.php';

$modelId = (int) ($argv[1] ?? 12);
$printerId = (int) ($argv[2] ?? 12);
$periodStart = \App\Support\ResetSerialPeriod::periodStartAt('monthly');
if ($periodStart === null) {
    exit("monthly period required\n");
}

$wipMonthExpr = "
    TIMESTAMP(
        CONCAT(
            YEAR(wl.created_at), '-04-',
            LPAD(LEAST(DAY(wl.created_at), DAY(LAST_DAY(CONCAT(YEAR(wl.created_at), '-04-01')))), 2, '0'),
            ' ',
            TIME(wl.created_at)
        )
    )
";

$customerMonthExpr = "
    TIMESTAMP(
        CONCAT(
            YEAR(cl.created_at), '-04-',
            LPAD(LEAST(DAY(cl.created_at), DAY(LAST_DAY(CONCAT(YEAR(cl.created_at), '-04-01')))), 2, '0'),
            ' ',
            TIME(cl.created_at)
        )
    )
";

$wip = DB::update(
    "UPDATE wip_labels wl
     INNER JOIN production_planning_trace_maps pptm
       ON pptm.production_planning_id = wl.production_planning_id
      AND pptm.model_stage_id = wl.model_stage_id
      AND pptm.production_model_id = ?
      AND pptm.printing_master_id = ?
     SET wl.created_at = {$wipMonthExpr}, wl.updated_at = {$wipMonthExpr}
     WHERE wl.production_model_id = ?
       AND wl.created_at >= ?
       AND wl.deleted_at IS NULL",
    [$modelId, $printerId, $modelId, $periodStart->format('Y-m-d H:i:s')]
);

$customer = DB::update(
    "UPDATE customer_labels cl
     SET cl.created_at = {$customerMonthExpr}, cl.updated_at = {$customerMonthExpr}
     WHERE cl.production_model_id = ?
       AND cl.printing_master_id = ?
       AND cl.created_at >= ?
       AND cl.deleted_at IS NULL",
    [$modelId, $printerId, $periodStart->format('Y-m-d H:i:s')]
);

wip_journey_log('Moved current-period labels to April', [
    'production_model_id' => $modelId,
    'printing_master_id' => $printerId,
    'period_start' => $periodStart->format('Y-m-d H:i:s'),
    'wip_labels_updated' => $wip,
    'customer_labels_updated' => $customer,
]);
