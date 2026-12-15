<?php

return [
    'zebra' => [
        // Set false in environments without printer integration.
        'enabled' => (bool) env('ZEBRA_PRINT_ENABLED', true),

        // Example placeholder host for Zebra print server.
        // Replace with your real server host.
        'host' => env('ZEBRA_PRINT_SERVER_HOST', 'http://10.73.41.129:8080'),
        'endpoint' => env('ZEBRA_PRINT_SERVER_ENDPOINT', '/api/print'),

        // Optional bearer token/API key.
        'api_key' => env('ZEBRA_PRINT_API_KEY', ''),

        // Printer/template defaults.
        'printer_name' => env('ZEBRA_PRINTER_NAME', 'ZEBRA_ZT411_LINE_1'),
        'template_name' => env('ZEBRA_TEMPLATE_NAME', 'WIP_QR_TEMPLATE'),
        'default_copies' => (int) env('ZEBRA_PRINT_COPIES', 1),

        // HTTP behavior.
        'timeout_seconds' => (int) env('ZEBRA_PRINT_TIMEOUT', 8),
        'retries' => (int) env('ZEBRA_PRINT_RETRIES', 1),
        'retry_delay_ms' => (int) env('ZEBRA_PRINT_RETRY_DELAY_MS', 250),
    ],
];

