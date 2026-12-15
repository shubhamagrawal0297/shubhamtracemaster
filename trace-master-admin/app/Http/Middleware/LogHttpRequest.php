<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;

class LogHttpRequest
{
    private const REDACTED_KEYS = [
        'password',
        'password_confirmation',
        'current_password',
        'new_password',
        'token',
        'access_token',
        'refresh_token',
        'authorization',
        'api_token',
        'secret',
    ];

    /** @var array<string, string> */
    private const SCAN_PATH_TAGS = [
        'planning-scan/part-scan' => 'part_scan',
        'planning-scan/prior-label-scan' => 'prior_label_scan',
        'planning-scan/mqtt-print' => 'mqtt_print',
        'planning-scan/mqtt-validation' => 'mqtt_validate',
        'planning-scan/send-mqtt-rules' => 'mqtt_validate',
        'planning-scan/wip-scan' => 'wip_scan',
        'planning-scan/wip-generate' => 'wip_generate',
        'planning-scan/print-action' => 'mqtt_print',
        'planning-scan/station-checks' => 'scan_page',
        'planning-scan/context' => 'scan_page',
        'planning-scan/wip-labels' => 'scan_page',
        'planning-scan/manual-unload' => 'scan_page',
        'planning-scan/sse' => 'scan_page_sse',
        'mqtt-wip-station/generate' => 'wip_generate',
    ];

    private static ?string $logDate = null;

    private static ?LoggerInterface $logger = null;

    public function handle(Request $request, Closure $next): Response
    {
        if (! config('logging.log_http_requests', false)) {
            return $next($request);
        }

        if ($request->method() !== 'POST') {
            return $next($request);
        }

        $startedAt = microtime(true);

        /** @var Response $response */
        $response = $next($request);

        try {
            $this->writeLog($request, $response, $startedAt);
        } catch (\Throwable) {
            // Never break API responses because logging failed.
        }

        return $response;
    }

    private function writeLog(Request $request, Response $response, float $startedAt): void
    {
        $path = '/'.ltrim($request->path(), '/');
        $category = $this->resolveCategory($path);

        $payload = [
            'category' => $category,
            'method' => $request->method(),
            'path' => $path,
            'full_url' => $request->fullUrl(),
            'status' => $response->getStatusCode(),
            'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
            'ip' => $request->ip(),
            'user_id' => $request->user()?->id,
            'query' => $this->sanitizeArray($request->query()),
            'body' => $this->sanitizeArray($request->all()),
        ];

        $this->dailyLogger()->info($this->formatLine($payload));
    }

    private function resolveCategory(string $path): string
    {
        $normalized = strtolower($path);

        foreach (self::SCAN_PATH_TAGS as $fragment => $tag) {
            if (str_contains($normalized, strtolower($fragment))) {
                return $tag;
            }
        }

        return 'http';
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private function sanitizeArray(array $values): array
    {
        $out = [];

        foreach ($values as $key => $value) {
            $keyString = strtolower((string) $key);

            if (in_array($keyString, self::REDACTED_KEYS, true)) {
                $out[$key] = '[REDACTED]';
                continue;
            }

            if (is_array($value)) {
                $out[$key] = $this->sanitizeArray($value);
                continue;
            }

            $out[$key] = $value;
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function formatLine(array $payload): string
    {
        return json_encode(
            array_merge(['logged_at' => now()->toDateTimeString()], $payload),
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        ) ?: '';
    }

    private function dailyLogger(): LoggerInterface
    {
        $date = now()->format('Y-m-d');

        if (self::$logDate !== $date || self::$logger === null) {
            self::$logDate = $date;
            self::$logger = Log::build([
                'driver' => 'single',
                'path' => storage_path('logs/'.$date.'.log'),
                'level' => 'debug',
            ]);
        }

        return self::$logger;
    }
}
