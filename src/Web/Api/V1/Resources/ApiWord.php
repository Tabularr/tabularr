<?php

declare(strict_types=1);

namespace App\Web\Api\V1\Resources;

use App\Tasks\Jobs\TaskHistorySearch;

/**
 * The value the API answers for a word the app stores in kebab case, such as the origin
 * `search-bar` or the scan kind `scan-and-update`. API.md "Names and values" makes every
 * enum value snake_case, so the boundary writes `search_bar` and reads it back.
 */
final class ApiWord
{
    /** The stored word in snake case, or null for none. */
    public static function of(?string $stored): ?string
    {
        return $stored === null ? null : str_replace('-', '_', $stored);
    }

    /**
     * A trigger source as the API answers it. The app's own origins, such as `search-bar`, are
     * enum values. A label a caller chose is answered as it was sent.
     */
    public static function source(string $stored): string
    {
        return array_key_exists($stored, TaskHistorySearch::TRIGGER_LABELS) ? (string) self::of($stored) : $stored;
    }

    /** The stored form of a trigger source a caller names, such as `search_bar` for `search-bar`. */
    public static function storedSource(string $sent): string
    {
        $kebab = str_replace('_', '-', $sent);

        return $kebab !== $sent && array_key_exists($kebab, TaskHistorySearch::TRIGGER_LABELS) ? $kebab : $sent;
    }
}
