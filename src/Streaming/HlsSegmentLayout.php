<?php

declare(strict_types=1);

namespace App\Streaming;

/**
 * Where every segment of an HLS session starts, known before the first segment is encoded.
 *
 * The player reads the playlist once, so its segment times are the timeline it seeks on for
 * the whole session. A layout makes those times true: each start is a keyframe the encode
 * cuts at, so a seek fetches the segment that holds the requested time.
 */
final readonly class HlsSegmentLayout
{
    /** The grid a re-encode forces its keyframes onto, in seconds. */
    public const int GRID_SECONDS = 4;

    /** Opens the line of a saved layout that says it is of an MP4. */
    private const string MP4_MARK = 'mp4';

    /** The `-hls_time` that cuts at every keyframe, as any real gap between two is longer. */
    private const string EVERY_KEYFRAME = '0.01';

    /** Keyframes that average closer together than this are cut in groups rather than at each one. */
    private const float CLOSE_KEYFRAME_SECONDS = 1.0;

    /** Uneven keyframes that average closer together than this have no layout. */
    private const float DENSE_KEYFRAME_SECONDS = 0.5;

    /** The most that the decoding of a keyframe is taken to come before the time it is shown. */
    private const float MOST_DECODE_LEAD_SECONDS = 1.0;

    /** The units a cut must hold a whole number of: ffmpeg's microseconds and a segment's clock. */
    private const array CUT_CLOCKS = [1000000, 90000];

    /**
     * @param list<float> $starts ascending segment start times, the first one 0.0
     * @param list<float>|null $seeks where ffmpeg opens an MP4 for each segment, null for any other file
     * @param string $cutSeconds the `-hls_time` an MP4 is cut with
     * @param float $earlyUntil the last start in an MP4 whose picture is decoded before 0
     * @param float $leadIn how long before 0 an MP4's first picture is
     * @param list<float|null> $decodes for each start of an MP4, a time after the keyframe before it is
     *     decoded and before its own is, which an output seek stops at, null where there is none
     */
    private function __construct(
        public array $starts,
        public float $duration,
        private ?array $seeks = null,
        private string $cutSeconds = self::EVERY_KEYFRAME,
        private float $earlyUntil = 0.0,
        private float $leadIn = 0.0,
        private array $decodes = [],
    ) {}

    /**
     * One segment per keyframe interval of a stream-copied video.
     *
     * The first keyframe opens segment 0 rather than cutting it, so it is not a boundary.
     * Keyframes at or past the end of the file are dropped. Null when nothing is left.
     *
     * @param list<float> $keyframes ascending keyframe times in seconds
     */
    public static function fromKeyframes(array $keyframes, float $duration): ?self
    {
        if ($duration <= 0.0 || $keyframes === []) {
            return null;
        }
        $starts = [0.0];
        foreach (array_slice($keyframes, 1) as $time) {
            if ($time > end($starts) && $time < $duration) {
                $starts[] = $time;
            }
        }

        return new self($starts, $duration);
    }

    /**
     * The segments of a stream-copied MP4, one for each gap between two keyframes.
     *
     * Keyframes less than a second apart would make thousands of tiny segments. When they are
     * evenly spaced, as in a video of keyframes alone, a segment holds as many gaps as make
     * {@see GRID_SECONDS} and a cut that is a whole number in both of {@see CUT_CLOCKS}, so a run
     * of ffmpeg from any segment cuts at the same keyframes. Null when there is no such cut, or
     * when nothing is left before the end of the file.
     */
    public static function fromMp4(Mp4Keyframes $keyframes, float $duration): ?self
    {
        if ($duration <= 0.0 || $keyframes->times === []) {
            return null;
        }
        $step = 1;
        $cut = self::EVERY_KEYFRAME;
        $gap = $keyframes->averageGap();
        if ($gap !== null && $gap < self::CLOSE_KEYFRAME_SECONDS) {
            $group = self::evenGroup($keyframes);
            if ($group === null && $gap < self::DENSE_KEYFRAME_SECONDS) {
                return null;
            }
            [$step, $cut] = $group ?? [$step, $cut];
        }
        $starts = [0.0];
        $seeks = [$keyframes->seeks[0]];
        $decodes = [null];
        for ($i = $step, $count = count($keyframes->times); $i < $count; $i += $step) {
            $time = $keyframes->times[$i];
            if ($time > end($starts) && $time < $duration) {
                $starts[] = $time;
                $seeks[] = $keyframes->seeks[$i];
                // Halfway back to the keyframe before, which B-frames delay the decoding of by less.
                $decodes[] = $time - min(self::MOST_DECODE_LEAD_SECONDS, ($time - $keyframes->times[$i - 1]) / 2);
            }
        }

        return new self($starts, $duration, $seeks, $cut, $keyframes->earlyUntil, max(0.0, -$keyframes->times[0]), $decodes);
    }

    /**
     * How many evenly spaced keyframes one segment holds, and the `-hls_time` of that many gaps.
     *
     * The muxer measures every cut from the first packet of its run, so the video has to start at
     * 0, where the sound starts at the earliest.
     *
     * @return array{positive-int, string}|null
     */
    private static function evenGroup(Mp4Keyframes $keyframes): ?array
    {
        $gap = $keyframes->evenGapTicks;
        if ($gap === null || $gap < 1 || $keyframes->times[0] !== 0.0) {
            return null;
        }
        $scale = $keyframes->timescale;
        $least = max(1, (int) ceil(self::GRID_SECONDS * $scale / $gap));
        for ($step = $least; $step <= 2 * $least; $step++) {
            $ticks = $step * $gap;
            $whole = array_filter(self::CUT_CLOCKS, static fn(int $clock): bool => $ticks % $scale * $clock % $scale === 0);
            if (count($whole) === count(self::CUT_CLOCKS)) {
                return [$step, sprintf('%.6f', $ticks / $scale)];
            }
        }

        return null;
    }

    /** One segment per {@see GRID_SECONDS}, for an encode that forces its keyframes there. */
    public static function grid(float $duration): ?self
    {
        if ($duration <= 0.0) {
            return null;
        }
        $starts = [];
        for ($time = 0; $time < $duration; $time += self::GRID_SECONDS) {
            $starts[] = (float) $time;
        }

        return new self($starts, $duration);
    }

    /**
     * Reads a layout {@see serialize()} wrote, or null for text it did not write.
     */
    public static function parse(string $text): ?self
    {
        $lines = preg_split('/\r?\n/', trim($text)) ?: [];
        if (count($lines) < 2 || !is_numeric($lines[0])) {
            return null;
        }
        $duration = (float) $lines[0];
        $mark = explode(' ', $lines[1]);
        $isMp4 = $mark[0] === self::MP4_MARK;
        if ($isMp4 && (count($mark) !== 4 || count(array_filter(array_slice($mark, 1), is_numeric(...))) !== 3 || count($lines) < 3)) {
            return null;
        }
        $starts = [];
        $seeks = [];
        $decodes = [];
        foreach (array_slice($lines, $isMp4 ? 2 : 1) as $line) {
            $numbers = explode(' ', $line);
            if (!in_array(count($numbers), $isMp4 ? [2, 3] : [1], true) || count(array_filter($numbers, is_numeric(...))) !== count($numbers)) {
                return null;
            }
            $time = (float) $numbers[0];
            if (($starts === [] && $time !== 0.0) || ($starts !== [] && $time <= end($starts)) || $time >= $duration) {
                return null;
            }
            $starts[] = $time;
            $seeks[] = (float) ($numbers[1] ?? $numbers[0]);
            $decodes[] = isset($numbers[2]) ? (float) $numbers[2] : null;
        }

        return $isMp4 ? new self($starts, $duration, $seeks, $mark[1], (float) $mark[2], (float) $mark[3], $decodes) : new self($starts, $duration);
    }

    /**
     * The duration on the first line, then one segment start per line. A layout of an MP4 has a
     * line for its cut, its early starts, and its lead-in between them, and the seek after each
     * start, followed by the time an output seek stops at where there is one.
     */
    public function serialize(): string
    {
        $lines = [sprintf('%.6f', $this->duration)];
        if ($this->seeks !== null) {
            $lines[] = sprintf('%s %s %.6f %.6f', self::MP4_MARK, $this->cutSeconds, $this->earlyUntil, $this->leadIn);
        }
        foreach ($this->starts as $index => $start) {
            $decode = $this->decodes[$index] ?? null;
            $lines[] = sprintf('%.6f', $start) . ($this->seeks === null ? '' : sprintf(' %.6f', $this->seeks[$index]) . ($decode === null ? '' : sprintf(' %.6f', $decode)));
        }

        return implode("\n", $lines) . "\n";
    }

    /** How ffmpeg copies an MP4 from segment $index on, or null for any other file. */
    public function mp4Run(int $index): ?HlsMp4Run
    {
        if ($this->seeks === null) {
            return null;
        }
        $index = max(0, min($index, count($this->starts) - 1));

        return new HlsMp4Run(
            $index === 0 ? null : $this->seeks[$index],
            $this->starts[$index],
            $this->cutSeconds,
            $this->starts[$index] <= $this->earlyUntil,
            $index === 0 ? $this->leadIn : 0.0,
            $this->decodes[$index] ?? null,
        );
    }

    public function count(): int
    {
        return count($this->starts);
    }

    /** The start of segment $index, clamped to the layout. */
    public function startOf(int $index): float
    {
        return $this->starts[max(0, min($index, count($this->starts) - 1))];
    }

    /** How long segment $index plays. */
    public function durationOf(int $index): float
    {
        $index = max(0, min($index, count($this->starts) - 1));
        $end = $this->starts[$index + 1] ?? $this->duration;

        return $end - $this->starts[$index];
    }

    /** The segment that holds $time, by binary search. */
    public function indexAt(float $time): int
    {
        $low = 0;
        $high = count($this->starts) - 1;
        while ($low < $high) {
            $middle = intdiv($low + $high + 1, 2);
            if ($this->starts[$middle] <= $time) {
                $low = $middle;
            } else {
                $high = $middle - 1;
            }
        }

        return $low;
    }
}
