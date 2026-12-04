<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\MediaProcessing\Subtitles\Cues\Cue;
use App\MediaProcessing\Subtitles\Cues\CueList;

/**
 * Where a subtitle's cues fall across a video's runtime, as the coverage bar draws it.
 *
 * The axis is the runtime, or the last cue's end when that is later or the runtime is
 * unknown. It is cut into equal buckets, and each bucket's density is the share of its time
 * a cue covers, in four levels. Adjacent buckets of one level merge into one segment.
 */
final readonly class SubtitleCoverage
{
    public const int BUCKETS = 160;

    private const int LEVELS = 4;

    /** A bucket covered for less than this share of its time counts as empty. */
    private const float EMPTY_SHARE = 0.02;

    /**
     * @param list<array{left: float, width: float, level: int}> $segments percentages of the axis
     * @param float|null $runtimeAt where the runtime ends on the axis, in percent, when cues run past it
     */
    private function __construct(
        public array $segments,
        public int $axisMs,
        public ?float $runtimeAt,
    ) {}

    public static function of(CueList $cues, ?float $runtimeSeconds): self
    {
        $runtimeMs = $runtimeSeconds !== null && $runtimeSeconds > 0 ? (int) round($runtimeSeconds * 1000) : null;
        $lastEnd = $cues->lastEndMs() ?? 0;
        $axis = max($runtimeMs ?? 0, $lastEnd);
        if ($axis <= 0) {
            return new self([], 0, null);
        }

        $runtimeAt = $runtimeMs !== null && $lastEnd > $runtimeMs ? round($runtimeMs / $axis * 100, 2) : null;

        return new self(self::segments(self::levels($cues, $axis)), $axis, $runtimeAt);
    }

    /**
     * Each bucket's density level, 0 for empty.
     *
     * @return list<int>
     */
    private static function levels(CueList $cues, int $axis): array
    {
        $bucket = $axis / self::BUCKETS;
        $covered = array_fill(0, self::BUCKETS, 0.0);
        $ordered = $cues->cues;
        usort($ordered, static fn(Cue $left, Cue $right): int => $left->startMs <=> $right->startMs);
        $coveredUntil = 0;
        foreach ($ordered as $cue) {
            // Sorted cues contribute only the time beyond the intervals already covered.
            $start = max(0, $cue->startMs, $coveredUntil);
            $end = max($start, $cue->endMs);
            self::cover($covered, $start, $end, $bucket);
            $coveredUntil = $end;
        }

        return array_values(array_map(
            static fn(float $time): int => $time / $bucket < self::EMPTY_SHARE ? 0 : (int) max(1, min(self::LEVELS, ceil($time / $bucket * self::LEVELS))),
            $covered,
        ));
    }

    /** @param array<int, float> $covered milliseconds covered per bucket */
    private static function cover(array &$covered, int $start, int $end, float $bucket): void
    {
        $first = (int) min(self::BUCKETS - 1, floor($start / $bucket));
        $last = (int) min(self::BUCKETS - 1, floor($end / $bucket));
        for ($index = $first; $index <= $last; $index++) {
            $overlap = min($end, ($index + 1) * $bucket) - max($start, $index * $bucket);
            $covered[$index] = min($bucket, $covered[$index] + max(0.0, $overlap));
        }
    }

    /**
     * @param list<int> $levels
     * @return list<array{left: float, width: float, level: int}>
     */
    private static function segments(array $levels): array
    {
        $segments = [];
        $start = 0;
        foreach ($levels as $index => $level) {
            $next = $levels[$index + 1] ?? -1;
            if ($next === $level) {
                continue;
            }
            if ($level > 0) {
                $segments[] = [
                    'left' => round($start / self::BUCKETS * 100, 3),
                    'width' => round(($index + 1 - $start) / self::BUCKETS * 100, 3),
                    'level' => $level,
                ];
            }
            $start = $index + 1;
        }

        return $segments;
    }
}
