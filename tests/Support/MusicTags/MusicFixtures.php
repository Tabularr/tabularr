<?php

declare(strict_types=1);

namespace Tests\Support\MusicTags;

use PHPUnit\Framework\Assert;

/**
 * Small music files of each container, built byte by byte from the formats' own layouts and with no
 * code of `App\MediaProcessing\MusicTags`, so a test of a writer reads its output with eyes of its
 * own. The audio is a run of bytes nobody decodes, because the writers copy it without looking.
 */
final class MusicFixtures
{
    /** The bytes that stand for a file's audio, which a write must keep exactly. */
    public const string AUDIO = "\xFF\xF8AUDIO-FRAMES-0123456789-ABCDEFGHIJKLMNOPQRSTUVWXYZ";

    /** A one-pixel JPEG and PNG, which `getimagesizefromstring()` reads. */
    public const string JPEG = '/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////2wBDAf//////////////////////////////////////////////////////////////////////////////////////wAARCAABAAEDASIAAhEBAxEB/8QAFQABAQAAAAAAAAAAAAAAAAAAAAX/xAAUEAEAAAAAAAAAAAAAAAAAAAAA/9oADAMBAAIQAxAAAAF//8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABBQJ//8QAFBEBAAAAAAAAAAAAAAAAAAAAAP/aAAgBAwEBPwF//8QAFBEBAAAAAAAAAAAAAAAAAAAAAP/aAAgBAgEBPwF//8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQAGPwJ//8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPyF//9oADAMBAAIAAwAAABD/xAAUEQEAAAAAAAAAAAAAAAAAAAAA/9oACAEDAQE/EB//xAAUEQEAAAAAAAAAAAAAAAAAAAAA/9oACAECAQE/EB//xAAUEAEAAAAAAAAAAAAAAAAAAAAA/9oACAEBAAE/EB//2Q==';

    public const string PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+j2i8AAAAASUVORK5CYII=';

    /** An unsigned integer unpacked from `$bytes` at `$offset`, in the `unpack()` format given. */
    public static function int(string $format, string $bytes, int $offset = 0): int
    {
        $values = unpack($format, $bytes, $offset);
        $value = $values === false ? null : ($values[1] ?? null);
        Assert::assertIsInt($value, 'The fixture bytes end early');

        return $value;
    }

    /** @return non-empty-string */
    public static function jpeg(): string
    {
        return self::decoded(self::JPEG);
    }

    /** @return non-empty-string */
    public static function png(): string
    {
        return self::decoded(self::PNG);
    }

    /** @return non-empty-string */
    private static function decoded(string $base64): string
    {
        $bytes = base64_decode($base64, true);
        if ($bytes === false || $bytes === '') {
            Assert::fail('A fixture picture does not decode');
        }

        return $bytes;
    }

    /**
     * A FLAC file: the signature, the given metadata blocks in order, each as a type and its bytes,
     * with the last one marked, and the audio.
     *
     * @param list<array{0: int, 1: string}> $blocks
     */
    public static function flac(array $blocks, string $prefix = ''): string
    {
        $out = $prefix . 'fLaC';
        foreach ($blocks as $index => [$type, $body]) {
            $last = $index === count($blocks) - 1 ? 0x80 : 0;
            $length = strlen($body);
            $out .= chr(($last | $type) & 0xFF) . chr(($length >> 16) & 0xFF) . chr(($length >> 8) & 0xFF) . chr($length & 0xFF) . $body;
        }

        return $out . self::AUDIO;
    }

    /** A FLAC stream info block, 34 bytes. */
    public static function streamInfo(): string
    {
        return str_repeat("\x11", 34);
    }

    /** @param list<string> $comments */
    public static function vorbisComment(array $comments, string $vendor = 'fixture'): string
    {
        $out = pack('V', strlen($vendor)) . $vendor . pack('V', count($comments));
        foreach ($comments as $comment) {
            $out .= pack('V', strlen($comment)) . $comment;
        }

        return $out;
    }

    /** A FLAC picture block. */
    public static function picture(int $type, string $mime, string $bytes, string $description = ''): string
    {
        return pack('N', $type) . pack('N', strlen($mime)) . $mime . pack('N', strlen($description)) . $description
            . pack('NNNN', 1, 1, 24, 0) . pack('N', strlen($bytes)) . $bytes;
    }

