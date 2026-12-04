<?php

declare(strict_types=1);

namespace App\Core\Files;

/**
 * The edge hash of a file: `xxh3_64` of its first 64 KB followed by `xxh3_64` of its last 64 KB,
 * 16 bytes in all.
 *
 * It is what a library scan keeps of each file in `media_files.edge_hash` to find the file again
 * after a move, which {@see \App\Library\Scanner\EdgeHashProcessor} computes, and what
 * {@see FileStamp} compares on a mount whose file numbers do not last, where another file of
 * the same size and modified time would otherwise pass for the one a task read.
 */
final class EdgeHash
{
    /** The bytes read at each end of a file. */
    public const int CHUNK_BYTES = 65536;

    /** The edge hash of a file whose first and last chunks are `$first` and `$last`. */
    public static function of(string $first, string $last): string
    {
        return hash('xxh3', $first, true) . hash('xxh3', $last, true);
    }

    /**
     * The edge hash of the open file `$handle`, which is `$size` bytes long, or null when a chunk
     * cannot be read whole. The handle's position is put back, so a caller that goes on reading
     * from it reads where it was.
     *
     * @param resource $handle
     */
    public static function ofHandle($handle, int $size): ?string
    {
        $position = @ftell($handle);
        try {
            $firstLength = min(self::CHUNK_BYTES, max(0, $size));
            $first = self::chunk($handle, 0, $firstLength);
            if ($first === null) {
                return null;
            }
            $last = $size <= self::CHUNK_BYTES ? $first : self::chunk($handle, $size - self::CHUNK_BYTES, self::CHUNK_BYTES);

            return $last === null ? null : self::of($first, $last);
        } finally {
            if (is_int($position)) {
                @fseek($handle, $position);
            }
        }
    }

    /**
     * The edge hash of the file at `$path`, read now, or null when it cannot be opened or read
     * whole.
     */
    public static function ofPath(string $path, int $size): ?string
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return null;
        }
        try {
            return self::ofHandle($handle, $size);
        } finally {
            @fclose($handle);
        }
    }

    /**
     * `$length` bytes from `$offset`, or null when fewer come back, because a short read gives
     * another hash than the same file read whole.
     *
     * @param resource $handle
     */
    private static function chunk($handle, int $offset, int $length): ?string
    {
        if ($length === 0) {
            return '';
        }
        if (@fseek($handle, $offset) !== 0) {
            return null;
        }
        $data = '';
        while (strlen($data) < $length) {
            $part = @fread($handle, max(1, $length - strlen($data)));
            if ($part === false || $part === '') {
                return null;
            }
            $data .= $part;
        }

        return $data;
    }
}
