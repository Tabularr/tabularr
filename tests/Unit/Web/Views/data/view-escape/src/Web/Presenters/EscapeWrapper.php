<?php

declare(strict_types=1);

use App\Web\Presenters\ViewEscape;

/** Supplies a forwarding method and a transforming method to the guard. */
final class EscapeWrapper
{
    public static function escape(string $value): string
    {
        return ViewEscape::escape($value);
    }

    /** Trims surrounding whitespace before escaping the text. */
    public static function trimmed(string $value): string
    {
        return ViewEscape::escape(trim($value));
    }
}
