<?php

declare(strict_types=1);

namespace App\Core\Http;

use App\Core\Diagnostics\AppMemoryProbe;

/**
 * How much memory decoding a body takes, counted from its punctuation before any is decoded.
 *
 * Running out of memory inside `json_decode()` is a fatal error, which nothing can catch and
 * which ends a FrankenPHP worker. Each figure is an upper bound on what PHP takes from the
 * system, so a body that passes decodes. Punctuation inside a string counts too, which only
 * raises the figure.
 *
 * PHP rounds a block past 3 KB up to 4 KB pages, keeps a block up to 2 MB inside one 2 MB chunk,
 * and on Windows rounds a longer one up to 2 MB. So some sizes take up to twice what they hold.
 * A block that grows is copied, and the old one is there until the copy is done.
 */
final class RequestBodyMemory
{
    /** A list: its header, and the eight slots PHP allocates for the first value. */
    private const int LIST_BYTES = 224;

    /** An object: its header, and the eight buckets and hash slots of the first member. */
    private const int OBJECT_BYTES = 376;

    /** A further value in a list. A list that doubles holds its old and its new slots at once. */
    private const int VALUE_BYTES = 48;

    /** What a further object member costs over a list value: its bucket and hash slot over the slot. */
    private const int MEMBER_EXTRA_BYTES = 60;

    /** A string's header and the rounding of a short one, over the bytes it holds. */
    private const int STRING_BYTES = 40;

    /** What a long string costs over a short one, besides its bytes: the rest of its last page. */
    private const int LONG_STRING_BYTES = 64;

    /** A string PHP gives whole pages is at least this long. */
    private const int LONG_STRING_LENGTH = 3000;

    /** What PHP takes from the system at once. */
    private const int ZEND_CHUNK = 2_097_152;

    /**
     * The lengths whose slots take more than their values are counted with, and how much more:
     * 256 slots take two pages, 65,536 take a chunk, and 131,072 take two on Windows.
     */
    private const array LIST_ROUNDING = [128 => 1_880, 32_768 => 524_288, 65_536 => 524_288];

    /** The same for an object's members, whose 128 buckets take two pages, 32,768 a chunk, and 65,536 two on Windows. */
    private const array OBJECT_ROUNDING = [64 => 960, 16_384 => 327_680, 32_768 => 327_680];

    /** The share of the memory left that decoding may take, so the request has some to work in. */
    private const float USABLE_SHARE = 0.75;

    /**
     * An upper bound on decoding the body as JSON, 0 for one no list, object, or string starts. A
     * body that is one string decodes to that string, whatever follows it.
     */
    public static function forJson(string $raw): int
    {
        $first = $raw[strspn($raw, " \t\r\n")] ?? '';
        if ($first !== '[' && $first !== '{' && $first !== '"') {
            return 0;
        }
        $lists = substr_count($raw, '[');
        $objects = substr_count($raw, '{');
        $values = substr_count($raw, ',');
        $members = max(0, substr_count($raw, ':') - $objects);
        $strings = intdiv(substr_count($raw, '"'), 2);
        // A quotation mark with a backslash before it does not end its string.
        [$long, $longBytes] = match (true) {
            $strings === 0 => [0, 0],
            str_contains($raw, '\\"') => [intdiv(strlen($raw), self::LONG_STRING_LENGTH), strlen($raw)],
            default => self::longRuns($raw, '"'),
        };

        return self::withGrowth(
            $lists * self::LIST_BYTES + self::rounding(self::LIST_ROUNDING, $lists, $values)
            + $objects * self::OBJECT_BYTES + self::rounding(self::OBJECT_ROUNDING, $objects, $members)
            + $values * self::VALUE_BYTES
            + $members * self::MEMBER_EXTRA_BYTES
            + ($strings > 0 ? $strings * self::STRING_BYTES + intdiv(strlen($raw) * 5, 4) : 0)
            + $long * self::LONG_STRING_BYTES + intdiv($longBytes * 3, 4),
        );
    }

