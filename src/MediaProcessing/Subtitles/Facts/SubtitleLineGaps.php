<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Facts;

/**
 * Finds the stretches where a subtitle has no spoken line while another subtitle of the same
 * video, in the same language and lined up with it, has many, which is what a subtitle that lost
 * a scene's dialogue looks like.
 *
 * A stretch counts from the end of one line to the start of the next, and before the first line
 * from the start of the video. The stretch after the last line is never one, because credits and
 * a closing song run there, and a subtitle may end early for reasons a row says elsewhere. A line
 * of the other subtitle counts when it lies inside the stretch with {@see EDGE_MS} to spare at each
 * end, so a line that only overlaps the next line's start does not.
 *
 * The thresholds were set on the subtitle sync corpus, the private plans/SUBTITLE_SYNC_CORPUS.md:
 * over 668 files whose checked truth track has another track in its language that is in sync
 * with the audio, a stretch of at least a minute where the other track has at least 20 spoken
 * lines flagged 4 of the 668 truth tracks, 0.6%, and found 89% of the copies with two minutes of
 * lines taken out and 97% of those with three minutes taken out. The other track's lines are
 * counted as the comparison counts them, so a cue of only music notes counts as a line.
 */
final class SubtitleLineGaps
{
    /** The shortest stretch without lines that can be flagged. */
    public const int MIN_GAP_MS = 60_000;

    /** The fewest lines the other subtitle must have inside a stretch for it to be flagged. */
    public const int MIN_REFERENCE_LINES = 20;

    /** How far inside each end of a stretch a line of the other subtitle must lie to count. */
    public const int EDGE_MS = 2_000;

    /**
     * @param list<array{start: int, end: int, text: string}> $lines the subtitle's spoken lines
     * @param list<array{start: int, end: int}> $reference the other subtitle's spoken lines, moved onto the subtitle's time
     * @return list<SubtitleLineGap>
     */
    public static function find(array $lines, array $reference): array
    {
        if ($lines === [] || count($reference) < self::MIN_REFERENCE_LINES) {
            return [];
        }
        usort($lines, static fn(array $a, array $b): int => $a['start'] <=> $b['start']);
        $starts = array_column($reference, 'start');
        $ends = array_column($reference, 'end');
        array_multisort($starts, SORT_NUMERIC, $ends);

        $gaps = [];
        $from = 0;
        foreach ($lines as $line) {
            $to = $line['start'];
            if ($to - $from >= self::MIN_GAP_MS) {
                $inside = self::countInside($starts, $ends, $from + self::EDGE_MS, $to - self::EDGE_MS);
                if ($inside >= self::MIN_REFERENCE_LINES) {
                    $gaps[] = new SubtitleLineGap($from, $to, $inside);
                }
            }
            $from = max($from, $line['end']);
        }

        return $gaps;
    }

    /**
     * How many lines start at or after `$low` and end at or before `$high`.
     *
     * @param list<int> $starts in order
     * @param list<int> $ends in the order of the starts
     */
    private static function countInside(array $starts, array $ends, int $low, int $high): int
    {
        $count = 0;
        foreach ($starts as $i => $start) {
            if ($start > $high) {
                break;
            }
            if ($start >= $low && $ends[$i] <= $high) {
                $count++;
            }
        }

        return $count;
    }
}
