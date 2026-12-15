<?php

namespace App\Support;

use Carbon\Carbon;
use Carbon\CarbonInterface;

/**
 * Maps print-type {@see reset_serial} to the start of the current counting period.
 */
final class ResetSerialPeriod
{
    /** @var list<string> */
    public const STORAGE_VALUES = ['none', 'daily', 'weekly', 'monthly', 'yearly', 'never'];

    public static function normalize(?string $resetSerial): string
    {
        $value = strtolower(trim((string) $resetSerial));

        return match ($value) {
            'daily' => 'daily',
            'weekly' => 'weekly',
            'monthly' => 'monthly',
            'yearly' => 'yearly',
            'never' => 'none',
            default => 'none',
        };
    }

    /**
     * Canonical value for DB / trace-map snapshot columns.
     */
    public static function forStorage(?string $resetSerial): ?string
    {
        if ($resetSerial === null || trim($resetSerial) === '') {
            return 'none';
        }

        $value = strtolower(trim($resetSerial));

        return in_array($value, self::STORAGE_VALUES, true) ? $value : 'none';
    }

    /**
     * Beginning of the active period in app timezone, or null when serial never resets by period.
     *
     * Weekly: Monday midnight (start of week).
     */
    public static function periodStartAt(?string $resetSerial): ?CarbonInterface
    {
        $now = Carbon::now(config('app.timezone'));

        return match (self::normalize($resetSerial)) {
            'daily' => $now->copy()->startOfDay(),
            'weekly' => $now->copy()->startOfWeek(CarbonInterface::MONDAY),
            'monthly' => $now->copy()->startOfMonth(),
            'yearly' => $now->copy()->startOfYear(),
            default => null,
        };
    }
}
