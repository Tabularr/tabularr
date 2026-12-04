<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit;

use App\Tasks\Plans\TrackTitleEdit;

/** Resolves the same explicit title operations for execution and diagnostics. */
final class TrackTitleResolver
{
    public static function resolve(TrackTitleEdit $edit, string $current): string
    {
        $value = $edit->value ?? '';
        return match ($edit->operation) {
            'set' => $value,
            'append_if_missing' => $value !== '' && !str_contains(strtolower($current), strtolower($value))
                ? trim($current . ' ' . $value) : $current,
            'prepend_if_missing' => $value !== '' && !str_contains(strtolower($current), strtolower($value))
                ? trim($value . ' ' . $current) : $current,
            'regex_replace' => self::replaceTitlePattern($edit, $current),
            default => $current,
        };
    }

    private static function replaceTitlePattern(TrackTitleEdit $edit, string $current): string
    {
        if ($edit->pattern === null || $edit->replacement === null) {
            return $current;
        }
        $result = preg_replace('~' . str_replace('~', '\\~', $edit->pattern) . '~' . $edit->flags, $edit->replacement, $current);
        return is_string($result) ? $result : $current;
    }

}
