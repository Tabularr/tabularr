<?php

declare(strict_types=1);

namespace Tests\Support\Streaming;

/**
 * Assembles small MP4 files box by box for the keyframe index tests.
 *
 * Each file has an audio track before its video track, as some programs write them, so a reader
 * that takes the first track it meets finds no keyframes at the right times. The video has
 * a time scale of 24000 and the movie one of 1000, so a mistake between the two shows.
 */
final class Mp4Fixture
{
    public const int TIMESCALE = 24000;

    /** The length of a frame at 23.976 frames a second, in ticks. */
    public const int FRAME = 1001;

    /**
     * @param list<int>|null $sync the stss entries counted from 1, or null for no stss
     * @param list<array{int, int}> $lengths the stts runs
     * @param list<array{int, int}>|null $offsets the ctts runs, or null for no ctts
     * @param list<array{int, int}>|null $edits the length in the movie's ticks and the start of each entry
     * @param array<string, string> $tables further sample tables by type, which replace one of the same type
     */
    public static function bytes(
        ?array $sync,
        int $samples = 240,
        array $lengths = [[240, self::FRAME]],
        ?array $offsets = null,
        ?array $edits = null,
        bool $moovAtTheEnd = true,
        bool $fragmented = false,
        array $tables = [],
        int $timescale = self::TIMESCALE,
        string $handler = 'vide',
        bool $wide = false,
        bool $pictureFirst = false,
    ): string {
        $all = [
            'stsd' => self::box('stsd', pack('NN', 0, 1) . self::box('avc1', str_repeat("\0", 78))),
            'stts' => self::pairs('stts', $lengths),
            'stsz' => self::box('stsz', pack('NNN', 0, 100, $samples)),
        ];
        if ($sync !== null) {
            $all['stss'] = self::box('stss', pack('NN', 0, count($sync)) . ($sync === [] ? '' : pack('N*', ...$sync)));
        }
        if ($offsets !== null) {
            $all['ctts'] = self::pairs('ctts', $offsets);
        }
        $video = self::track($handler, $timescale, implode('', [...$all, ...$tables]), $edits, $wide);
        $audio = self::track('soun', 48000, self::box('stsd', pack('NN', 0, 1)) . self::pairs('stts', [[10, 1024]]) . self::box('stsz', pack('NNN', 0, 4, 10)), null, false);
        // A still picture before the film is a video track of one frame, as a JPEG stored in front of it.
        $picture = $pictureFirst ? self::track('vide', $timescale, self::box('stsd', pack('NN', 0, 1) . self::box('jpeg', str_repeat("\0", 78))) . self::pairs('stts', [[1, self::FRAME]]) . self::box('stsz', pack('NNN', 0, 100, 1)) . self::box('stss', pack('NNN', 0, 1, 1)), null, false) : '';
        $moov = self::box('moov', self::header('mvhd', 1000, $wide) . $audio . $picture . $video . ($fragmented ? self::box('mvex', '') : ''));
        $media = self::box('mdat', str_repeat('moov', 5000));

        return self::box('ftyp', 'isom' . pack('N', 512) . 'isom') . ($moovAtTheEnd ? $media . $moov : $moov . $media);
    }

