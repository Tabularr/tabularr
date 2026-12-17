<?php

declare(strict_types=1);

namespace App\MediaProcessing\MusicTags;

/**
 * The Ogg page checksum: the CRC-32 with the polynomial 0x04C11DB7, no reflection, a start value
 * of 0, and nothing added at the end.
 *
 * PHP's own `crc32` hash is the same polynomial with a start value and a final value of all ones,
 * and a CRC is linear, so the Ogg checksum of some bytes is that hash of them with the hash of as
 * many zero bytes taken away by exclusive or. That leaves the loop over the bytes to PHP's C code,
 * which a loop in PHP over every page of a long file would otherwise be.
 */
final class OggCrc
{
    /** @var array<int, int> The hash of each length of zeros asked about, which page lengths repeat. */
    private static array $zeros = [];

    public static function of(string $bytes): int
    {
        $length = strlen($bytes);
        self::$zeros[$length] ??= self::bzip2(str_repeat("\x00", $length));

        return self::bzip2($bytes) ^ self::$zeros[$length];
    }

    /** PHP's `crc32` hash as an integer, whose bytes the hash gives in the reverse order. */
    private static function bzip2(string $bytes): int
    {
        return (int) Bytes::u32le((string) hex2bin(hash('crc32', $bytes)));
    }
}
