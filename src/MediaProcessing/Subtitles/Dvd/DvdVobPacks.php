<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Dvd;

/**
 * Reads a DVD's VOB file pack by pack. A VOB is an MPEG program stream in packs of 2,048 bytes that
 * hold one packet each, and a navigation pack opens every unit of its video, half a second to a
 * second long, with the unit's place among the title set's VOB files and its start and end time.
 *
 * FFmpeg lists only the tracks it meets in the first few megabytes of such a file, which a subtitle
 * that starts after a minute of video is not among, and mkvmerge lists no subtitle of one at all, so
 * Tabularr reads the packs itself.
 */
final class DvdVobPacks
{
    public const int PACK_BYTES = 2048;

    /** How many bytes are read at once. */
    private const int CHUNK_BYTES = 512 * self::PACK_BYTES;

    /** The bytes at the start of a VOB that hold several units of its video, by which its place is found. */
    private const int OPENING_BYTES = 4 * self::CHUNK_BYTES;

    /** How many units of the packets' clock pass in a second. */
    private const int CLOCK = 90_000;

    /** How far a unit starts after the end of the one before it where the clock was set anew, rather than a unit lost, as FFmpeg decides it. */
    private const int CLOCK_JUMP = 10 * self::CLOCK;

    /**
     * The sectors, counted over the title set's VOB files, at which the units at the start of this
     * file say they lie, by the sector of this file that says it, or an empty list for a file that
     * holds no navigation pack.
     *
     * @param resource $vob
     * @return array<int, int>
     */
    public static function openingUnits($vob): array
    {
        rewind($vob);
        $bytes = (string) stream_get_contents($vob, self::OPENING_BYTES);
        $units = [];
        for ($at = 0; $at + self::PACK_BYTES <= strlen($bytes); $at += self::PACK_BYTES) {
            if (self::isNavigation($bytes, $at)) {
                $units[intdiv($at, self::PACK_BYTES)] = self::long($bytes, $at + 0x2D);
            }
        }

        return $units;
    }

    /**
     * Each pack of the subtitles asked for, in file order: the substream it belongs to, its bytes,
     * and, where a picture starts in it, that picture's time in milliseconds from the start of the
     * video. The clock of a VOB is set anew where another title starts, and the time goes on from
     * the end of the one before, as FFmpeg and mkvmerge write it. A pack before the first navigation
     * pack has no known time and is left out.
     *
     * @param resource $vob
     * @param list<int> $substreams
     * @return \Generator<int, array{int, string, ?int}>
     */
    public static function subtitles($vob, array $substreams): \Generator
    {
        rewind($vob);
        $wanted = array_fill_keys($substreams, true);
        $shift = null;
        $end = 0;
        while (($bytes = (string) stream_get_contents($vob, self::CHUNK_BYTES)) !== '') {
            $last = strlen($bytes) - self::PACK_BYTES;
            for ($at = 0; $at <= $last; $at += self::PACK_BYTES) {
                $kind = $bytes[$at + 17];
                if ($kind === "\xBB" && self::isNavigation($bytes, $at)) {
                    $start = self::long($bytes, $at + 0x39);
                    if ($shift === null) {
                        $shift = -$start;
                    } elseif ($start < $end || $start > $end + self::CLOCK_JUMP) {
                        $shift += $end - $start;
                    }
                    $end = self::long($bytes, $at + 0x3D);
                } elseif ($kind === "\xBD" && $shift !== null && substr($bytes, $at, 4) === "\0\0\1\xBA" && substr($bytes, $at + 14, 3) === "\0\0\1") {
                    $header = ord($bytes[$at + 22]);
                    $substream = ord($bytes[$at + 23 + $header]);
                    if (isset($wanted[$substream])) {
                        $at90k = (ord($bytes[$at + 21]) & 0x80) !== 0 && $header >= 5 ? self::time($bytes, $at + 23) : null;
                        yield [$substream, substr($bytes, $at, self::PACK_BYTES), $at90k === null ? null : max(0, intdiv($at90k + $shift, intdiv(self::CLOCK, 1000)))];
                    }
                }
            }
        }
    }

    private static function isNavigation(string $bytes, int $at): bool
    {
        return substr($bytes, $at, 4) === "\0\0\1\xBA" && substr($bytes, $at + 0x26, 7) === "\0\0\1\xBF\x03\xD4\0";
    }

    /** A packet's 33-bit time, whose bits lie between marker bits over five bytes. */
    private static function time(string $bytes, int $at): int
    {
        return ((ord($bytes[$at]) & 0x0E) << 29) | (ord($bytes[$at + 1]) << 22) | ((ord($bytes[$at + 2]) & 0xFE) << 14)
            | (ord($bytes[$at + 3]) << 7) | (ord($bytes[$at + 4]) >> 1);
    }

    private static function long(string $bytes, int $at): int
    {
        return (ord($bytes[$at]) << 24) | (ord($bytes[$at + 1]) << 16) | (ord($bytes[$at + 2]) << 8) | ord($bytes[$at + 3]);
    }
}
