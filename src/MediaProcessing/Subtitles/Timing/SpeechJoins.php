<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Timing;

use App\MediaProcessing\Subtitles\Cues\CueList;

/**
 * Mends the joins of a {@see SpeechAligner} answer in parts, where the search placed a line in
 * the part on the wrong side of a join, so the parts cross and the lines would run out of order.
 */
final class SpeechJoins
{
    /**
     * The parts with each line a join placed in the wrong part moved to the part beside it. Two
     * parts cross where a line of the later one starts no later than the earlier one's last line,
     * or a line of the earlier one no earlier than the later one's first. Where moving the later
     * part's crossing lines, or else the earlier part's, to the other part puts the two in order,
     * the lines move, as a line the join placed one line too early does, or a cue that is no
     * spoken line and went with the next spoken line across a join. Lines that cross for another
     * reason, as the first lines of a scene the video lacks that a part took in, stay where the
     * search placed them, and {@see SubtitleRetimer} writes them in the order they start.
     *
     * @param list<SubtitleSyncPart> $parts
     * @param list<int> $discStarts The number of each disc's first line after the first disc.
     * @return list<SubtitleSyncPart>
     */
    public static function inOrder(array $parts, CueList $cues, array $discStarts): array
    {
        foreach ($parts as $part) {
            if ($part->throughEnd) {
                return $parts;
            }
        }
        for ($k = 0; $k + 1 < count($parts); $k++) {
            $m = $k + 1;
            $before = self::startsUnder($parts[$k], $parts[$k]->lines, $cues);
            $after = self::startsUnder($parts[$m], $parts[$m]->lines, $cues);
            if ($before === [] || $after === [] || max($before) < min($after) || self::spansADiscBreak($before + $after, $discStarts)) {
                continue;
            }
            $latest = max($before);
            $earliest = min($after);
            $early = array_keys(array_filter($after, static fn(int $at): bool => $at <= $latest));
            $passed = array_keys(array_filter($before, static fn(int $at): bool => $at >= $earliest));
            // Half a part or more crossing the other is no line placed wrong at a join.
            if (2 * count($early) < count($after)) {
                $stay = array_diff_key($after, array_flip($early));
                $moved = self::startsUnder($parts[$k], $early, $cues) + $before;
                if ($stay !== [] && max($moved) < min($stay)) {
                    [$parts[$k], $parts[$m]] = [self::withLines($parts[$k], $early), self::withoutLines($parts[$m], $early)];
                    continue;
                }
            }
            if (2 * count($passed) < count($before)) {
                $stay = array_diff_key($before, array_flip($passed));
                $moved = self::startsUnder($parts[$m], $passed, $cues) + $after;
                if ($stay !== [] && max($stay) < min($moved)) {
                    [$parts[$k], $parts[$m]] = [self::withoutLines($parts[$k], $passed), self::withLines($parts[$m], $passed)];
                }
            }
        }

        return array_values($parts);
    }

    /**
     * How many lines of the file start, under their parts, before a line of another part that
     * the file lists above them, which is how many lines the parts of a change put out of the
     * order of the file. A line no part covers counts for nothing, and lines of one part keep
     * the order they had.
     */
    public static function crossingLines(SubtitleSyncChange $change, CueList $cues): int
    {
        // The latest start seen so far in each part, kept as the highest two of different parts,
        // so each line is compared with the latest line of every other part at once.
        $best = $second = null;
        $crossing = 0;
        foreach ($cues->cues as $position => $cue) {
            $part = $change->partIndexOf($position + 1);
            if ($part === null) {
                continue;
            }
            $at = $change->parts[$part]->timeOf($cue->startMs);
            $other = $best !== null && $best[1] !== $part ? $best : $second;
            if ($other !== null && $other[0] > $at) {
                $crossing++;
            }
            if ($best !== null && $best[1] === $part) {
                $best = [max($best[0], $at), $part];
            } elseif ($second !== null && $second[1] === $part) {
                $second = [max($second[0], $at), $part];
            } elseif ($second === null || $at > $second[0]) {
                $second = [$at, $part];
            }
            if ($second !== null && ($best === null || $second[0] > $best[0])) {
                [$best, $second] = [$second, $best];
            }
        }

        return $crossing;
    }

    /**
     * Whether a disc's first line falls among the lines after the first of them, so the lines
     * belong to two discs, whose parts no line is moved between.
     *
     * @param non-empty-array<int, int> $lines Keyed by the line's number.
     * @param list<int> $discStarts
     */
    private static function spansADiscBreak(array $lines, array $discStarts): bool
    {
        $first = min(array_keys($lines));
        $last = max(array_keys($lines));
        foreach ($discStarts as $start) {
            if ($start > $first && $start <= $last) {
                return true;
            }
        }

        return false;
    }

    /**
     * Where each of the lines starts under the part, by its number.
     *
     * @param list<int> $lines
     * @return array<int, int>
     */
    private static function startsUnder(SubtitleSyncPart $part, array $lines, CueList $cues): array
    {
        $at = [];
        foreach ($lines as $line) {
            $at[$line] = $part->timeOf($cues->cues[$line - 1]->startMs ?? 0);
        }

        return $at;
    }

    /**
     * The part with these lines added, in the order of the file.
     *
     * @param list<int> $lines
     */
    private static function withLines(SubtitleSyncPart $part, array $lines): SubtitleSyncPart
    {
        $all = array_values(array_unique([...$part->lines, ...$lines]));
        sort($all);

        return new SubtitleSyncPart($all, $part->factor, $part->offsetMs);
    }

    /**
     * The part without these lines.
     *
     * @param list<int> $lines
     */
    private static function withoutLines(SubtitleSyncPart $part, array $lines): SubtitleSyncPart
    {
        return new SubtitleSyncPart(array_values(array_diff($part->lines, $lines)), $part->factor, $part->offsetMs);
    }
}
