<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Ocr;

/**
 * Where the lines of text stand in the pictures of a track, so a page can put each line of a picture over
 * its own line of text.
 *
 * A line is a run of rows that hold ink. The dots of an i and the accents of a capital stand apart from their
 * letters, so a run much lower than the track's usual line belongs to the line it is nearest to, and two
 * lines whose letters touch are one run about twice as high, which is parted at its emptiest row.
 *
 * @phpstan-type CueLine array{top: int, bottom: int, left: int, right: int, base: int}
 */
final class CueLines
{
    /** How much of a pixel has to be letter to count. */
    private const int INK = 96;

    /** A run lower than this share of the usual line is a dot or an accent. */
    private const float SCRAP = 0.45;

    /** A run higher than this many usual lines holds two of them. */
    private const float TWO_LINES = 1.75;

    /**
     * The runs of rows with ink of one picture, each its first row and the one after its last.
     *
     * @return array{rows: list<int>, runs: list<array{0: int, 1: int}>} How many pixels of each row are letter, and the runs.
     */
    public static function runs(string $ink, int $width): array
    {
        $marks = strtr($ink, self::levels(), self::marks());
        $rows = array_map(static fn(string $row): int => substr_count($row, '1'), str_split($marks, max(1, $width)));
        $runs = [];
        $from = null;
        foreach ([...$rows, 0] as $y => $count) {
            if ($count > 0) {
                $from ??= $y;
            } elseif ($from !== null) {
                $runs[] = [$from, $y];
                $from = null;
            }
        }

        return ['rows' => $rows, 'runs' => $runs];
    }

    /**
     * The height of the usual line of a track, from the runs of its pictures: the middle one of those
     * that are no dots, or 0 for a track with no line.
     *
     * @param list<int> $heights
     */
    public static function usualHeight(array $heights): int
    {
        if ($heights === []) {
            return 0;
        }
        rsort($heights);
        // The dots and accents are the lowest runs, at most about one for each line.
        $lines = array_values(array_filter($heights, static fn(int $height): bool => $height >= $heights[intdiv(count($heights), 4)] * self::SCRAP));

        return $lines[intdiv(count($lines), 2)];
    }

    /**
     * The lines of one picture.
     *
     * @param array{rows: list<int>, runs: list<array{0: int, 1: int}>} $found What {@see runs()} gives for the picture.
     * @return list<CueLine>
     */
    public static function of(string $ink, int $width, array $found, int $usual): array
    {
        $runs = self::withoutScraps($found['runs'], $usual);
        $parted = [];
        foreach ($runs as [$from, $to]) {
            $count = $usual > 0 && $to - $from > self::TWO_LINES * $usual ? (int) max(2, round(($to - $from) / ($usual * 1.15))) : 1;
            $start = $from;
            for ($line = 1; $line < $count; $line++) {
                $middle = $from + intdiv(($to - $from) * $line, $count);
                $reach = intdiv($usual, 3);
                $cut = $middle;
                for ($y = max($start + 1, $middle - $reach); $y < min($to - 1, $middle + $reach); $y++) {
                    if ($found['rows'][$y] < $found['rows'][$cut]) {
                        $cut = $y;
                    }
                }
                $parted[] = [$start, $cut];
                $start = $cut;
            }
            $parted[] = [$start, $to];
        }
        $marks = strtr($ink, self::levels(), self::marks());
        $lines = [];
        foreach ($parted as [$from, $to]) {
            $left = $width;
            $right = 0;
            for ($y = $from; $y < $to; $y++) {
                $row = substr($marks, $y * $width, $width);
                $first = strpos($row, '1');
                if ($first !== false) {
                    $left = min($left, $first);
                    $right = max($right, (int) strrpos($row, '1') + 1);
                }
            }
            if ($right > $left) {
                $lines[] = ['top' => $from, 'bottom' => $to, 'left' => $left, 'right' => $right, 'base' => self::base($found['rows'], $from, $to)];
            }
        }

        return $lines;
    }

    /**
     * The row the letters of a line stand on, the one after which the ink falls off the most in the lower half
     * of the line. The tails of letters such as g reach below it.
     *
     * @param list<int> $rows
     */
    private static function base(array $rows, int $from, int $to): int
    {
        $base = $to;
        $most = $rows[$to - 1];
        for ($y = $from + intdiv($to - $from, 2); $y < $to - 1; $y++) {
            // Two rows are looked at, because the foot of a round letter fades over more than one.
            $fall = $rows[$y] - min($rows[$y + 1], $rows[min($to - 1, $y + 2)]);
            if ($fall > $most) {
                $most = $fall;
                $base = $y + 1;
            }
        }

        return $base;
    }

    /**
     * @param list<array{0: int, 1: int}> $runs
     * @return list<array{0: int, 1: int}>
     */
    private static function withoutScraps(array $runs, int $usual): array
    {
        while (count($runs) > 1) {
            $scrap = null;
            foreach ($runs as $index => [$from, $to]) {
                if ($to - $from < self::SCRAP * $usual && ($scrap === null || $to - $from < $runs[$scrap][1] - $runs[$scrap][0])) {
                    $scrap = $index;
                }
            }
            if ($scrap === null) {
                return $runs;
            }
            $above = $scrap > 0 ? $runs[$scrap][0] - $runs[$scrap - 1][1] : PHP_INT_MAX;
            $below = $scrap < count($runs) - 1 ? $runs[$scrap + 1][0] - $runs[$scrap][1] : PHP_INT_MAX;
            // A line of three dots alone is a line, and lies far from both others.
            if (min($above, $below) > self::SCRAP * $usual) {
                $usual = 0;
                continue;
            }
            // Dots and accents stand over their letters, so a tie goes to the line below.
            $into = $below <= $above ? $scrap : $scrap - 1;
            array_splice($runs, $into, 2, [[$runs[$into][0], $runs[$into + 1][1]]]);
        }

        return $runs;
    }

    private static function levels(): string
    {
        return implode('', array_map(static fn(int $value): string => chr($value & 0xFF), range(0, 255)));
    }

    private static function marks(): string
    {
        return str_repeat('0', self::INK) . str_repeat('1', 256 - self::INK);
    }
}
