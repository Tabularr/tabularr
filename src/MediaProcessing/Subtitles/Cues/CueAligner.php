<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Cues;

/**
 * Pairs the cues of two versions of one subtitle when no change list says which became which.
 *
 * Four passes, each over the cues the passes before it left unpaired:
 *
 * 1. Same text, and starts within {@see TOLERANCE_MS}, nearest first.
 * 2. Same text at any time, as the longest common subsequence of the normalized texts in
 *    source order, which finds a cue that was only retimed.
 * 3. Starts within the tolerance, nearest first, which finds a cue whose text changed.
 * 4. A pair whose Before text is its After text joined with the unpaired After cues that
 *    follow it was split, and the reverse was merged.
 *
 * What is left on the Before side was removed, and on the After side added. The alignments
 * come back in time order. Text is compared lowercased, with every run of white space as one
 * space.
 */
final class CueAligner
{
    /** How far apart two starts may be and still be the same cue. */
    public const int TOLERANCE_MS = 250;

    /**
     * Above this many candidate pairs the text pass pairs equal texts in order instead of
     * finding the longest common subsequence. Only a file of one text repeated reaches it.
     */
    private const int MAX_TEXT_CANDIDATES = 200000;

    /** @return list<CueAlignment> */
    public static function align(CueList $before, CueList $after): array
    {
        $beforeText = array_map(self::normalize(...), $before->cues);
        $afterText = array_map(self::normalize(...), $after->cues);

        /** @var array<int, int> $pairs Before offset to After offset. */
        $pairs = [];
        self::pairByTime($before, $after, $pairs, static fn(int $b, int $a): bool => $beforeText[$b] === $afterText[$a]);
        self::pairByText($beforeText, $afterText, $pairs);
        self::pairByTime($before, $after, $pairs, static fn(int $b, int $a): bool => true);

        $pairedAfter = array_flip($pairs);
        $groups = [];
        $grouped = ['before' => [], 'after' => []];
        ksort($pairs);
        foreach ($pairs as $b => $a) {
            if (isset($grouped['before'][$b])) {
                continue;
            }
            $group = self::splitOrMerge($b, $a, $beforeText, $afterText, $pairs, $pairedAfter);
            foreach ($group->before as $offset) {
                $grouped['before'][$offset] = true;
            }
            foreach ($group->after as $offset) {
                $grouped['after'][$offset] = true;
            }
            $groups[] = $group;
        }
        foreach (array_keys($before->cues) as $offset) {
            if (!isset($grouped['before'][$offset])) {
                $groups[] = new CueAlignment([$offset], []);
            }
        }
        foreach (array_keys($after->cues) as $offset) {
            if (!isset($grouped['after'][$offset])) {
                $groups[] = new CueAlignment([], [$offset]);
            }
        }

        usort($groups, static fn(CueAlignment $x, CueAlignment $y): int => self::sortKey($x, $before, $after) <=> self::sortKey($y, $before, $after));

        return $groups;
    }

