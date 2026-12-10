<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Timing;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * Cuts a PGS subtitle, a Blu-ray `.sup` file of pictures, at a stretch of its video, so a part of
 * a split video gets the pictures of its own stretch, moved to start where the part starts.
 *
 * A `.sup` file is a list of segments, each `PG`, a presentation time and a decoding time in
 * 90 kHz ticks, a type, and a length. The segments come in display sets that each begin with a
 * presentation composition segment, which says how many pictures the screen shows from that
 * time on, and end with an end segment. A set that starts an epoch or is an acquisition point
 * carries every palette and picture it shows, and a normal set may lean on the sets of its epoch
 * before it.
 *
 * The cut keeps each display set whose time is in the stretch, with its times moved back by the
 * stretch's start. A picture on screen at the start, and any later set of the same epoch, needs
 * the sets of that epoch before the start, so those are kept too and shown at the part's first
 * moment, as the text cutter keeps a cue across a cut in both parts. Every byte but the times is
 * kept.
 *
 * {@see retime()} moves the display sets by a {@see SubtitleSyncChange} instead, in parts. Each set
 * that shows a picture starts a line, which holds it and the sets after it until the next picture,
 * so a picture's clear moves with it, and the sets before the first picture belong to the first
 * line. A line no part covers is taken out with its sets, which a later set of the same epoch may
 * lean on for its palette and pictures, and then the change is refused, because the picture could
 * not be drawn. A new composition replaces what is on screen, so a set of one part that would come
 * after the next part's first picture comes at that moment instead.
 */
final class PgsCutter
{
    private const int TICKS_PER_MS = 90;

    private const int HEADER = 13;

    private const int PRESENTATION_COMPOSITION = 0x16;

    private const int END = 0x80;

    private const int EPOCH_START = 0x80;

    private const int ACQUISITION_POINT = 0x40;

