<?php

// [Kiran-Designx | 2026-09-24] Allow per-deploy frontend origin via CORS_ALLOWED_ORIGIN; keep local Vite defaults
$productionOrigin = trim((string) env('CORS_ALLOWED_ORIGIN', ''));
$allowedOrigins = [
    'http://localhost:5173',
    'http://localhost:5174',
    'http://127.0.0.1:5173',
    'http://127.0.0.1:5174',
];
if ($productionOrigin !== '') {
    $allowedOrigins[] = $productionOrigin;
}

return [
    'paths' => ['api/*', 'sanctum/csrf-cookie'],

    'allowed_methods' => ['*'],

    'allowed_origins' => array_values(array_unique($allowedOrigins)),

    'allowed_origins_patterns' => [
        '/^http:\/\/localhost(?::\d+)?$/',
        '/^http:\/\/127\.0\.0\.1(?::\d+)?$/',
    ],

    'allowed_headers' => ['*'],

    'exposed_headers' => [],

    'max_age' => 0,

    'supports_credentials' => false,
];
