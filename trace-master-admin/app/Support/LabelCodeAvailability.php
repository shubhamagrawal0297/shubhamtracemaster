<?php

namespace App\Support;

use App\Models\CustomerLabel;
use App\Models\WipLabel;

/**
 * Ensures a generated WIP / customer label code is not already persisted.
 */
final class LabelCodeAvailability
{
    public const DUPLICATE_MESSAGE = 'Label already exists. Kindly check your configured nomenclature pattern and serial reset settings.';

    public static function assertAvailable(string $code): void
    {
        if (self::isTaken($code)) {
            throw self::duplicateException();
        }
    }

    public static function duplicateException(?\Throwable $previous = null): \Exception
    {
        return new \Exception(self::DUPLICATE_MESSAGE, 409, $previous);
    }

    public static function isTaken(string $code): bool
    {
        $code = trim($code);
        if ($code === '') {
            return false;
        }

        if (WipLabel::query()
            ->where('wip_code', $code)
            ->whereNull('deleted_at')
            ->exists()) {
            return true;
        }

        return CustomerLabel::query()
            ->where('customer_label', $code)
            ->whereNull('deleted_at')
            ->exists();
    }
}
