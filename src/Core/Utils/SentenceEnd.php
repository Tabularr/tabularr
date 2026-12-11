<?php

declare(strict_types=1);

namespace App\Core\Utils;

/**
 * Ends a sentence that may end on a name, such as an episode titled "The End?" or "Really!", with a
 * full stop only when the name does not end a sentence already, so no text a person reads shows a
 * mark followed by a second one.
 */
final class SentenceEnd
{
    private function __construct() {}

    /** The text with a full stop after it, unless it ends in a full stop, a question mark, or an exclamation mark, or in one followed by a closing quote or bracket. */
    public static function of(string $text): string
    {
        $text = rtrim($text);

        return $text === '' || self::ended($text) ? $text : $text . '.';
    }

    /**
     * Fragments joined into sentences: every fragment but the last ends as {@see of()} ends it, and
     * the last stays open, so a caller can add more or end it. Empty fragments are left out.
     *
     * @param list<string> $fragments
     */
    public static function joined(array $fragments): string
    {
        $kept = array_values(array_filter(array_map('rtrim', $fragments), static fn(string $fragment): bool => $fragment !== ''));
        $last = array_pop($kept);

        return $last === null ? '' : implode(' ', [...array_map(self::of(...), $kept), $last]);
    }

    private static function ended(string $text): bool
    {
        return preg_match('/[.?!…][\'"”’)\]]*$/u', $text) === 1;
    }
}
