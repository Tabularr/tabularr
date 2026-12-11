<?php

declare(strict_types=1);

namespace Tests\Support\Clock;

/**
 * The text a test expects with each date and time in it written as
 * {@see \App\Core\Utils\DateFormatter::absoluteUnbroken()} writes one, so a test keeps the
 * readable "2026-12-10 07:02:02" while a message that names when a connection became
 * unavailable joins it with a no-break hyphen and a no-break space.
 */
final class UnbrokenTimes
{
    /**
     * @param non-empty-string $text
     * @return non-empty-string
     */
    public static function in(string $text): string
    {
        $unbroken = preg_replace_callback(
            '/\b\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\b/',
            static fn(array $m): string => strtr($m[0], ['-' => "\u{2011}", ' ' => "\u{00A0}"]),
            $text,
        );

        return $unbroken === null || $unbroken === '' ? $text : $unbroken;
    }
}
