<?php

declare(strict_types=1);

namespace App\MediaProcessing\MusicTags;

use App\Core\Process\WindowsLongPath;

/**
 * Checks that a new copy of an MP4 file finds its audio where the original found it: the first and
 * the last chunk of each track must start with the same bytes in both files. A copy whose `moov`
 * grew moved every chunk, and its offsets moved with them, which this proves.
 */
final class Mp4ChunkCheck
{
    /** The bytes compared at each chunk. */
    private const int SAMPLE_BYTES = 64;

    /** Why the copy's chunks are not where its offsets say, or null when they are. */
    public static function problem(string $original, string $copy): ?string
    {
        $old = self::edges($original);
        $new = self::edges($copy);
        if (is_string($old) || is_string($new)) {
            return 'its chunk offsets could not be read';
        }
        if (count($old['offsets']) !== count($new['offsets'])) {
            return 'it has a different number of chunk offset tables';
        }
        foreach ($old['offsets'] as $index => $edge) {
            // A chunk is compared only up to the end of the box that holds it, so the bytes of the
            // moov box after a last chunk, which the write changed, are not read as audio.
            $length = min(self::SAMPLE_BYTES, $edge['room']);
            $before = Streams::read($old['handle'], $edge['offset'], $length);
            $after = Streams::read($new['handle'], $new['offsets'][$index]['offset'], $length);
            if ($length === 0 || $before === null || $before !== $after) {
                fclose($old['handle']);
                fclose($new['handle']);

                return 'a chunk of its audio is not where its offset table says';
            }
        }
        fclose($old['handle']);
        fclose($new['handle']);

        return null;
    }

    /** @return array{handle: resource, offsets: list<array{offset: int, room: int}>}|string */
    private static function edges(string $path): array|string
    {
        $handle = @fopen(WindowsLongPath::forPhp($path), 'rb');
        $size = @filesize(WindowsLongPath::forPhp($path));
        if ($handle === false || $size === false) {
            return 'it could not be opened';
        }
        $offsets = (new Mp4Container())->edgeOffsets($handle, $size);
        if (is_string($offsets)) {
            fclose($handle);

            return $offsets;
        }

        return ['handle' => $handle, 'offsets' => $offsets];
    }
}