    /**
     * The bytes of the part's subtitle, or an empty string when no picture is on screen in the
     * stretch, or a failure for bytes that are not a PGS subtitle.
     *
     * @param int|null $untilMs The end of the stretch, or null for the rest of the file.
     * @return Result<string>
     */
    public function cut(string $bytes, int $fromMs, ?int $untilMs): Result
    {
        $sets = self::displaySets($bytes);
        if ($sets === null) {
            return Result::parsingFailure('The file is not a PGS subtitle.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }
        $from = $fromMs * self::TICKS_PER_MS;
        $until = $untilMs === null ? null : $untilMs * self::TICKS_PER_MS;

        $before = [];
        $inside = [];
        foreach ($sets as $set) {
            if ($set['pts'] < $from) {
                // Only the sets since the last one that carries everything it shows matter.
                if ($set['refresh']) {
                    $before = [];
                }
                $before[] = $set;
            } elseif ($until === null || $set['pts'] < $until) {
                $inside[] = $set;
            }
        }
        $last = $before === [] ? null : $before[array_key_last($before)];
        $shownAtStart = $last !== null && $last['objects'] > 0;
        $leansOnThem = $inside !== [] && !$inside[0]['refresh'] && $before !== [];
        $context = $shownAtStart || $leansOnThem ? $before : [];
        if ($inside === [] && !$shownAtStart) {
            return Result::successWithString('', 'No picture in the stretch.', LogLevel::Debug);
        }

        $out = '';
        foreach ($context as $set) {
            $out .= self::moved($set['bytes'], $from, true);
        }
        foreach ($inside as $set) {
            $out .= self::moved($set['bytes'], $from, false);
        }

        return Result::successWithString($out, 'Cut a PGS subtitle.', LogLevel::Debug);
    }

    /**
     * The bytes of the subtitle with each display set moved by the part of the change that covers
     * its line, or a failure for bytes that are not a PGS subtitle, for a change that takes out a
     * picture a kept set leans on, and for one that would show a picture before a picture of an
     * earlier part. A time moved before the start is zero.
     *
     * @return Result<string>
     */
    public function retime(string $bytes, SubtitleSyncChange $change): Result
    {
        $sets = self::displaySets($bytes);
        if ($sets === null) {
            return Result::parsingFailure('The file is not a PGS subtitle.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }
        $kept = [];
        $line = 0;
        $takenOutOfEpoch = null;
        foreach ($sets as $set) {
            $line += $set['objects'] > 0 ? 1 : 0;
            $number = max(1, $line);
            if ($set['refresh']) {
                $takenOutOfEpoch = null;
            }
            $part = $change->partIndexOf($number);
            if ($part === null) {
                $takenOutOfEpoch = $number;
                continue;
            }
            if (!$set['refresh'] && $takenOutOfEpoch !== null) {
                return self::refusedChange(sprintf('Picture %d leans on the palette and pictures of picture %d, which the change takes out.', $number, $takenOutOfEpoch));
            }
            $opens = $kept === [] || $kept[array_key_last($kept)]['line'] !== $number;
            $kept[] = ['set' => $set, 'line' => $number, 'part' => $part, 'opens' => $opens, 'pts' => self::movedTicks($set['pts'], $change->parts[$part])];
        }

        $earliest = [];
        foreach ($kept as $set) {
            if (!isset($earliest[$set['part']]) || $set['pts'] < $earliest[$set['part']][0]) {
                $earliest[$set['part']] = [$set['pts'], $set['line']];
            }
        }
        krsort($earliest);
        $after = [];
        $soonest = null;
        foreach ($earliest as $part => $first) {
            $after[$part] = $soonest;
            $soonest = $soonest === null || $first[0] < $soonest[0] ? $first : $soonest;
        }

        $out = '';
        foreach ($kept as $set) {
            $limit = $after[$set['part']];
            if ($limit !== null && $set['opens'] && $set['pts'] >= $limit[0]) {
                return self::refusedChange(sprintf('Picture %d would show before picture %d, so the parts would put the pictures out of order.', $limit[1], $set['line']));
            }
            $part = $change->parts[$set['part']];
            $latest = $limit === null ? PHP_INT_MAX : $limit[0];
            $out .= self::withTimes($set['set']['bytes'], static fn(int $ticks): int => min($latest, self::movedTicks($ticks, $part)));
        }

        return Result::successWithString($out, 'Retimed a PGS subtitle.', LogLevel::Debug);
    }

    /** A time in 90 kHz ticks moved by a part, and never before the start. */
    private static function movedTicks(int $ticks, SubtitleSyncPart $part): int
    {
        return max(0, (int) round($ticks * $part->factor) + $part->offsetMs * self::TICKS_PER_MS);
    }

    /** @return Result<never> */
    private static function refusedChange(string $reason): Result
    {
        return Result::invalidArgumentFailure($reason)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The display sets of the file in order, each with its time, whether it carries every
     * palette and picture it shows, how many pictures it shows, and its bytes, or null for bytes
     * that are not a PGS subtitle.
     *
     * @return list<array{pts: int, refresh: bool, objects: int, bytes: string}>|null
     */
    private static function displaySets(string $bytes): ?array
    {
        $length = strlen($bytes);
        if ($length < self::HEADER) {
            return null;
        }
        $sets = [];
        $current = null;
        for ($offset = 0; $offset < $length;) {
            if ($offset + self::HEADER > $length || substr($bytes, $offset, 2) !== 'PG') {
                return null;
            }
            $type = ord($bytes[$offset + 10]);
            $size = self::number($bytes, $offset + 11, 2);
            $end = $offset + self::HEADER + $size;
            if ($end > $length) {
                return null;
            }
            $segment = substr($bytes, $offset, $end - $offset);
            if ($type === self::PRESENTATION_COMPOSITION) {
                if ($current !== null) {
                    $sets[] = $current;
                }
                // The composition's state is its eighth byte, and the count of pictures its eleventh.
                $state = $size >= 8 ? ord($bytes[$offset + self::HEADER + 7]) : 0;
                $current = [
                    'pts' => self::number($bytes, $offset + 2, 4),
                    'refresh' => ($state & (self::EPOCH_START | self::ACQUISITION_POINT)) !== 0,
                    'objects' => $size >= 11 ? ord($bytes[$offset + self::HEADER + 10]) : 0,
                    'bytes' => $segment,
                ];
            } elseif ($current !== null) {
                $current['bytes'] .= $segment;
            }
            if ($type === self::END && $current !== null) {
                $sets[] = $current;
                $current = null;
            }
            $offset = $end;
        }
        if ($current !== null) {
            $sets[] = $current;
        }

        return $sets === [] ? null : $sets;
    }

    /** The set's bytes with each segment's times moved back by `$from`, or to zero when `$atStart`. */
    private static function moved(string $set, int $from, bool $atStart): string
    {
        return self::withTimes($set, static fn(int $ticks): int => $atStart ? 0 : max(0, $ticks - $from));
    }

    /**
     * The set's bytes with each segment's presentation and decoding time given by `$time`, and
     * no decoding time after its presentation time.
     *
     * @param \Closure(int): int $time A time in 90 kHz ticks, to the new time.
     */
    private static function withTimes(string $set, \Closure $time): string
    {
        $length = strlen($set);
        for ($offset = 0; $offset + self::HEADER <= $length; $offset += self::HEADER + self::number($set, $offset + 11, 2)) {
            $presentation = $time(self::number($set, $offset + 2, 4));
            $set = substr_replace($set, pack('N', $presentation), $offset + 2, 4);
            $decoding = self::number($set, $offset + 6, 4);
            // A decoding time of zero is how most files say they give none, and it stays zero.
            if ($decoding !== 0) {
                $set = substr_replace($set, pack('N', min($presentation, $time($decoding))), $offset + 6, 4);
            }
        }

        return $set;
    }

    private static function number(string $bytes, int $offset, int $width): int
    {
        $value = 0;
        for ($index = 0; $index < $width; $index++) {
            $value = ($value << 8) | ord($bytes[$offset + $index]);
        }

        return $value;
    }
}
