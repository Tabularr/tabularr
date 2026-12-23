<?php

declare(strict_types=1);

namespace Tests\Support;

use App\MediaProcessing\MusicTags\Bytes;

/**
 * Small MOV files, built box by box, whose index stands at the start or at the end and whose tracks a
 * test names. Each sample holds its own name, so a test reads through the chunk tables whether every
 * track still finds its samples.
 */
final class MovBytes
{
    /** The Dolby Vision box of a profile 8.4 video of level 3, as FFmpeg's MP4 writer writes it. */
    public const string RECORD = "\x00\x00\x00\x20dvvC\x01\x00\x10\x1d\x40\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00";

    private function __construct() {}

    public static function box(string $type, string $content, bool $wide = false): string
    {
        return $wide ? pack('N', 1) . $type . pack('J', 16 + strlen($content)) . $content : pack('N', 8 + strlen($content)) . $type . $content;
    }

    /** A video's sample description, with the boxes given after the one that says how it is decoded. */
    public static function video(string $kind = 'hvc1', string $after = ''): string
    {
        return self::box($kind, str_repeat("\x00", 78) . self::box('hvcC', 'decoder') . $after . self::box('pasp', "\x00\x00\x00\x01\x00\x00\x00\x01"));
    }

    /**
     * A track with three samples, `<name>-0` to `<name>-2`, each in a chunk of its own.
     *
     * @param array<string, list<int>> $references
     * @return array{name: string, handler: string, entry: string, media: string, number: ?int, references: array<string, list<int>>}
     */
    public static function track(string $name, string $handler, string $entry, string $media = '', ?int $number = null, array $references = []): array
    {
        return ['name' => $name, 'handler' => $handler, 'entry' => $entry, 'media' => $media, 'number' => $number, 'references' => $references];
    }

    /**
     * A MOV with these tracks.
     *
     * @param list<array{name: string, handler: string, entry: string, media: string, number: ?int, references: array<string, list<int>>}> $tracks
     * @param bool $start whether the index stands before the samples
     * @param bool $wide whether the index, the tracks, and the samples have sizes of 64 bits and the chunk tables 64-bit places
     * @param int $gap bytes to say the samples stand further on than they do, for places near the last one 32 bits hold
     */
    public static function file(array $tracks, bool $start = false, bool $wide = false, string $udta = '', int $gap = 0, string $padding = ''): string
    {
        $samples = $padding;
        $places = [];
        for ($sample = 0; $sample < 3; $sample++) {
            foreach ($tracks as $index => $track) {
                $places[$index][] = strlen($samples);
                $samples .= $track['name'] . '-' . $sample;
            }
        }
        $head = self::box('ftyp', "qt  \x00\x00\x02\x00qt  ");
        $media = self::box('wide', '') . self::box('mdat', $samples, $wide);
        $first = strlen($head) + 8 + ($wide ? 16 : 8) + $gap;
        $index = self::index($tracks, $places, $first, $wide, $udta);
        if (!$start) {
            return $head . $media . $index;
        }

        return $head . self::index($tracks, $places, $first + strlen($index), $wide, $udta) . $media;
    }

    /**
     * What each track of a file reads through its chunk table, by its number, or the places themselves for a file with a gap.
     *
     * @return array<int, list<string>>
     */
    public static function samples(string $file): array
    {
        $read = [];
        foreach (self::found($file, 'trak') as $trak) {
            $number = (int) Bytes::u32be(self::found($trak, 'tkhd')[0], 12);
            $sizes = self::found($trak, 'stsz')[0];
            $narrow = self::found($trak, 'stco')[0] ?? null;
            $places = $narrow ?? self::found($trak, 'co64')[0];
            for ($chunk = 0; $chunk < 3; $chunk++) {
                $place = (int) ($narrow === null ? Bytes::u64be($places, 8 + 8 * $chunk) : Bytes::u32be($places, 8 + 4 * $chunk));
                $read[$number][] = substr($file, $place, (int) Bytes::u32be($sizes, 12 + 4 * $chunk)) ?: (string) $place;
            }
        }

        return $read;
    }

    /**
     * The content of every box of a type, wherever it stands.
     *
     * @return list<string>
     */
    public static function found(string $bytes, string $type): array
    {
        $found = [];
        for ($at = 0; $at + 8 <= strlen($bytes); $at += $size) {
            $size = (int) Bytes::u32be($bytes, $at);
            $header = $size === 1 ? 16 : 8;
            $size = $size === 1 ? (int) Bytes::u64be($bytes, $at + 8) : $size;
            if ($size < 8) {
                break;
            }
            $kind = substr($bytes, $at + 4, 4);
            $content = substr($bytes, $at + $header, $size - $header);
            if ($kind === $type) {
                $found[] = $content;
            }
            if (in_array($kind, ['moov', 'trak', 'mdia', 'minf', 'stbl', 'udta', 'tref'], true)) {
                $found = [...$found, ...self::found($content, $type)];
            }
        }

        return $found;
    }

    /**
     * @param list<array{name: string, handler: string, entry: string, media: string, number: ?int, references: array<string, list<int>>}> $tracks
     * @param array<int, list<int>> $places
     */
    private static function index(array $tracks, array $places, int $first, bool $wide, string $udta): string
    {
        $index = self::box('mvhd', str_repeat("\x00", 100));
        foreach ($tracks as $position => $track) {
            $kinds = '';
            foreach ($track['references'] as $kind => $numbers) {
                $kinds .= self::box($kind, pack('N*', ...$numbers));
            }
            $at = array_map(static fn(int $place): int => $place + $first, $places[$position]);
            $table = self::box('stsd', pack('NN', 0, 1) . $track['entry'])
                . self::box('stsz', pack('NNN', 0, 0, 3) . pack('N*', ...array_fill(0, 3, strlen($track['name']) + 2)))
                . self::box($wide ? 'co64' : 'stco', pack('NN', 0, 3) . pack($wide ? 'J*' : 'N*', ...$at));
            $index .= self::box(
                'trak',
                self::box('tkhd', pack('NNNN', 0, 0, 0, $track['number'] ?? $position + 1) . str_repeat("\x00", 68))
                . ($kinds === '' ? '' : self::box('tref', $kinds))
                . self::box('mdia', self::box('mdhd', str_repeat("\x00", 24))
                    . self::box('hdlr', "\x00\x00\x00\x00mhlr" . $track['handler'] . str_repeat("\x00", 12) . $track['name'])
                    . self::box('minf', $track['media'] . self::box('hdlr', "\x00\x00\x00\x00dhlrurl " . str_repeat("\x00", 12)) . self::box('stbl', $table))),
                $wide,
            );
        }

        return self::box('moov', $index . ($udta === '' ? '' : self::box('udta', $udta)), $wide);
    }
}
