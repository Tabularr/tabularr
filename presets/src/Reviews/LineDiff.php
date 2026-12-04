<?php

declare(strict_types=1);

namespace PresetSite\Reviews;

/**
 * The lines two texts differ in, with the lines around them.
 */
final class LineDiff
{
    private const int AROUND = 2;

    /** More lines than this on each side, after what both begin and end with, are not compared one by one. */
    private const int MOST_LINES = 1_500;

    /**
     * Each line with what became of it: `-` gone, `+` new, a space for one around a change, and `…` for
     * lines left out.
     *
     * @return list<array{mark: string, text: string}>
     */
    public static function of(string $before, string $after): array
    {
        $old   = explode("\n", rtrim($before, "\n"));
        $new   = explode("\n", rtrim($after, "\n"));
        $start = 0;
        while (isset($old[$start], $new[$start]) && $old[$start] === $new[$start]) {
            $start++;
        }
        $end = 0;
        while ($end < count($old) - $start && $end < count($new) - $start && $old[count($old) - 1 - $end] === $new[count($new) - 1 - $end]) {
            $end++;
        }
        $head  = array_slice($old, 0, $start);
        $tail  = $end === 0 ? [] : array_slice($old, -$end);
        $lines = [
            ...array_map(static fn(string $text): array => ['mark' => ' ', 'text' => $text], $head),
            ...self::middle(array_slice($old, $start, count($old) - $start - $end), array_slice($new, $start, count($new) - $start - $end)),
            ...array_map(static fn(string $text): array => ['mark' => ' ', 'text' => $text], $tail),
        ];

        return self::around($lines);
    }

    /**
     * @param list<string> $old
     * @param list<string> $new
     * @return list<array{mark: string, text: string}>
     */
    private static function middle(array $old, array $new): array
    {
        $gone  = static fn(string $text): array => ['mark' => '-', 'text' => $text];
        $added = static fn(string $text): array => ['mark' => '+', 'text' => $text];
        $n     = count($old);
        $m     = count($new);
        if ($n > self::MOST_LINES || $m > self::MOST_LINES) {
            return [...array_map($gone, $old), ...array_map($added, $new)];
        }
        // How many lines the rests from each pair of places have in common, packed to save memory.
        $common = [];
        $row    = array_fill(0, $m + 1, 0);
        for ($i = $n - 1; $i >= 0; $i--) {
            $next = $row;
            $row  = array_fill(0, $m + 1, 0);
            for ($j = $m - 1; $j >= 0; $j--) {
                $row[$j] = $old[$i] === $new[$j] ? $next[$j + 1] + 1 : max($next[$j], $row[$j + 1]);
            }
            $common[$i] = pack('v*', ...$row);
        }
        $at    = static fn(int $i, int $j): int => $i >= $n ? 0 : ord($common[$i][2 * $j]) + 256 * ord($common[$i][2 * $j + 1]);
        $lines = [];
        $i     = 0;
        $j     = 0;
        while ($i < $n || $j < $m) {
            if ($i < $n && $j < $m && $old[$i] === $new[$j]) {
                $lines[] = ['mark' => ' ', 'text' => $old[$i]];
                $i++;
                $j++;
            } elseif ($i < $n && ($j >= $m || $at($i + 1, $j) >= $at($i, $j + 1))) {
                $lines[] = $gone($old[$i++]);
            } else {
                $lines[] = $added($new[$j++]);
            }
        }

        return $lines;
    }

    /**
     * The lines that changed and those beside them, with a mark for each run left out.
     *
     * @param list<array{mark: string, text: string}> $lines
     * @return list<array{mark: string, text: string}>
     */
    private static function around(array $lines): array
    {
        $kept = [];
        foreach ($lines as $index => $line) {
            if ($line['mark'] !== ' ') {
                for ($near = max(0, $index - self::AROUND); $near <= min(count($lines) - 1, $index + self::AROUND); $near++) {
                    $kept[$near] = true;
                }
            }
        }
        if ($kept === []) {
            return [];
        }
        $shown = [];
        foreach ($lines as $index => $line) {
            if (isset($kept[$index])) {
                $shown[] = $line;
            } elseif (($shown[count($shown) - 1]['mark'] ?? '') !== '…') {
                $shown[] = ['mark' => '…', 'text' => ''];
            }
        }

        return $shown;
    }
}
