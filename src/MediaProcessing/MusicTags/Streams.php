<?php

declare(strict_types=1);

namespace App\MediaProcessing\MusicTags;

/** Exact reads and copies on the open files the music tag containers work on. */
final class Streams
{
    /**
     * Exactly `$length` bytes from `$offset`, or null when the file ends first.
     *
     * @param resource $in
     */
    public static function read($in, int $offset, int $length): ?string
    {
        if ($length === 0) {
            return '';
        }
        if ($length < 0 || fseek($in, $offset) !== 0) {
            return null;
        }
        $bytes = '';
        while (strlen($bytes) < $length) {
            $chunk = fread($in, max(1, $length - strlen($bytes)));
            if ($chunk === false || $chunk === '') {
                return null;
            }
            $bytes .= $chunk;
        }

        return $bytes;
    }

    /**
     * Copies `$length` bytes from `$offset` of `$in` to the end of `$out`, and says whether all of
     * them arrived.
     *
     * @param resource $in
     * @param resource $out
     */
    public static function copy($in, $out, int $offset, int $length): bool
    {
        if ($length === 0) {
            return true;
        }
        if ($length < 0 || fseek($in, $offset) !== 0) {
            return false;
        }

        return stream_copy_to_stream($in, $out, $length) === $length;
    }

    /**
     * Writes all of `$bytes` to `$out`, and says whether they arrived.
     *
     * @param resource $out
     */
    public static function write($out, string $bytes): bool
    {
        $done = 0;
        $length = strlen($bytes);
        while ($done < $length) {
            $written = fwrite($out, $done === 0 ? $bytes : substr($bytes, $done));
            if ($written === false || $written === 0) {
                return false;
            }
            $done += $written;
        }

        return true;
    }
}
