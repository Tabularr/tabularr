<?php

declare(strict_types=1);

namespace App\MediaProcessing\Splitting;

/**
 * What the timeline dialog draws near a cut, from one read of the video packets there: the
 * keyframes, and for each frame how far back an exact cut at it re-encodes.
 *
 * An exact cut re-encodes the frames from the cut to the next keyframe, and also the few frames
 * before the cut that need a frame past it, as {@see ExactCutPoint} says. The dialog moves a cut
 * without asking the server again, so it gets the answer for every frame at once, worked out in one
 * pass over the packets, where asking {@see ExactCutPoint::at()} for each frame would read all of
 * them again every time.
 */
final readonly class TimelineKeyframes
{
    /**
     * The keyframes shown between `$from` and `$to` seconds, in order.
     *
     * @param list<array{float, bool}> $packets Each video packet in decoding order, its time and whether it is a keyframe.
     * @return list<float>
     */
    public static function times(array $packets, float $from, float $to): array
    {
        $times = [];
        foreach ($packets as [$time, $isKeyframe]) {
            if ($isKeyframe && $time >= max(0.0, $from) && $time <= $to) {
                $times[] = $time;
            }
        }
        sort($times);

        return array_values(array_unique($times, SORT_REGULAR));
    }

    /**
     * Each frame shown between `$from` and `$to` seconds, in order, with the time of the first frame
     * an exact cut at it re-encodes before it, or its own time when it re-encodes none.
     *
     * @param list<array{float, bool}> $packets As {@see times()} takes them.
     * @return list<array{float, float}>
     */
    public static function reencodedFrom(array $packets, float $from, float $to): array
    {
        // The earliest time shown by a packet or by any packet decoded after it.
        $earliest = [];
        $least = INF;
        for ($index = count($packets) - 1; $index >= 0; $index--) {
            $least = min($least, $packets[$index][0]);
            $earliest[$index] = $least;
        }
        $keyframes = array_keys(array_filter($packets, static fn(array $packet): bool => $packet[1]));
        $frames = array_values(array_unique(array_filter(
            array_map(static fn(array $packet): float => $packet[0], $packets),
            static fn(float $time): bool => $time >= max(0.0, $from) && $time <= $to,
        ), SORT_REGULAR));
        sort($frames);

        $answer = [];
        foreach ($frames as $frame) {
            $before = null;
            foreach ($keyframes as $index) {
                if ($packets[$index][0] < $frame - ExactCutPoint::SAME_FRAME) {
                    $before = $index;
                }
            }
            $first = $frame;
            for ($index = $before ?? count($packets); $index < count($packets); $index++) {
                if ($packets[$index][0] >= $frame - ExactCutPoint::SAME_FRAME) {
                    $first = $earliest[$index] < $frame - ExactCutPoint::SAME_FRAME ? $earliest[$index] : $frame;
                    break;
                }
            }
            $answer[] = [$frame, $first];
        }

        return $answer;
    }
}
