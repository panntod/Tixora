<?php
declare(strict_types=1);

/** Small, pure validators shared by Event Owner operational endpoints. */
final class EventOperationsHelper
{
    public static function normalizeTime(mixed $value): ?string
    {
        if (!is_string($value) && !is_numeric($value)) {
            return null;
        }
        $value = trim((string) $value);
        if (!preg_match('/^(\d{1,2})[.:](\d{2})$/', $value, $m)) {
            return null;
        }
        $hour = (int) $m[1];
        $minute = (int) $m[2];
        if ($hour > 23 || $minute > 59) {
            return null;
        }
        return sprintf('%02d.%02d', $hour, $minute);
    }

    public static function validTimeRange(mixed $start, mixed $end): bool
    {
        $start = self::normalizeTime($start);
        $end = self::normalizeTime($end);
        if ($start === null || $end === null) {
            return false;
        }
        $toMinutes = static fn(string $time): int => ((int) substr($time, 0, 2) * 60) + (int) substr($time, 3, 2);
        return $toMinutes($end) > $toMinutes($start);
    }

    /** Return a decimal string compatible with NUMERIC(12,2), or null if invalid. */
    public static function amount(mixed $value): ?string
    {
        if (!is_string($value) && !is_int($value) && !is_float($value)) {
            return null;
        }
        $raw = trim((string) $value);
        if (!preg_match('/^(0|[1-9]\d{0,9})(?:\.(\d{1,2}))?$/', $raw, $matches)) {
            return null;
        }
        return $matches[1] . '.' . str_pad($matches[2] ?? '', 2, '0');
    }

    public static function validText(mixed $value, int $max, int $min = 1): bool
    {
        if (!is_string($value)) {
            return false;
        }
        $value = trim($value);
        if ($value === '' || preg_match('/[\x00-\x1F\x7F]/', $value)) {
            return false;
        }
        $length = function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
        return $length >= $min && $length <= $max;
    }
}
