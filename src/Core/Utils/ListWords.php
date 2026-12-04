<?php

declare(strict_types=1);

namespace App\Core\Utils;

/**
 * Words a list for a sentence: every item with the serial comma, as in "A, B, and C", or the
 * first few and a count of the rest, as in "/a, /b, /c, and 18 more", where it must stay short.
 */
final class ListWords
{
    /** How many items a sentence names before it counts the rest. */
    public const int LISTED = 3;

    /**
     * Every item, as in "A", "A and B", or "A, B, and C".
     *
     * @param list<string> $items
     */
    public static function joined(array $items, string $conjunction = 'and'): string
    {
        $last = array_pop($items);
        if ($last === null) {
            return '';
        }

        return match (count($items)) {
            0       => $last,
            1       => $items[0] . ' ' . $conjunction . ' ' . $last,
            default => implode(', ', $items) . ', ' . $conjunction . ' ' . $last,
        };
    }

    /** @param list<string> $items */
    public static function firstAndMore(array $items, int $listed = self::LISTED): string
    {
        return self::namedAndMore(array_slice($items, 0, max(1, $listed)), count($items));
    }

    /**
     * The named items and a count of the rest of `$total`, for a list kept only in part.
     *
     * @param list<string> $named
     */
    public static function namedAndMore(array $named, int $total): string
    {
        $rest = $total - count($named);
        if ($rest <= 0 || $named === []) {
            return implode(', ', $named);
        }
        $more = 'and ' . CountFormatter::format($rest) . ' more';

        return count($named) === 1 ? $named[0] . ' ' . $more : implode(', ', $named) . ', ' . $more;
    }
}