    /**
     * The FLAC metadata blocks of a file, each as its type, whether it is marked as the last, and
     * its bytes, and the bytes after them.
     *
     * @return array{blocks: list<array{type: int, last: bool, body: string}>, rest: string}
     */
    public static function readFlac(string $file): array
    {
        $at = strpos($file, 'fLaC');
        self::check($at !== false, 'no FLAC signature');
        $at += 4;
        $blocks = [];
        do {
            $header = ord($file[$at]);
            $length = (ord($file[$at + 1]) << 16) | (ord($file[$at + 2]) << 8) | ord($file[$at + 3]);
            $blocks[] = ['type' => $header & 0x7F, 'last' => ($header & 0x80) !== 0, 'body' => substr($file, $at + 4, $length)];
            $at += 4 + $length;
        } while (($header & 0x80) === 0);

        return ['blocks' => $blocks, 'rest' => substr($file, $at)];
    }

    /** @return list<string> The comments of a Vorbis comment's bytes. */
    public static function readComments(string $bytes): array
    {
        $vendor = self::int('V', $bytes);
        $at = 4 + $vendor;
        $count = self::int('V', $bytes, $at);
        $at += 4;
        $comments = [];
        for ($i = 0; $i < $count; $i++) {
            $length = self::int('V', $bytes, $at);
            $comments[] = substr($bytes, $at + 4, $length);
            $at += 4 + $length;
        }

        return $comments;
    }

    /**
     * An Ogg page with the given lacing values and body, its checksum worked out with a table of its
     * own.
     *
     * @param list<int> $lacing
     */
    public static function oggPage(int $type, int $granule, int $serial, int $sequence, array $lacing, string $body): string
    {
        $page = 'OggS' . "\x00" . chr($type & 0xFF) . pack('P', $granule) . pack('V', $serial) . pack('V', $sequence) . "\x00\x00\x00\x00"
            . chr(count($lacing) & 0xFF) . pack('C*', ...$lacing) . $body;

        return substr_replace($page, pack('V', self::oggCrc($page)), 22, 4);
    }

    /** @return list<int> The lacing values of one whole packet. */
    public static function lacing(string $packet): array
    {
        $values = array_fill(0, intdiv(strlen($packet), 255), 255);
        $values[] = strlen($packet) % 255;

        return $values;
    }

    /** An Ogg page that holds whole packets. */
    public static function oggPacketsPage(int $type, int $granule, int $serial, int $sequence, string ...$packets): string
    {
        $lacing = [];
        foreach ($packets as $packet) {
            $lacing = [...$lacing, ...self::lacing($packet)];
        }

        return self::oggPage($type, $granule, $serial, $sequence, $lacing, implode('', $packets));
    }

    /**
     * The pages of an Ogg file, each with its checksum checked by the table of this class.
     *
     * @return list<array{type: int, granule: string, serial: int, sequence: int, lacing: list<int>, body: string, crcOk: bool}>
     */
    public static function readOgg(string $file): array
    {
        $pages = [];
        $at = 0;
        while ($at < strlen($file)) {
            self::check(substr($file, $at, 4) === 'OggS', 'no Ogg page at ' . $at);
            $count = ord($file[$at + 26]);
            $lacing = [];
            for ($i = 0; $i < $count; $i++) {
                $lacing[] = ord($file[$at + 27 + $i]);
            }
            $length = 27 + $count + array_sum($lacing);
            $page = substr($file, $at, $length);
            $stored = self::int('V', $page, 22);
            $pages[] = [
                'type' => ord($page[5]),
                'granule' => substr($page, 6, 8),
                'serial' => self::int('V', $page, 14),
                'sequence' => self::int('V', $page, 18),
                'lacing' => $lacing,
                'body' => substr($page, 27 + $count),
                'crcOk' => $stored === self::oggCrc(substr_replace($page, "\x00\x00\x00\x00", 22, 4)),
            ];
            $at += $length;
        }

        return $pages;
    }

    /**
     * The packets of the pages, joined across page boundaries.
     *
     * @param list<array{lacing: list<int>, body: string}> $pages
     * @return list<string>
     */
    public static function oggPackets(array $pages): array
    {
        $packets = [];
        $partial = '';
        foreach ($pages as $page) {
            $at = 0;
            foreach ($page['lacing'] as $piece) {
                $partial .= substr($page['body'], $at, $piece);
                $at += $piece;
                if ($piece < 255) {
                    $packets[] = $partial;
                    $partial = '';
                }
            }
        }

        return $packets;
    }

    /** The Ogg CRC-32, polynomial 0x04C11DB7, start 0, no reflection, from a table built here. */
    public static function oggCrc(string $bytes): int
    {
        /** @var list<int>|null $table */
        static $table = null;
        if ($table === null) {
            $table = [];
            for ($i = 0; $i < 256; $i++) {
                $r = $i << 24;
                for ($j = 0; $j < 8; $j++) {
                    $r = ($r & 0x80000000) !== 0 ? (($r << 1) ^ 0x04C11DB7) & 0xFFFFFFFF : ($r << 1) & 0xFFFFFFFF;
                }
                $table[$i] = $r;
            }
        }
        $crc = 0;
        $length = strlen($bytes);
        for ($i = 0; $i < $length; $i++) {
            $crc = (($crc << 8) & 0xFFFFFFFF) ^ (int) $table[(($crc >> 24) & 0xFF) ^ ord($bytes[$i])];
        }

        return $crc;
    }

