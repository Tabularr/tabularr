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
 * re-encoded: each frame shown before the cut and decoded after the first packet shown at or after
 * it, and each frame shown after the earliest of those. The copy keeps every packet shown before
 * the earliest frame re-encoded, and each of them is decoded from packets the copy keeps too.
 *
 * Times are in seconds from the start of the video stream, as {@see SplitCutFinder} reads a
 * keyframe.
 */
final readonly class ExactCutPoint
{
    /** How far apart two times may be and still name the same frame, in seconds. */
    public const float SAME_FRAME = 0.0005;

    /** How long before a cut the frames that end the part before it are kept, in seconds. */
    private const float END_SECONDS = 1.0;

    /**
     * @param float $frame The time of the frame at the cut, which starts the part after it.
     * @param float $nextKeyframe The first keyframe at or after that frame, where the copy of the part after it starts.
     * @param int $headFrames The frames from the frame at the cut to that keyframe, re-encoded at the start of the part after it.
     * @param float $tailFrom The time of the first frame re-encoded at the end of the part before, or the frame at the cut when none is.
     * @param int $tailFrames The frames re-encoded at the end of the part before.
     * @param float $keyframeBefore The last keyframe shown before all that is re-encoded, which every one of those frames is decoded from.
     * @param bool $toTheEnd Whether no keyframe follows the frame at the cut before the file ends,
     *        so the part after it is re-encoded to the end and nothing of it is copied, and
     *        `$nextKeyframe` is where the file's last frame ends.
     * @param float|null $frameBefore The time of the last frame before the cut, which ends the part before it, or null when it is not known.
     * @param list<float> $lastFrames The times of the frames of the last second before the cut, in order, or of the last one alone where none is that near.
     */
    public function __construct(
        public float $frame,
        public float $nextKeyframe,
        public int $headFrames,
        public float $tailFrom,
        public int $tailFrames,
        public float $keyframeBefore,
        public bool $toTheEnd = false,
        public ?float $frameBefore = null,
        public array $lastFrames = [],
    ) {}

    /**
     * The exact cut at `$cut`, or null when the packets read near it hold no frame at or after it,
     * no keyframe before it, or no keyframe at or after that frame in a file that goes on past them.
     * In a file that ends within the packets read, as `$endOfFile` says, a cut after the last
     * keyframe re-encodes the part after it to the end.
     *
     * @param list<array{float, bool}> $packets Each video packet near the cut in decoding order,
     *        its time and whether it is a keyframe.
     */
    public static function at(float $cut, array $packets, bool $endOfFile = false): ?self
    {
        $times = array_map(static fn(array $packet): float => $packet[0], $packets);
        $frame = self::firstFrom($times, $cut);
        if ($frame === null) {
            return null;
        }
        $keyframes = array_map(static fn(array $packet): float => $packet[0], array_values(array_filter($packets, static fn(array $packet): bool => $packet[1])));
        $next = self::firstFrom($keyframes, $frame);
        $before = array_values(array_filter(array_keys($packets), static fn(int $index): bool => $packets[$index][1] && $packets[$index][0] < $frame - self::SAME_FRAME));
        if (($next === null && !$endOfFile) || $before === []) {
            return null;
        }
        $toTheEnd = $next === null;
        if ($next === null) {
            // The part after the cut is re-encoded to the end, which is one frame past the last.
            $sorted = $times;
            sort($sorted);
            $step = count($sorted) > 1 ? ($sorted[count($sorted) - 1] - $sorted[0]) / (count($sorted) - 1) : 0.0;
            $next = round($sorted[count($sorted) - 1] + $step, 3);
        }
        // In decoding order from the last keyframe shown before the frame at the cut, the packets up to
        // the first one shown at or after the cut need no frame past it. Every frame shown before the
        // cut and decoded after that packet is re-encoded, and so is every frame shown after the
        // earliest of them, so the copy keeps only frames shown before all that is re-encoded.
        $from = array_slice($times, $before[count($before) - 1]);
        $kept = count($from);
        foreach ($from as $count => $time) {
            if ($time >= $frame - self::SAME_FRAME) {
                $kept = $count;
                break;
            }
        }
        $reencoded = array_filter(array_slice($from, $kept), static fn(float $time): bool => $time < $frame - self::SAME_FRAME);
        $tailFrom = $reencoded === [] ? $frame : min($reencoded);
        $unique = array_values(array_unique(array_map(static fn(float $time): string => sprintf('%.4f', $time), $times)));
        $count = static fn(float $from, float $to): int => count(array_filter($unique, static fn(string $time): bool => (float) $time >= $from - self::SAME_FRAME && (float) $time < $to - self::SAME_FRAME));

        $earlier = array_filter($keyframes, static fn(float $time): bool => $time < $tailFrom - self::SAME_FRAME);
        $shownBefore = array_values(array_filter(array_map(floatval(...), $unique), static fn(float $time): bool => $time < $frame - self::SAME_FRAME));
        sort($shownBefore);
        $frameBefore = array_last($shownBefore);
        $lastFrames = array_values(array_filter($shownBefore, static fn(float $time): bool => $time >= min($frameBefore, $frame - self::END_SECONDS)));

        return new self($frame, $next, $count($frame, $next), $tailFrom, $count($tailFrom, $frame), $earlier === [] ? $packets[$before[0]][0] : max($earlier), $toTheEnd, $frameBefore, $lastFrames);
    }

    /**
     * The exact cut at `$cut` from the packets read within `$reach` seconds of it, or null where the run
     * cuts the file on keyframes, as {@see why()} says. Packets that stop well short of the read's end are
     * the end of the file.
     *
     * @param list<array{float, bool}> $packets As {@see at()} takes them.
     */
    public static function inRead(float $cut, array $packets, float $reach): ?self
    {
        $last = $packets === [] ? $cut : max(array_map(static fn(array $packet): float => $packet[0], $packets));

        return self::at($cut, $packets, $last < $cut + $reach - 1.0);
    }

    /**
     * The byte of the file the part after the cut at `$frame` starts at, or null when the places of the
     * packets near it do not tell what stands before it. In a file of several tracks they tell only
     * where another track's bytes stand between the video's packets, because an MP4 can hold each track
     * whole, one after the other, and a place in its video then says nothing of the sound of a part.
     *
     * @param list<array{float, bool}> $packets As {@see at()} takes them.
     * @param list<array{int, int}|null> $places The byte place and the size of each packet, in the same order.
     */
    public static function placeOf(float $frame, array $packets, array $places, int $streamCount): ?int
    {
        $place = null;
        $between = $streamCount === 1;
        foreach ($packets as $index => [$time]) {
            $at = $places[$index] ?? null;
            if ($at === null) {
                return null;
            }
            $before = $index === 0 ? null : $places[$index - 1] ?? null;
            $between = $between || ($before !== null && $before[0] + $before[1] !== $at[0]);
            if ($time >= $frame - self::SAME_FRAME && ($place === null || $at[0] < $place)) {
                $place = $at[0];
            }
        }

        return $between ? $place : null;
    }

    /**
     * Why the packets read near `$cut` allow no exact cut, as the end of a sentence, such as "because
     * no keyframe lies within 15 seconds after the cut at 22:05.4", for a cut {@see at()} answers
     * null for.
     *
     * @param list<array{float, bool}> $packets
     */
    public static function why(float $cut, array $packets, int $reach, string $at): string
    {
        $before = array_filter($packets, static fn(array $packet): bool => $packet[1] && $packet[0] < $cut - self::SAME_FRAME);

        return $before === []
            ? sprintf('because no keyframe lies within %d seconds before the cut at %s', $reach, $at)
            : sprintf('because no keyframe lies within %d seconds after the cut at %s', $reach, $at);
    }

    /** The seconds re-encoded at the start of the part after the cut, from the cut to the next keyframe. */
    public function headSeconds(): float
    {
        return max(0.0, $this->nextKeyframe - $this->frame);
    }

    /** The seconds re-encoded at the end of the part before the cut. */
    public function tailSeconds(): float
    {
        return max(0.0, $this->frame - $this->tailFrom);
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