    /**
     * An MP4 of these video tracks, each with the frames its own table lists, those each fragment
     * lists, and the start of each entry of its edit list, in ticks. Tracks are numbered from 1. A track can name
     * its codec, the numbers of its keyframes, counted from 1, and how many ticks after its place each frame is shown.
     * `keys` is the place of the one keyframe of each fragment, counted from 0, or null for a fragment without one,
     * told as FFmpeg tells it: in the flags of the first frame, or of each frame, with a default of the whole file.
     *
     * @param list<array{frames: int, fragments?: list<int>, keys?: list<int|null>, edits?: list<int>, long?: bool, codec?: string, sync?: list<int>, offset?: int}> $videos
     */
    public static function videos(array $videos): string
    {
        $tracks = '';
        $fragments = $extends = '';
        foreach ($videos as $index => $video) {
            $extends .= isset($video['keys']) ? self::box('trex', pack('NNNNNN', 0, $index + 1, 1, 0, 0, 0x01010000)) : '';
            $long = $video['long'] ?? false;
            $head = self::box('tkhd', $long ? "\x01\0\0\0" . pack('JJN', 1, 1, $index + 1) . str_repeat("\0", 72) : pack('NNNN', 0, 1, 1, $index + 1) . str_repeat("\0", 68));
            $edits = $video['edits'] ?? null;
            $list = implode('', array_map(static fn(int $start): string => $long ? pack('JJN', 1000, $start, 65536) : pack('NNN', 1000, $start & 0xFFFFFFFF, 65536), $edits ?? []));
            $edts = $edits === null ? '' : self::box('edts', self::box('elst', ($long ? "\x01\0\0\0" : pack('N', 0)) . pack('N', count($edits)) . $list));
            $table = self::box('stbl', self::box('stsd', pack('NN', 0, 1) . self::box($video['codec'] ?? 'avc1', str_repeat("\0", 78)))
                . (isset($video['offset']) ? self::pairs('ctts', [[$video['frames'], $video['offset']]]) : '')
                . (isset($video['sync']) ? self::box('stss', pack('NN', 0, count($video['sync'])) . implode('', array_map(static fn(int $number): string => pack('N', $number), $video['sync']))) : '')
                . self::box('stsz', pack('NNN', 0, 100, $video['frames'])));
            $tracks .= self::box('trak', $head . $edts . self::box('mdia', self::header('mdhd', self::TIMESCALE, $long) . self::box('hdlr', pack('NN', 0, 0) . 'vide' . str_repeat("\0", 13)) . self::box('minf', $table)));
            foreach ($video['fragments'] ?? [] as $place => $frames) {
                $key = $video['keys'][$place] ?? null;
                $run = match ($key) {
                    null    => pack('NN', 0, $frames),
                    0       => pack('NNNN', 0x5, $frames, 100, 0x02000000),
                    default => pack('NN', 0x600, $frames) . implode('', array_map(static fn(int $frame): string => pack('NN', 100, $frame === $key ? 0x02000000 : 0x01010000), range(0, $frames - 1))),
                };
                $fragments .= self::box('moof', self::box('traf', self::box('tfhd', pack('NN', 0, $index + 1)) . self::box('trun', $run))) . self::box('mdat', 'media');
            }
        }

        return self::box('ftyp', 'isom' . pack('N', 512) . 'isom') . self::box('moov', self::header('mvhd', 1000, false) . $tracks . ($extends === '' ? '' : self::box('mvex', $extends))) . self::box('mdat', 'media') . $fragments;
    }

    /** A box whose size takes eight bytes when $wide, which is how a box past 4 GB is written. */
    public static function box(string $type, string $payload, bool $wide = false): string
    {
        return $wide
            ? pack('N', 1) . $type . pack('J', strlen($payload) + 16) . $payload
            : pack('N', strlen($payload) + 8) . $type . $payload;
    }

    /** @param list<array{int, int}> $runs */
    public static function pairs(string $type, array $runs): string
    {
        $entries = '';
        foreach ($runs as [$count, $value]) {
            $entries .= pack('NN', $count, $value & 0xFFFFFFFF);
        }

        return self::box($type, pack('NN', 0, count($runs)) . $entries);
    }

    /** @param list<array{int, int}>|null $edits */
    private static function track(string $handler, int $timescale, string $tables, ?array $edits, bool $wide): string
    {
        $list = '';
        foreach ($edits ?? [] as [$length, $start]) {
            $list .= $wide ? pack('JJN', $length, $start, 65536) : pack('NNN', $length, $start & 0xFFFFFFFF, 65536);
        }
        $edts = $edits === null ? '' : self::box('edts', self::box('elst', ($wide ? "\x01\0\0\0" : pack('N', 0)) . pack('N', count($edits)) . $list));

        return self::box('trak', self::box('tkhd', str_repeat("\0", 84)) . $edts . self::box(
            'mdia',
            self::header('mdhd', $timescale, $wide)
            . self::box('hdlr', pack('NN', 0, 0) . $handler . str_repeat("\0", 13))
            . self::box('minf', self::box('vmhd', str_repeat("\0", 12)) . self::box('stbl', $tables)),
        ));
    }

    /** An mvhd or mdhd box, whose version 1 has dates of eight bytes before the time scale. */
    private static function header(string $type, int $timescale, bool $wide): string
    {
        return self::box($type, $wide
            ? "\x01\0\0\0" . pack('JJNJ', 1, 1, $timescale, 0) . str_repeat("\0", 4)
            : pack('NNNNN', 0, 1, 1, $timescale, 0) . str_repeat("\0", 4));
    }
}
