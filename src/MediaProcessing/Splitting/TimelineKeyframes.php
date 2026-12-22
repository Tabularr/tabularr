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
    /** What stands for the time of the cut in the reason {@see places()} gives, which the dialog writes as the row does. */
    public const string PLACE = '{cut}';

    /** How near the time it is asked for FFprobe starts a read in a file with no index, in seconds. */
    private const float SOUGHT_WITHIN = 1.0;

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

    /**
     * Whether an exact split cuts at each place between `$from` and `$to` seconds, as stretches of places
     * with one answer: from after the first time up to the second, why the run cuts the whole file on
     * keyframes for a cut there, or null where it cuts exactly, and where the file ends when no keyframe
     * follows the cut before that. {@see PLACE} stands in the reason for the cut's own time.
     *
     * Each answer is {@see ExactCutPoint::inRead()} on the packets the run reads for a cut there, which are
     * those of this read up to 15 seconds after the cut. A place whose packets this read does not hold is
     * left out, and the dialog reads again around it. The answer changes only where a keyframe comes into
     * the run's read or leaves it, so one place of each stretch is asked, and none between two keyframes so
     * near each other that every place there has both in reach.
     *
     * @param list<array{float, bool}> $packets As {@see times()} takes them.
     * @param float|null $readFrom Where the read was asked to start, or null for the file's first packet.
     * @param float|null $asked The place the packets were read around exactly as the run reads them, or null.
     * @param bool|null $indexed Whether a read of this file starts on a keyframe, as {@see startsOnAKeyframe()} told of an earlier one.
     * @return list<array{float, float, ?string, ?float}>
     */
    public static function places(array $packets, ?float $readFrom, float $readTo, float $from, float $to, ?float $asked = null, ?bool $indexed = null): array
    {
        if ($packets === []) {
            return [];
        }
        $reach = ExactCutter::REACH_SECONDS;
        $indexed ??= self::startsOnAKeyframe($packets, $readFrom);
        $last = max(array_map(static fn(array $packet): float => $packet[0], $packets));
        $edges = [$from, $to, $reach, $readTo - $reach, $last - $reach + 1.0, $last, ...($readFrom === null ? [] : [$readFrom + $reach]), ...($asked === null ? [] : [$asked - 0.001, $asked])];
        // Each keyframe with the latest time shown by a packet up to it, where a read that ends there stops.
        $keyframes = [];
        $latest = -INF;
        foreach ($packets as [$time, $isKeyframe]) {
            $latest = max($latest, $time);
            if ($isKeyframe) {
                $keyframes[] = [$time, $latest];
            }
        }
        $far = static fn(int $index): bool => !isset($keyframes[$index], $keyframes[$index + 1]) || $keyframes[$index + 1][0] - $keyframes[$index][0] > $reach - 2 * self::SOUGHT_WITHIN;
        foreach ($keyframes as $index => [$time, $latest]) {
            if ($far($index - 1) || $far($index)) {
                array_push($edges, $time, $latest - $reach, $time + $reach - self::SOUGHT_WITHIN, $time + $reach + self::SOUGHT_WITHIN);
            }
        }
        $edges = array_values(array_unique(array_map(static fn(float $edge): float => round($edge, 3), array_filter($edges, static fn(float $edge): bool => $edge >= $from && $edge <= $to)), SORT_REGULAR));
        sort($edges);

        $places = [];
        $current = null;
        foreach ($edges as $index => $edge) {
            $isAsked = $asked !== null && abs($edge - $asked) < 0.0005;
            $read = $isAsked ? $packets : self::readOfTheRun($edge, $packets, $readFrom, $readTo, $last, $indexed);
            if ($read === null || ($edge > $last && !$isAsked)) {
                continue;
            }
            $point = ExactCutPoint::inRead($edge, $read, $reach);
            $why = $point === null ? ExactCutPoint::why($edge, $read, (int) $reach, self::PLACE) : null;
            $end = $point !== null && $point->toTheEnd ? $point->nextKeyframe : null;
            $start = $edges[$index - 1] ?? round($edge - 0.001, 3);
            if ($current !== null && $current[1] === $start && $current[2] === $why && $current[3] === $end) {
                $current = [$current[0], $edge, $why, $end];
                continue;
            }
            if ($current !== null) {
                $places[] = $current;
            }
            $current = [$start, $edge, $why, $end];
        }

        return $current === null ? $places : [...$places, $current];
    }

    /**
     * Whether FFprobe starts a read of this file on the keyframe at or before the time it is asked for, as in
     * a file with an index, or on the packet there, as in an MPEG transport stream, or null when this read
     * does not tell: it was made from the file's first packet, or starts on a keyframe near that time.
     *
     * @param list<array{float, bool}> $packets
     */
    public static function startsOnAKeyframe(array $packets, ?float $readFrom): ?bool
    {
        if ($readFrom === null || $packets === []) {
            return null;
        }
        [$first, $isKeyframe] = $packets[0];

        return $isKeyframe ? ($first < $readFrom - self::SOUGHT_WITHIN ? true : null) : false;
    }

    /**
     * The packets the run reads for a cut at `$cut`, or null when this read does not tell.
     *
     * FFprobe stops at the first packet shown 15 seconds after the cut. It starts, in a file with an index,
     * on the keyframe at or before 15 seconds before the cut, so the run finds any keyframe before the
     * cut, and in one without, such as an MPEG transport stream, among the packets there, within
     * {@see SOUGHT_WITHIN} seconds.
     *
     * @param list<array{float, bool}> $packets
     * @return list<array{float, bool}>|null
     */
    private static function readOfTheRun(float $cut, array $packets, ?float $readFrom, float $readTo, float $last, ?bool $indexed): ?array
    {
        $reach = ExactCutter::REACH_SECONDS;
        $read = [];
        foreach ($packets as $packet) {
            if ($packet[0] >= $cut + $reach) {
                break;
            }
            $read[] = $packet;
        }
        $keyframes = array_map(static fn(array $packet): float => $packet[0], array_filter($read, static fn(array $packet): bool => $packet[1]));
        $holdsTheEnd = $cut + $reach <= $readTo || $last < $readTo - 1.0;
        if (!$holdsTheEnd && !array_any($keyframes, static fn(float $time): bool => $time >= $cut - ExactCutPoint::SAME_FRAME)) {
            return null;
        }
        $before = array_filter($keyframes, static fn(float $time): bool => $time < $cut - ExactCutPoint::SAME_FRAME);
        if ($indexed === true || ($readFrom === null && $cut <= $reach) || array_any($before, static fn(float $time): bool => $time >= $cut - $reach + self::SOUGHT_WITHIN)) {
            return $read;
        }
        $near = array_any($before, static fn(float $time): bool => $time >= $cut - $reach - self::SOUGHT_WITHIN);
        if ($near || $indexed === null || $cut - $reach < ($readFrom ?? 0.0)) {
            return null;
        }

        return array_values(array_filter($read, static fn(array $packet): bool => $packet[0] >= $cut - $reach));
    }
}
