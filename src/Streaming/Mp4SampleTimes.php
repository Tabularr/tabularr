<?php

declare(strict_types=1);

namespace App\Streaming;

/**
 * Works out when each keyframe of an MP4's video track is shown, as ffmpeg's MP4 reader does.
 *
 * The stts table gives each frame a decode time through the length of the frames before it, and
 * the ctts table says how long after that the frame is shown. The edit list then picks the part
 * that plays. ffmpeg starts it at the last keyframe shown at or before its start, gives the first
 * frame shown inside it the time 0 plus the delay, and goes on past its end to the keyframe the
 * last frames need.
 *
 * Both tables count frames in runs, so the walk goes from run to run and its cost follows the
 * size of the tables rather than the number of frames they claim to hold.
 */
final class Mp4SampleTimes
{
    /** A longer frame than this is a wrong number, which ffmpeg replaces with a guess of its own. */
    private const int MAX_FRAME_TICKS = 4294967295 - 480000;

    /** A longer way than this from decoding to showing a frame makes ffmpeg drop the ctts table. */
    private const int MAX_OFFSET_TICKS = 1 << 28;

    /** How far past a keyframe a seek names, when the next one is not closer. */
    private const float SEEK_MARGIN_SECONDS = 0.05;

    /**
     * The keyframes the part plays, or null for tables this class or ffmpeg cannot follow.
     *
     * @param array{type: string, start: int, size: int} $stts
     * @param array{type: string, start: int, size: int}|null $ctts
     * @param non-empty-list<int> $numbers the keyframes' frame numbers, ascending
     * @param positive-int $timescale
     */
    public static function keyframes(Mp4BoxReader $reader, array $stts, ?array $ctts, int $samples, array $numbers, ?Mp4Edit $edit, int $timescale): ?Mp4Keyframes
    {
        $shown = [];
        $offsets = [];
        $next = 0;
        $listed = count($numbers);
        $firstDecode = null;
        $earliest = null;
        $past = 0;
        $runs = self::runs($reader, $stts, $ctts, $samples);
        foreach ($runs as ['first' => $first, 'count' => $count, 'decode' => $decode, 'delta' => $delta, 'offset' => $offset]) {
            $from = 0;
            while ($next < $listed && $numbers[$next] < $first + $count) {
                $at = $numbers[$next++] - $first;
                $decoded = $decode + $at * $delta;
                $time = $decoded + $offset;
                if ($edit !== null) {
                    if ($decoded <= $edit->start && $time <= $edit->start) {
                        // The part starts at this keyframe or at a later one.
                        $shown = $offsets = [];
                        $firstDecode = $earliest = null;
                        $past = 0;
                        $from = $at;
                    }
                    if ($past >= ($ctts === null ? 1 : 2)) {
                        continue;
                    }
                    $past += $time + $delta >= $edit->end() ? 1 : 0;
                }
                $shown[] = $time;
                $offsets[] = $offset;
            }
            if ($edit === null) {
                continue;
            }
            // The times inside a run rise evenly, so its first frame in the part is its earliest.
            $start = $decode + $offset;
            if ($start + $from * $delta < $edit->start) {
                $from = $delta > 0 ? intdiv($edit->start - $start + $delta - 1, $delta) : $count;
            }
            if ($from < $count && $edit->holds($start + $from * $delta)) {
                $firstDecode ??= $decode + $from * $delta;
                $earliest = min($earliest ?? PHP_INT_MAX, $start + $from * $delta);
            }
        }
        $shift = $runs->getReturn();
        if ($shift === null || $shown === [] || $reader->failure() !== null || ($edit !== null && $firstDecode === null)) {
            return null;
        }
        $correction = $edit === null ? 0 : $earliest - $firstDecode;
        $move = $edit === null ? 0 : $edit->delay - $firstDecode - max(0, $correction);

        return self::timed($shown, $offsets, $move, $correction, $shift, $timescale);
    }