    /** An upper bound on parsing the body as a form, by its pairs and their keys and values. */
    public static function forForm(string $raw): int
    {
        $pairs = substr_count($raw, '&') + 1;
        $fields = min($pairs, substr_count($raw, '='));
        [$long, $longBytes] = self::longRuns($raw, '&', '=');

        // The list of the pairs, the fields, and the two parts of the pair at hand.
        return self::withGrowth(
            2 * self::LIST_BYTES + self::rounding(self::LIST_ROUNDING, 1, $pairs)
            + self::OBJECT_BYTES + self::rounding(self::OBJECT_ROUNDING, 1, $fields)
            + $pairs * (self::VALUE_BYTES + self::STRING_BYTES)
            + $fields * (self::VALUE_BYTES + self::MEMBER_EXTRA_BYTES + 2 * self::STRING_BYTES)
            + strlen($raw) * 3
            // A long key or value is in its pair, beside it, and decoded.
            + 3 * ($long * self::LONG_STRING_BYTES + $longBytes),
        );
    }

    /** Whether this process has that much memory left. A process with no limit always has. */
    public static function fits(int $bytes): bool
    {
        $limit = AppMemoryProbe::parseMemoryLimit((string) ini_get('memory_limit'));
        if ($limit === null || $bytes <= self::usable($limit)) {
            return true;
        }
        // A long-lived worker keeps chunks an earlier request freed, and they count as used.
        gc_mem_caches();

        return $bytes <= self::usable($limit);
    }

    /** What decoding may take. A process with no room for a further chunk has only what is free in its own. */
    private static function usable(int $limit): int
    {
        $held = memory_get_usage(true);
        $left = $limit - $held;

        return (int) (max(0, $left >= self::ZEND_CHUNK ? $left : $held - memory_get_usage()) * self::USABLE_SHARE);
    }

    /**
     * What the lists or objects take over their values, at most, because only so many can be that long.
     *
     * @param array<int, int> $rounding
     */
    private static function rounding(array $rounding, int $count, int $values): int
    {
        $bytes = 0;
        foreach ($rounding as $length => $extra) {
            $bytes += min($count, intdiv($values, $length)) * $extra;
        }

        return $bytes;
    }

    /** Adds what one block takes while it is copied to a longer one, which no share of the body's own covers. */
    private static function withGrowth(int $bytes): int
    {
        return $bytes + min(4 * $bytes, 2 * self::ZEND_CHUNK);
    }

    /**
     * The runs between two of the marks that are long strings, and the bytes in them.
     *
     * It looks at the last mark in each stretch of that length, so it reads the body once. A run with
     * an even number of quotation marks before it is between two strings, such as a list of numbers.
     *
     * @return array{int, int}
     */
    private static function longRuns(string $raw, string ...$marks): array
    {
        $count = 0;
        $bytes = 0;
        $quotes = 0;
        $counted = 0;
        $end = strlen($raw);
        for ($from = 0; $from < $end;) {
            $stretch = substr($raw, $from, self::LONG_STRING_LENGTH);
            $last = -1;
            foreach ($marks as $mark) {
                $at = strrpos($stretch, $mark);
                $last = max($last, $at === false ? -1 : $at);
            }
            if ($last >= 0) {
                $from += $last + 1;
                continue;
            }
            $next = $end;
            foreach ($marks as $mark) {
                $at = strpos($raw, $mark, $from);
                $next = min($next, $at === false ? $end : $at);
            }
            if ($next - $from >= self::LONG_STRING_LENGTH) {
                $quotes += substr_count($raw, '"', $counted, $from - $counted);
                $counted = $from;
                if ($marks !== ['"'] || $quotes % 2 === 1) {
                    $count++;
                    $bytes += $next - $from;
                }
            }
            $from = $next + 1;
        }

        return [$count, $bytes];
    }
}
