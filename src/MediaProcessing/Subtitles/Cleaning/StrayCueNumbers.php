<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Cleaning;

/**
 * Tells a subtitle whose cues carry their own numbers below their text, which a broken writer
 * leaves, from one whose cue ends with a number a player shows.
 *
 * A writer that repeats each cue's number below its text does so in every cue, so the number is
 * stray only when most cues of the subtitle end with a row that holds nothing but a number near
 * their own. A cue that ends with a count or a score near its own number, as cue 42 reading `Ça`
 * over `42` does, is one cue among many, so its number stays.
 */
final class StrayCueNumbers
{
    /** The share of a subtitle's cues that must end with such a number for the numbers to be stray. */
    public const float SHARE = 0.5;

    /**
     * Whether at least half of the cues, and at least two, end with a row that holds only a
     * number within `$variance` of the cue's own index.
     *
     * @param iterable<array{int, string}> $cues Each cue's index and text.
     */
    public static function inMostCues(iterable $cues, int $variance): bool
    {
        $count = 0;
        $ending = 0;
        foreach ($cues as [$index, $text]) {
            $count++;
            if (self::endsWithANumberNear($text, $index, $variance)) {
                $ending++;
            }
        }

        return $ending >= 2 && $ending >= self::SHARE * $count;
    }

    /** Whether a cue's text has more than one row and its last row holds only a number near the cue's own. */
    public static function endsWithANumberNear(string $text, int $index, int $variance): bool
    {
        if (preg_match('/\n(\d+)\n?\z/', $text, $match) !== 1) {
            return false;
        }

        return abs((int) $match[1] - $index) <= $variance;
    }
}
