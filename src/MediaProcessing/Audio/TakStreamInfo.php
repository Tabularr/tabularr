<?php

declare(strict_types=1);

namespace App\MediaProcessing\Audio;

use App\Core\Process\WindowsLongPath;

/**
 * Reads the codec type of a TAK file from its stream info, which says whether FFmpeg can decode it.
 *
 * A TAK file starts with `tBaK` and a run of metadata blocks, each one byte of type and three bytes
 * of size, least significant first. The stream info block, type 1, starts with six bits of codec
 * type, read from the low bits of its first byte, as FFmpeg reads the whole block. FFmpeg decodes
 * codec type 2, for mono and stereo, and 4, for more channels, which TAK 2.2 writes, and refuses
 * every other type as not yet implemented, as it refuses the codec type 0 that TAK 1.0 writes.
 */
final class TakStreamInfo
{
    /** The codec types FFmpeg decodes, its `TAK_CODEC_MONO_STEREO` and `TAK_CODEC_MULTICHANNEL`. */
    public const array FFMPEG_DECODES = [2, 4];

    /** How much of the file is read to find the stream info, which follows the 4-byte magic at once in every TAK file measured. */
    private const int HEAD_BYTES = 65_536;

    /** The codec type of the file's stream info, or null when the file is not TAK or names none. */
    public static function codecType(string $path): ?int
    {
        $handle = @fopen(WindowsLongPath::forPhp($path), 'rb');
        if ($handle === false) {
            return null;
        }
        $head = @fread($handle, self::HEAD_BYTES);
        fclose($handle);
        if (!is_string($head) || !str_starts_with($head, 'tBaK')) {
            return null;
        }
        $length = strlen($head);
        for ($at = 4; $at + 4 < $length;) {
            $type = ord($head[$at]) & 0x7F;
            if ($type === 1) {
                return ord($head[$at + 4]) & 0x3F;
            }
            if ($type === 0) {
                return null;
            }
            $at += 4 + (ord($head[$at + 1]) | (ord($head[$at + 2]) << 8) | (ord($head[$at + 3]) << 16));
        }

        return null;
    }

    /** Whether the file is TAK audio whose codec type FFmpeg cannot decode. */
    public static function ffmpegCannotDecode(string $path): bool
    {
        $codec = self::codecType($path);

        return $codec !== null && !in_array($codec, self::FFMPEG_DECODES, true);
    }
}
