<?php

/**
 * Test helper: move all wip/customer labels for a planning to April (month 4), keep day+time.
 * Usage: php scripts/wip_validate/wip_reset_serial_backdate_to_april.php <planning_id>
 */

require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
require __DIR__ . '/wip_journey_helpers.php';

$planningId = (int) ($argv[1] ?? 3);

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
    "UPDATE wip_labels wl SET wl.created_at = {$wipMonthExpr}, wl.updated_at = {$wipMonthExpr}
     WHERE wl.production_planning_id = ? AND wl.deleted_at IS NULL",
    [$planningId]
);

$customer = DB::update(
    "UPDATE customer_labels cl SET cl.created_at = {$customerMonthExpr}, cl.updated_at = {$customerMonthExpr}
     WHERE cl.production_planning_id = ? AND cl.deleted_at IS NULL",
    [$planningId]
);

wip_journey_log('Backdated labels to April (month 4)', [
    'planning_id' => $planningId,
    'wip_labels_updated' => $wip,
    'customer_labels_updated' => $customer,
]);
