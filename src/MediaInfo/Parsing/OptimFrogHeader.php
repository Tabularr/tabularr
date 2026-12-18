<?php

declare(strict_types=1);

namespace App\MediaInfo\Parsing;

use App\Core\Process\WindowsLongPath;
use App\MediaProcessing\MusicTags\Bytes;

/**
 * The stream facts of an OptimFROG file, read from the header at its start, which MediaInfo and
 * ffprobe do not read.
 *
 * The file starts with `OFR ` for integer samples or `OFRX` for the float samples the `off` encoder
 * writes, then the size of the header as four bytes and the header itself, all least significant
 * first: the total number of samples of every channel as four bytes and two more high bytes, the
 * sample type as one byte, the number of channels less one as one byte, and the sample rate as four
 * bytes. A header of 14 bytes or more then holds the encoder's id, whose high twelve bits are its
 * version less 4500, so `0x2582` is version 5.100. The 5.100 encoders write a header of 17 bytes and
 * older ones 12 or 15, so only the first 12 bytes are needed. An ID3v2 tag that a tagger put before
 * the magic is passed over.
 *
 * Sample types 0 to 7 are unsigned and signed integers of 8, 16, 24, and 32 bits, two of each, and
 * type 8 is the 32-bit float that the `off` encoder writes, which the files the 5.100 encoders wrote
 * on 2026-12-18 showed. A type outside these leaves the bit depth unknown and keeps the rest.
 */
final readonly class OptimFrogHeader
{
    /** The bit depth of each sample type the OptimFROG encoders write. */
    private const array SAMPLE_TYPE_BITS = [0 => 8, 1 => 8, 2 => 16, 3 => 16, 4 => 24, 5 => 24, 6 => 32, 7 => 32, 8 => 32];

    /** The sample type of 32-bit float samples. */
    private const int FLOAT_SAMPLE_TYPE = 8;

    /** How many bytes from the magic on are read, which hold the magic, the size, and every field read. */
    private const int HEADER_BYTES = 32;

    /** The header bytes {@see parse()} needs after the magic and the size: samples, type, channels, and rate. */
    private const int NEEDED_HEADER_BYTES = 12;

    /**
     * @param int $samplingCount The samples of each channel.
     * @param int $id3v2Size The bytes of an ID3v2 tag before the magic, or 0.
     */
    public function __construct(
        public int $channels,
        public int $samplingRate,
        public int $samplingCount,
        public ?int $bitDepth,
        public bool $float,
        public ?string $encoderVersion,
        public int $id3v2Size,
    ) {}

    /** The length in seconds. */
    public function duration(): float
    {
        return $this->samplingCount / $this->samplingRate;
    }

    /** The header of the file at `$path`, or null when it cannot be read or holds no OptimFROG header. */
    public static function ofFile(string $path): ?self
    {
        $handle = @fopen(WindowsLongPath::forPhp($path), 'rb');
        if ($handle === false) {
            return null;
        }
        $start = (string) @fread($handle, 10);
        $at = self::id3v2Size($start);
        $bytes = $at === 0 ? $start . (string) @fread($handle, self::HEADER_BYTES - 10) : (@fseek($handle, $at) === 0 ? (string) @fread($handle, self::HEADER_BYTES) : '');
        fclose($handle);

        return self::fromBytes($bytes, $at);
    }

    /** The header in the first bytes of a file, or null when they hold no OptimFROG header. */
    public static function parse(string $head): ?self
    {
        $at = self::id3v2Size($head);

        return self::fromBytes(substr($head, $at), $at);
    }

    /** The header in `$bytes`, which start with the magic `$id3v2Size` bytes into the file. */
    private static function fromBytes(string $bytes, int $id3v2Size): ?self
    {
        $magic = substr($bytes, 0, 4);
        $size = Bytes::u32le($bytes, 4);
        if (($magic !== 'OFR ' && $magic !== 'OFRX') || $size === null || $size < self::NEEDED_HEADER_BYTES) {
            return null;
        }
        $low = Bytes::u32le($bytes, 8);
        $high = Bytes::u16le($bytes, 12);
        $rate = Bytes::u32le($bytes, 16);
        if ($low === null || $high === null || $rate === null || $rate === 0) {
            return null;
        }
        $type = ord($bytes[14]);
        $channels = ord($bytes[15]) + 1;
        $encoder = $size >= self::NEEDED_HEADER_BYTES + 2 ? Bytes::u16le($bytes, 20) : null;
        $version = $encoder === null ? null : ($encoder >> 4) + 4500;

        return new self(
            channels      : $channels,
            samplingRate  : $rate,
            samplingCount : intdiv($low + ($high << 32), $channels),
            bitDepth      : self::SAMPLE_TYPE_BITS[$type] ?? null,
            float         : $type === self::FLOAT_SAMPLE_TYPE,
            encoderVersion: $version === null ? null : sprintf('%d.%03d', intdiv($version, 1000), $version % 1000),
            id3v2Size     : $id3v2Size,
        );
    }

    /** The size of an ID3v2 tag at the start of `$head`, its ten-byte header and footer included, or 0. */
    private static function id3v2Size(string $head): int
    {
        if (strlen($head) < 10 || !str_starts_with($head, 'ID3')) {
            return 0;
        }
        $size = 0;
        for ($index = 6; $index < 10; $index++) {
            $size = ($size << 7) | (ord($head[$index]) & 0x7F);
        }

        return 10 + $size + ((ord($head[5]) & 0x10) !== 0 ? 10 : 0);
    }
}
