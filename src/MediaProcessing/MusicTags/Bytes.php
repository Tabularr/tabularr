<?php

declare(strict_types=1);

namespace App\MediaProcessing\MusicTags;

/**
 * The integer layouts the music tag formats use, read from and written to strings. A read past the
 * end of its string gives null, because every length comes from a file nobody vouches for.
 */
final class Bytes
{
    /** A 32-bit unsigned integer, little-endian, at `$offset`. */
    public static function u32le(string $bytes, int $offset = 0): ?int
    {
        return strlen($bytes) >= $offset + 4 ? self::first(unpack('V', $bytes, $offset)) : null;
    }

    /** A 16-bit unsigned integer, little-endian, at `$offset`. */
    public static function u16le(string $bytes, int $offset = 0): ?int
    {
        return strlen($bytes) >= $offset + 2 ? self::first(unpack('v', $bytes, $offset)) : null;
    }

    /** A 64-bit unsigned integer, little-endian, at `$offset`, or null past PHP's own integers. */
    public static function u64le(string $bytes, int $offset = 0): ?int
    {
        $low = self::u32le($bytes, $offset);
        $high = self::u32le($bytes, $offset + 4);
        if ($low === null || $high === null || $high > 0x7FFFFFFF) {
            return null;
        }

        return ($high << 32) | $low;
    }

    /** A 32-bit unsigned integer, big-endian, at `$offset`. */
    public static function u32be(string $bytes, int $offset = 0): ?int
    {
        return strlen($bytes) >= $offset + 4 ? self::first(unpack('N', $bytes, $offset)) : null;
    }

    /** A 24-bit unsigned integer, big-endian, at `$offset`. */
    public static function u24be(string $bytes, int $offset = 0): ?int
    {
        return strlen($bytes) >= $offset + 3 ? (ord($bytes[$offset]) << 16) | (ord($bytes[$offset + 1]) << 8) | ord($bytes[$offset + 2]) : null;
    }

    /** A 64-bit unsigned integer, big-endian, at `$offset`, or null past PHP's own integers. */
    public static function u64be(string $bytes, int $offset = 0): ?int
    {
        $high = self::u32be($bytes, $offset);
        $low = self::u32be($bytes, $offset + 4);
        if ($high === null || $low === null || $high > 0x7FFFFFFF) {
            return null;
        }

        return ($high << 32) | $low;
    }

    /**
     * The four-byte integer of an ID3v2 size, which keeps the top bit of each byte clear so the
     * size never reads as an MPEG frame sync, or null when a top bit is set.
     */
    public static function synchsafe(string $bytes, int $offset = 0): ?int
    {
        if (strlen($bytes) < $offset + 4) {
            return null;
        }
        $value = 0;
        for ($i = 0; $i < 4; $i++) {
            $byte = ord($bytes[$offset + $i]);
            if ($byte > 0x7F) {
                return null;
            }
            $value = ($value << 7) | $byte;
        }

        return $value;
    }

    /** `$value`, below 2^28, as an ID3v2 synchsafe integer. */
    public static function toSynchsafe(int $value): string
    {
        return chr(($value >> 21) & 0x7F) . chr(($value >> 14) & 0x7F) . chr(($value >> 7) & 0x7F) . chr($value & 0x7F);
    }

    /**
     * The first value `unpack()` gave, when it is an integer.
     *
     * @param array<mixed>|false $values
     */
    private static function first(array|false $values): ?int
    {
        $value = $values === false ? null : ($values[1] ?? null);

        return is_int($value) ? $value : null;
    }

    /** `$value` as a 24-bit big-endian integer. */
    public static function toU24be(int $value): string
    {
        return chr(($value >> 16) & 0xFF) . chr(($value >> 8) & 0xFF) . chr($value & 0xFF);
    }
}
