<?php

declare(strict_types=1);

namespace App\Core\Utils;

/**
 * Converts text to Unicode lowercase for PHP and SQLite comparisons.
 *
 * `mb_strtolower()` reads every byte that is not UTF-8 as `?`, so two file names that differ in
 * such a byte alone would compare as one. Text that is not UTF-8 lowers its ASCII letters and
 * keeps its other bytes. The file systems that fold case hold UTF-8 names alone.
 */
final class UnicodeLower
{
    public static function lower(?string $text): string
    {
        $text ??= '';

        return mb_check_encoding($text, 'UTF-8') ? mb_strtolower($text, 'UTF-8') : strtolower($text);
    }
}
