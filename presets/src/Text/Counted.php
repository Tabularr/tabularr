<?php

declare(strict_types=1);

namespace PresetSite\Text;

/**
 * A count as a sentence says it: a word up to ten, as English writes small numbers, and digits above.
 */
final class Counted
{
    private const array WORDS = ['no', 'one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight', 'nine', 'ten'];

    /** The count as a word up to ten, and in digits above. */
    public static function word(int $count): string
    {
        return self::WORDS[$count] ?? number_format($count);
    }

    /** The count with its noun, which takes an "s" for any count but one, such as "one preset" and "three presets". */
    public static function of(int $count, string $noun): string
    {
        return self::word($count) . ' ' . $noun . ($count === 1 ? '' : 's');
    }
}