    /**
     * Turns ticks into the keyframes' times and the seeks that find them.
     *
     * ffmpeg's reader takes the last keyframe whose decode time, moved by the correction, is at or
     * before the seek. For an HEVC keyframe that opens a group of pictures shown before it, it also
     * wants the seek past the keyframe's own time, so a seek goes there when that is still before
     * the next keyframe.
     *
     * @param list<int> $shown
     * @param list<int> $offsets one for each time shown
     * @param positive-int $timescale
     */
    private static function timed(array $shown, array $offsets, int $move, int $correction, int $shift, int $timescale): Mp4Keyframes
    {
        $times = [];
        $seeks = [];
        $earlyUntil = 0.0;
        $count = count($shown);
        $gap = $count > 1 ? $shown[1] - $shown[0] : null;
        for ($i = 0; $i < $count; $i++) {
            $time = $shown[$i] + $move;
            $times[] = (float) ($time / $timescale);
            if ($time - $offsets[$i] - $shift < 0) {
                $earlyUntil = max(0.0, $times[$i]);
            }
            $earliest = $time - $offsets[$i] + $correction;
            $latest = $i + 1 < $count ? $shown[$i + 1] + $move - $offsets[$i + 1] + $correction : PHP_INT_MAX;
            $wanted = max($earliest, $time + $correction + $shift);
            $wanted = $wanted < $latest ? $wanted : $earliest;
            $seeks[] = (float) (($wanted + min(self::SEEK_MARGIN_SECONDS * $timescale, ($latest - $wanted) / 2)) / $timescale);
            if ($i > 0 && $shown[$i] - $shown[$i - 1] !== $gap) {
                $gap = null;
            }
        }

        return new Mp4Keyframes($times, $seeks, $earlyUntil, $gap, $timescale);
    }

    /**
     * Yields stretches of frames that share one length and one offset, with the decode time of the
     * first of each, and returns how far ffmpeg moves the decode times for offsets below zero, or
     * null for a table it cannot follow.
     *
     * @param array{type: string, start: int, size: int} $stts
     * @param array{type: string, start: int, size: int}|null $ctts
     * @return \Generator<int, array{first: int, count: int, decode: int, delta: int, offset: int}, mixed, int|null>
     */
    private static function runs(Mp4BoxReader $reader, array $stts, ?array $ctts, int $samples): \Generator
    {
        $lengthEntries = $reader->tableEntries($stts, 4, 2);
        $offsetEntries = $ctts === null ? 0 : $reader->tableEntries($ctts, 4, 2);
        if ($lengthEntries === null || $lengthEntries < 1 || $offsetEntries === null) {
            return null;
        }
        $lengths = $reader->tablePairs($stts['start'] + 8, $lengthEntries);
        $offsetRuns = $ctts === null ? new \EmptyIterator() : $reader->tablePairs($ctts['start'] + 8, $offsetEntries);
        $shift = 0;
        $sample = 0;
        $decode = 0;
        $lengthLeft = $offsetLeft = 0;
        $delta = $offset = 0;
        while ($sample < $samples) {
            if ($lengthLeft === 0) {
                if (!$lengths->valid()) {
                    return null;
                }
                [$count, $delta] = $lengths->current();
                $lengths->next();
                $lengthEntries--;
                if ($delta > self::MAX_FRAME_TICKS) {
                    return null;
                }
                // ffmpeg gives every frame past the table the last length, and never leaves an entry of no frames.
                $lengthLeft = $lengthEntries === 0 || $count === 0 ? $samples - $sample : $count;
            }
            while ($offsetLeft === 0 && $offsetEntries > 0) {
                if (!$offsetRuns->valid()) {
                    return null;
                }
                [$count, $offset] = $offsetRuns->current();
                $offsetRuns->next();
                $offsetEntries--;
                $offset = $offset > 0x7FFFFFFF ? $offset - 0x100000000 : $offset;
                if (abs($offset) > self::MAX_OFFSET_TICKS) {
                    return null;
                }
                // A count with the top bit set is below zero to ffmpeg, which skips the entry.
                $offsetLeft = $count > 0x7FFFFFFF ? 0 : $count;
                if ($offsetLeft > 0 && $offsetEntries > 1) {
                    $shift = max($shift, -$offset);
                }
            }
            if ($offsetLeft === 0) {
                // Frames past the table are shown when they are decoded.
                if ($shift > 0) {
                    return null;
                }
                $offset = 0;
                $offsetLeft = $samples - $sample;
            }
            $count = min($lengthLeft, $offsetLeft, $samples - $sample);
            yield ['first' => $sample, 'count' => $count, 'decode' => $decode, 'delta' => $delta, 'offset' => $offset];
            $sample += $count;
            $decode += $count * $delta;
            $lengthLeft -= $count;
            $offsetLeft -= $count;
        }

        return $shift;
    }
}
