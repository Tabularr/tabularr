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

    /**
     * @param list<float> $starts ascending segment start times, the first one 0.0
     */
    private function __construct(
        public array $starts,
        public float $duration,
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
        $starts = [];
        foreach (array_slice($lines, 1) as $line) {
            if (!is_numeric($line)) {
                return null;
            }
            $time = (float) $line;
            if (($starts === [] && $time !== 0.0) || ($starts !== [] && $time <= end($starts)) || $time >= $duration) {
                return null;
            }
            $starts[] = $time;
        }

        return new self($starts, $duration);
    }

    /** The duration on the first line, then one segment start per line. */
    public function serialize(): string
    {
        $lines = [sprintf('%.6f', $this->duration)];
        foreach ($this->starts as $start) {
            $lines[] = sprintf('%.6f', $start);
        }

        return implode("\n", $lines) . "\n";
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
