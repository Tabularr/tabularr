<?php

declare(strict_types=1);

namespace App\MediaProcessing\Splitting;

/**
 * Where an exact cut divides the video, worked out from the packets near the cut, so the part
 * after it starts on the frame at the cut and the part before it ends on the frame before.
 *
 * A part copied without re-encoding can only start on a keyframe, so the frames from the frame at
 * the cut to the next keyframe are re-encoded and joined to the copied rest, which starts on that
 * keyframe. Its leading pictures, which a keyframe of an open group of pictures shows before
 * itself, are left out of the copy, because the re-encoded frames show them. The part before the
 * cut is copied up to the frames whose pictures need a frame at or after the cut, such as a
 * B-frame shown before the cut and decoded after a frame shown after it, and only those few are
 * re-encoded. The copy keeps, in decoding order, the longest run of packets from the keyframe
 * before the cut that shows nothing at or after the cut nor after a frame it leaves behind, so
 * every packet the copy keeps is shown before every frame that is re-encoded.
 *
 * Times are in seconds from the start of the video stream, as {@see SplitCutFinder} reads a
 * keyframe.
 */
final readonly class ExactCutPoint
{
    /** How far apart two times may be and still name the same frame, in seconds. */
    public const float SAME_FRAME = 0.0005;

    /**
     * @param float $frame The time of the frame at the cut, which starts the part after it.
     * @param float $nextKeyframe The first keyframe at or after that frame, where the copy of the part after it starts.
     * @param int $headFrames The frames from the frame at the cut to that keyframe, re-encoded at the start of the part after it.
     * @param float $tailFrom The time of the first frame re-encoded at the end of the part before, or the frame at the cut when none is.
     * @param int $tailFrames The frames re-encoded at the end of the part before.
     */
    public function __construct(
        public float $frame,
        public float $nextKeyframe,
        public int $headFrames,
        public float $tailFrom,
        public int $tailFrames,
    ) {}

    /**
     * The exact cut at `$cut`, or null when the packets read near it hold no frame at or after it,
     * no keyframe at or after that frame, or no keyframe before it, which an exact cut needs.
     *
     * @param list<array{float, bool}> $packets Each video packet near the cut in decoding order,
     *        its time and whether it is a keyframe.
     */
    public static function at(float $cut, array $packets): ?self
    {
        $times = array_map(static fn(array $packet): float => $packet[0], $packets);
        $frame = self::firstFrom($times, $cut);
        if ($frame === null) {
            return null;
        }
        $keyframes = array_map(static fn(array $packet): float => $packet[0], array_values(array_filter($packets, static fn(array $packet): bool => $packet[1])));
        $next = self::firstFrom($keyframes, $frame);
        $before = array_values(array_filter(array_keys($packets), static fn(int $index): bool => $packets[$index][1] && $packets[$index][0] < $frame - self::SAME_FRAME));
        if ($next === null || $before === []) {
            return null;
        }
        // In decoding order from the last keyframe shown before the frame at the cut.
        $from = array_slice($times, $before[count($before) - 1]);
        $kept = 0;
        $shownBefore = -INF;
        foreach ($from as $count => $time) {
            if ($time >= $frame - self::SAME_FRAME) {
                break;
            }
            $shownBefore = max($shownBefore, $time);
            $left = array_filter(array_slice($from, $count + 1), static fn(float $later): bool => $later < $frame - self::SAME_FRAME);
            if ($left === [] || $shownBefore < min($left)) {
                $kept = $count + 1;
            }
        }
        $reencoded = array_filter(array_slice($from, $kept), static fn(float $time): bool => $time < $frame - self::SAME_FRAME);
        $tailFrom = $reencoded === [] ? $frame : min($reencoded);
        $unique = array_values(array_unique(array_map(static fn(float $time): string => sprintf('%.4f', $time), $times)));
        $count = static fn(float $from, float $to): int => count(array_filter($unique, static fn(string $time): bool => (float) $time >= $from - self::SAME_FRAME && (float) $time < $to - self::SAME_FRAME));

        return new self($frame, $next, $count($frame, $next), $tailFrom, $count($tailFrom, $frame));
    }

    /** The seconds this cut re-encodes, before it and after it. */
    public function reencodedSeconds(): float
    {
        return max(0.0, $this->nextKeyframe - $this->tailFrom);
    }

    /** @param list<float> $times */
    private static function firstFrom(array $times, float $from): ?float
    {
        $found = null;
        foreach ($times as $time) {
            if ($time >= $from - self::SAME_FRAME && ($found === null || $time < $found)) {
                $found = $time;
            }
        }

        return $found;
    }
}