    /** A cue's text as the passes compare it. */
    public static function normalize(Cue $cue): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', mb_strtolower($cue->text)));
    }

    /**
     * Pairs each unpaired Before cue with the nearest unpaired After cue that starts within
     * the tolerance and that `$accept` allows, closest pairs first.
     *
     * @param array<int, int> $pairs
     * @param callable(int, int): bool $accept
     */
    private static function pairByTime(CueList $before, CueList $after, array &$pairs, callable $accept): void
    {
        $pairedAfter = array_flip($pairs);
        $afterByStart = [];
        foreach ($after->cues as $offset => $cue) {
            if (!isset($pairedAfter[$offset])) {
                $afterByStart[] = [$cue->startMs, $offset];
            }
        }
        sort($afterByStart);
        $starts = array_column($afterByStart, 0);

        $candidates = [];
        foreach ($before->cues as $b => $cue) {
            if (isset($pairs[$b])) {
                continue;
            }
            for ($k = self::lowerBound($starts, $cue->startMs - self::TOLERANCE_MS), $n = count($starts); $k < $n && $starts[$k] <= $cue->startMs + self::TOLERANCE_MS; $k++) {
                $a = $afterByStart[$k][1];
                if ($accept($b, $a)) {
                    $candidates[] = [abs($starts[$k] - $cue->startMs), $b, $a];
                }
            }
        }
        sort($candidates);

        foreach ($candidates as [, $b, $a]) {
            if (!isset($pairs[$b]) && !isset($pairedAfter[$a])) {
                $pairs[$b] = $a;
                $pairedAfter[$a] = $b;
            }
        }
    }

    /**
     * Pairs the unpaired cues of equal text as the longest common subsequence of the two
     * lists, found as the longest increasing run of After positions.
     *
     * @param array<int, string> $beforeText
     * @param array<int, string> $afterText
     * @param array<int, int> $pairs
     */
    private static function pairByText(array $beforeText, array $afterText, array &$pairs): void
    {
        $pairedAfter = array_flip($pairs);
        /** @var array<string, list<int>> $positions After offsets of each text, last first. */
        $positions = [];
        foreach (array_reverse($afterText, true) as $a => $text) {
            if (!isset($pairedAfter[$a]) && $text !== '') {
                $positions[$text][] = $a;
            }
        }

        $sequence = [];
        foreach ($beforeText as $b => $text) {
            if (isset($pairs[$b]) || !isset($positions[$text])) {
                continue;
            }
            foreach ($positions[$text] as $a) {
                $sequence[] = [$b, $a];
            }
            if (count($sequence) > self::MAX_TEXT_CANDIDATES) {
                self::pairInOrder($beforeText, $afterText, $pairs);
                return;
            }
        }

        /** @var list<int> $tails The sequence index ending the best run of each length. */
        $tails = [];
        /** @var array<int, int> $previous */
        $previous = [];
        foreach ($sequence as $index => [, $a]) {
            $low = 0;
            $high = count($tails);
            while ($low < $high) {
                $middle = intdiv($low + $high, 2);
                if ($sequence[$tails[$middle]][1] < $a) {
                    $low = $middle + 1;
                } else {
                    $high = $middle;
                }
            }
            $previous[$index] = $low > 0 ? $tails[$low - 1] : -1;
            $tails[$low] = $index;
        }

        for ($index = $tails === [] ? -1 : $tails[count($tails) - 1]; $index >= 0; $index = $previous[$index]) {
            [$b, $a] = $sequence[$index];
            $pairs[$b] = $a;
        }
    }

    /**
     * Pairs equal texts in source order, each Before cue with the next unpaired After cue of
     * its text, for a file too repetitive for the subsequence.
     *
     * @param array<int, string> $beforeText
     * @param array<int, string> $afterText
     * @param array<int, int> $pairs
     */
    private static function pairInOrder(array $beforeText, array $afterText, array &$pairs): void
    {
        $pairedAfter = array_flip($pairs);
        /** @var array<string, list<int>> $queues */
        $queues = [];
        foreach ($afterText as $a => $text) {
            if (!isset($pairedAfter[$a]) && $text !== '') {
                $queues[$text][] = $a;
            }
        }
        $last = -1;
        foreach ($beforeText as $b => $text) {
            if (isset($pairs[$b])) {
                continue;
            }
            while (($queues[$text] ?? []) !== [] && $queues[$text][0] <= $last) {
                array_shift($queues[$text]);
            }
            if (($queues[$text] ?? []) !== []) {
                $last = (int) array_shift($queues[$text]);
                $pairs[$b] = $last;
            }
        }
    }

    /**
     * The pair as it stands, or as a split or a merge when the following unpaired cues on one
     * side join into the text of the other side.
     *
     * @param array<int, string> $beforeText
     * @param array<int, string> $afterText
     * @param array<int, int> $pairs
     * @param array<int, int> $pairedAfter
     */
    private static function splitOrMerge(int $b, int $a, array $beforeText, array $afterText, array $pairs, array $pairedAfter): CueAlignment
    {
        if ($beforeText[$b] !== $afterText[$a]) {
            $parts = self::joinedRun($a, $afterText, $pairedAfter, $beforeText[$b]);
            if ($parts !== null) {
                return new CueAlignment([$b], $parts);
            }
            $parts = self::joinedRun($b, $beforeText, $pairs, $afterText[$a]);
            if ($parts !== null) {
                return new CueAlignment($parts, [$a]);
            }
        }

        return new CueAlignment([$b], [$a]);
    }

    /**
     * The offsets from `$first` on whose texts, joined with spaces, are `$target`, taking only
     * unpaired cues after the first. Null unless two or more cues make it.
     *
     * @param array<int, string> $texts
     * @param array<int, int> $paired
     * @return list<int>|null
     */
    private static function joinedRun(int $first, array $texts, array $paired, string $target): ?array
    {
        $run = [$first];
        $joined = $texts[$first];
        if ($joined === '' || !str_starts_with($target, $joined)) {
            return null;
        }
        for ($next = $first + 1; $joined !== $target && isset($texts[$next]) && !isset($paired[$next]); $next++) {
            $longer = $joined . ' ' . $texts[$next];
            if (!str_starts_with($target, $longer)) {
                return null;
            }
            $joined = $longer;
            $run[] = $next;
        }

        return $joined === $target && count($run) > 1 ? $run : null;
    }

    /**
     * Rows read in time order, a removed cue before an added one at the same time.
     *
     * @return array{int, int, int, int}
     */
    private static function sortKey(CueAlignment $alignment, CueList $before, CueList $after): array
    {
        $start = $alignment->before !== []
            ? $before->cues[$alignment->before[0]]->startMs
            : $after->cues[$alignment->after[0]]->startMs;

        return [$start, $alignment->before === [] ? 1 : 0, $alignment->before[0] ?? -1, $alignment->after[0] ?? -1];
    }

    /**
     * The first index whose value is at least `$value`.
     *
     * @param list<int> $sorted
     */
    private static function lowerBound(array $sorted, int $value): int
    {
        $low = 0;
        $high = count($sorted);
        while ($low < $high) {
            $middle = intdiv($low + $high, 2);
            if ($sorted[$middle] < $value) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }

        return $low;
    }
}
