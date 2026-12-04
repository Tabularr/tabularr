<?php

declare(strict_types=1);

namespace App\Core\Utils;

/**
 * Unpacks a gzip text that a server sent, up to a number of bytes, so that a few kilobytes that unpack to
 * gigabytes never fill a worker's memory.
 *
 * The text is unpacked a few kilobytes at a time, and the unpacking stops as soon as it passes the limit,
 * because the size in the gzip trailer comes last and can say anything. A text is only read when it is one
 * whole gzip member: zlib checks its CRC and its length at the end, a text cut short never reaches that end,
 * and bytes after the end, such as a second member, are refused rather than dropped. {@see GzipFile} does the
 * same for a file on disk.
 */
final class GzipText
{
    /** How many packed bytes are unpacked in one step, which unpack to at most about a thousand times that. */
    private const int STEP = 4096;

    private function __construct() {}

    /**
     * The unpacked text, or null for a text that is not one whole gzip member or that unpacks past the most
     * bytes given, which `$isTooLarge` tells apart.
     *
     * @param-out bool $isTooLarge
     */
    public static function inflate(string $packed, int $mostBytes, ?bool &$isTooLarge = null): ?string
    {
        $isTooLarge = false;
        // zlib passes on bytes that are not gzip as they are, so the magic number is checked first.
        $context = str_starts_with($packed, "\x1f\x8b") ? inflate_init(ZLIB_ENCODING_GZIP) : false;
        if ($context === false) {
            return null;
        }
        $text = '';
        $length = strlen($packed);
        for ($at = 0; $at < $length && inflate_get_status($context) !== ZLIB_STREAM_END; $at += self::STEP) {
            $piece = @inflate_add($context, substr($packed, $at, self::STEP), ZLIB_SYNC_FLUSH);
            if ($piece === false) {
                return null;
            }
            $text .= $piece;
            if (strlen($text) > $mostBytes) {
                $isTooLarge = true;

                return null;
            }
        }

        return inflate_get_status($context) === ZLIB_STREAM_END && inflate_get_read_len($context) === $length ? $text : null;
    }
}