    /**
     * An ID3v2.3 tag of the given frames, each an identifier and its bytes, with padding.
     *
     * @param list<array{0: string, 1: string}> $frames
     */
    public static function id3v23(array $frames, int $padding = 16): string
    {
        $body = '';
        foreach ($frames as [$id, $content]) {
            $body .= $id . pack('N', strlen($content)) . "\x00\x00" . $content;
        }
        $body .= str_repeat("\x00", $padding);

        return 'ID3' . "\x03\x00\x00" . self::synchsafe(strlen($body)) . $body;
    }

    /**
     * A DSF file of a DSD chunk, a format chunk, and a data chunk holding `$samples`, followed by
     * `$tag`, an ID3v2 tag the DSD chunk points at, when one is given. The header says the size the
     * file has, unless `$statedSize` says another.
     */
    public static function dsf(string $samples, ?string $tag = null, ?int $statedSize = null): string
    {
        $fmt = 'fmt ' . pack('P', 52) . pack('V', 1) . pack('V', 0) . pack('V', 2) . pack('V', 2)
            . pack('V', 2822400) . pack('V', 1) . pack('P', strlen($samples) * 4) . pack('V', 4096) . pack('V', 0);
        $data = 'data' . pack('P', 12 + strlen($samples)) . $samples;
        $audioEnd = 28 + strlen($fmt) + strlen($data);
        $size = $audioEnd + strlen($tag ?? '');

        return 'DSD ' . pack('P', 28) . pack('P', $statedSize ?? $size) . pack('P', $tag === null ? 0 : $audioEnd)
            . $fmt . $data . ($tag ?? '');
    }

    public static function synchsafe(int $value): string
    {
        return chr(($value >> 21) & 0x7F) . chr(($value >> 14) & 0x7F) . chr(($value >> 7) & 0x7F) . chr($value & 0x7F);
    }

    /** A TXXX frame's bytes in ISO-8859-1. */
    public static function txxx(string $description, string $value): string
    {
        return "\x00" . $description . "\x00" . $value;
    }

    /** An APIC frame's bytes in ISO-8859-1. */
    public static function apic(int $type, string $bytes, string $mime = 'image/jpeg'): string
    {
        return "\x00" . $mime . "\x00" . chr($type & 0xFF) . "\x00" . $bytes;
    }

    /**
     * The frames of an ID3v2.3 or 2.4 tag at the start of `$bytes`, each as its identifier and bytes,
     * and the bytes after the tag.
     *
     * @return array{version: int, frames: list<array{0: string, 1: string}>, rest: string}
     */
    public static function readId3(string $bytes): array
    {
        self::check(str_starts_with($bytes, 'ID3'), 'no ID3 tag');
        $version = ord($bytes[3]);
        $size = self::unsynchsafe(substr($bytes, 6, 4));
        $body = substr($bytes, 10, $size);
        $frames = [];
        $at = 0;
        while ($at + 10 <= strlen($body) && $body[$at] !== "\x00") {
            $length = $version === 4 ? self::unsynchsafe(substr($body, $at + 4, 4)) : self::int('N', $body, $at + 4);
            $frames[] = [substr($body, $at, 4), substr($body, $at + 10, $length)];
            $at += 10 + $length;
        }

        return ['version' => $version, 'frames' => $frames, 'rest' => substr($bytes, 10 + $size)];
    }

    public static function unsynchsafe(string $bytes): int
    {
        return (ord($bytes[0]) << 21) | (ord($bytes[1]) << 14) | (ord($bytes[2]) << 7) | ord($bytes[3]);
    }

    /** An MP4 box. */
    public static function box(string $type, string $content): string
    {
        return pack('N', 8 + strlen($content)) . $type . $content;
    }

    /** A free-form iTunes item. */
    public static function freeform(string $name, string $value): string
    {
        return self::box('----', self::box('mean', "\x00\x00\x00\x00com.apple.iTunes") . self::box('name', "\x00\x00\x00\x00" . $name) . self::box('data', pack('N', 1) . "\x00\x00\x00\x00" . $value));
    }

