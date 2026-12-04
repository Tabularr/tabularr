<?php

declare(strict_types=1);

namespace App\Core\Utils;

/** Formats a stored JSON problem with its identity and the fallback the reader uses. */
final class StoredJsonProblem
{
    public static function row(string $table, string $column, int|string $id, string $reason, string $fallback): string
    {
        return sprintf('%s.%s of row %s is not valid JSON (%s); read as %s.', $table, $column, $id, $reason, $fallback);
    }

    public static function file(string $purpose, string $path, string $reason, string $fallback): string
    {
        return sprintf('%s at %s is not valid JSON (%s); read as %s.', $purpose, $path, $reason, $fallback);
    }
}
