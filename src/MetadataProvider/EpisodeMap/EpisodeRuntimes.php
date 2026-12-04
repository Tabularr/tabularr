<?php

declare(strict_types=1);

namespace App\MetadataProvider\EpisodeMap;

/**
 * The provider's episode runtimes in a sorted list, so counting the episodes that run about as long
 * as a file takes two searches and a few reads at the edges, and not a reading of every episode of
 * the series for each file.
 *
 * Two runtimes are the same length when they lie no further apart than 90 seconds or a twentieth of
 * the provider's runtime, whichever is more. The runtimes a file's length matches therefore lie in
 * one range, and the list counts most of that range at once. Only the runtimes within a second of
 * either end of the range are held against the rule one by one, so rounding never changes a count.
 */
final class EpisodeRuntimes
{
    /** The most seconds the range is computed for; a longer file is counted against every runtime. */
    private const float LONGEST = 1e12;

    /** @var list<float> Each finite runtime once, from the shortest. */
    private readonly array $values;

    /** @var list<int> How many runtimes are shorter than the runtime at the same index, with one entry more for all of them. */
    private readonly array $below;

    /** How many runtimes are infinite, which every finite length is the same length as. */
    private readonly int $endless;

    private readonly int $timed;

    private int $reads = 0;

    /**
     * @param list<float|null> $durations
     */
    public function __construct(array $durations)
    {
        $finite = [];
        $timed = 0;
        $endless = 0;
        foreach ($durations as $duration) {
            // A runtime that is not a number is asked by name, because opcache's optimizer turns
            // "not above zero" into "at or below zero", which such a runtime passes.
            if ($duration === null || is_nan($duration) || $duration <= 0.0) {
                continue;
            }
            $timed++;
            if (is_infinite($duration)) {
                $endless++;
            } else {
                $finite[] = $duration;
            }
        }
        sort($finite);
        $values = [];
        $below = [];
        $count = 0;
        $last = null;
        foreach ($finite as $duration) {
            if ($duration !== $last) {
                $values[] = $duration;
                $below[] = $count;
                $last = $duration;
            }
            $count++;
        }
        $below[] = $count;
        $this->values = $values;
        $this->below = $below;
        $this->timed = $timed;
        $this->endless = $endless;
    }

    /** Whether a file of the length runs as long as the provider's episode. */
    public static function same(float $file, float $provider): bool
    {
        return abs($file - $provider) <= max(90.0, 0.05 * $provider);
    }

    /** How many of the provider's episodes have a runtime. */
    public function timed(): int
    {
        return $this->timed;
    }

    /** How many of the provider's runtimes are the same length as the file's. */
    public function alike(float $seconds): int
    {
        $endless = self::same($seconds, INF) ? $this->endless : 0;
        if (!is_finite($seconds) || abs($seconds) > self::LONGEST) {
            return $endless + $this->countSame($seconds, 0, count($this->values));
        }
        $margin = 1.0 + abs($seconds) * 1e-9;
        // Outside this range no runtime is the same length, and inside the inner one every runtime is.
        $first = $this->firstFrom(min($seconds - 90.0, $seconds / 1.05) - $margin, false);
        $inner = $this->firstFrom(min($seconds - 89.0, $seconds / 1.05 + 1.0), false);
        $innerEnd = $this->firstFrom(max($seconds + 89.0, $seconds / 0.95 - 1.0), true);
        $end = $this->firstFrom(max($seconds + 90.0, $seconds / 0.95) + $margin, true);
        $this->reads++;

        return $endless + $this->below[$innerEnd] - $this->below[$inner]
            + $this->countSame($seconds, $first, $inner) + $this->countSame($seconds, $innerEnd, $end);
    }

    /** How many runtimes the counts have read, which {@see EpisodeMatchRun::comparisons()} counts. */
    public function reads(): int
    {
        return $this->reads;
    }

    /** The runtimes from index `$from` to before `$to` that are the same length as the file's, each as often as it occurs. */
    private function countSame(float $seconds, int $from, int $to): int
    {
        $same = 0;
        for ($i = $from; $i < $to; $i++) {
            $this->reads++;
            if (self::same($seconds, $this->values[$i])) {
                $same += $this->below[$i + 1] - $this->below[$i];
            }
        }

        return $same;
    }

    /** The index of the first runtime at or above the bound, or above it when `$after`, or the count where none is. */
    private function firstFrom(float $bound, bool $after): int
    {
        $low = 0;
        $high = count($this->values);
        while ($low < $high) {
            $middle = intdiv($low + $high, 2);
            $value = $this->values[$middle];
            if ($after ? $value <= $bound : $value < $bound) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }

        return $low;
    }
}