    /**
     * An M4A file: `ftyp`, then `moov` with one track whose `stco` names `$chunks` chunks of
     * `$chunkBytes` each, and `mdat` holding those chunks, `moov` before `mdat` or after it. Each
     * chunk's bytes name its number, so a chunk found at the wrong offset shows.
     *
     * @param string $ilst The items of the file's `ilst`, or null for a file with no `udta`.
     */
    public static function m4a(?string $ilst, bool $moovFirst = true, int $chunks = 3, int $chunkBytes = 40): string
    {
        $ftyp = self::box('ftyp', 'M4A ' . "\x00\x00\x02\x00" . 'M4A mp42isom');
        $mdatContent = '';
        for ($i = 0; $i < $chunks; $i++) {
            $mdatContent .= str_pad('CHUNK-' . $i . '-', $chunkBytes, (string) $i);
        }
        $mdat = self::box('mdat', $mdatContent);
        $udta = $ilst === null ? '' : self::box('udta', self::box('meta', "\x00\x00\x00\x00" . self::box('hdlr', str_repeat("\x00", 8) . 'mdirappl' . str_repeat("\x00", 9)) . self::box('ilst', $ilst)));
        $build = static function (int $firstChunk) use ($chunks, $chunkBytes, $udta): string {
            $offsets = '';
            for ($i = 0; $i < $chunks; $i++) {
                $offsets .= pack('N', $firstChunk + $i * $chunkBytes);
            }
            $stco = self::box('stco', "\x00\x00\x00\x00" . pack('N', $chunks) . $offsets);
            $trak = self::box('trak', self::box('tkhd', str_repeat("\x00", 84)) . self::box('mdia', self::box('minf', self::box('stbl', $stco))));

            return self::box('moov', self::box('mvhd', str_repeat("\x00", 100)) . $trak . $udta);
        };
        if ($moovFirst) {
            $moovLength = strlen($build(0));
            $moov = $build(strlen($ftyp) + $moovLength + 8);

            return $ftyp . $moov . $mdat;
        }

        return $ftyp . $mdat . $build(strlen($ftyp) + 8);
    }

    /**
     * An APEv2 tag with a header and a footer, of text items, a cover item when given, and an item
     * count `$countDelta` more than it holds, as some taggers write.
     *
     * @param array<string, string> $items
     * @return non-empty-string
     */
    public static function apeTag(array $items, ?string $cover = null, int $countDelta = 0): string
    {
        $body = '';
        $count = 0;
        foreach ($items as $key => $value) {
            $body .= pack('VV', strlen($value), 0) . $key . "\x00" . $value;
            $count++;
        }
        if ($cover !== null) {
            $value = "cover.jpg\x00" . $cover;
            $body .= pack('VV', strlen($value), 2) . "Cover Art (Front)\x00" . $value;
            $count++;
        }
        $size = strlen($body) + 32;
        $frame = static fn(int $flags): string => 'APETAGEX' . pack('VVVV', 2000, $size, $count + $countDelta, $flags) . str_repeat("\x00", 8);

        return $frame(0x80000000 | 0x20000000) . $body . $frame(0x80000000);
    }

    /**
     * An ID3v1 tag.
     *
     * @return non-empty-string
     */
    public static function id3v1(): string
    {
        return 'TAG' . str_pad('Title', 30, "\x00") . str_repeat("\x00", 95);
    }

    /**
     * A WAV or AIFF file of the given chunks, each a name and its data, with the outer size set.
     *
     * @param list<array{0: string, 1: string}> $chunks
     */
    public static function riff(array $chunks, bool $aiff = false): string
    {
        $body = $aiff ? 'AIFF' : 'WAVE';
        foreach ($chunks as [$id, $data]) {
            $body .= $id . ($aiff ? pack('N', strlen($data)) : pack('V', strlen($data))) . $data . (strlen($data) % 2 === 1 ? "\x00" : '');
        }

        return ($aiff ? 'FORM' . pack('N', strlen($body)) : 'RIFF' . pack('V', strlen($body))) . $body;
    }

    /**
     * The chunks of a WAV or AIFF file and the outer size it states.
     *
     * @return array{size: int, chunks: list<array{0: string, 1: string}>}
     */
    public static function readRiff(string $file, bool $aiff = false): array
    {
        $size = self::int($aiff ? 'N' : 'V', $file, 4);
        $chunks = [];
        $at = 12;
        while ($at + 8 <= strlen($file)) {
            $length = self::int($aiff ? 'N' : 'V', $file, $at + 4);
            $chunks[] = [substr($file, $at, 4), substr($file, $at + 8, $length)];
            $at += 8 + $length + ($length % 2);
        }

        return ['size' => $size, 'chunks' => $chunks];
    }

    private static function check(bool $condition, string $message): void
    {
        Assert::assertTrue($condition, $message);
    }
}
