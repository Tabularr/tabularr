<?php

declare(strict_types=1);

namespace App\Library\TitleNames;

/**
 * An album's name as its tracks' tags give it. The tags are those of the album's first track,
 * whose album may name its disc, as `Tides (Disc 1)` does, and the album is the whole set.
 */
final class AlbumTagName
{
    /** An album's name without the disc's number a track's tag puts at its end, or the name as it is when nothing else is left. */
    public static function withoutDisc(string $album): string
    {
        $album = trim($album);
        $bare = trim(preg_replace('/[\s\-:,]*[(\[]?\s*(?:disc|disk|cd)\s*\d+(?:\s*(?:of|\/)\s*\d+)?\s*[)\]]?$/iu', '', $album) ?? $album);

        return $bare === '' ? $album : $bare;
    }
}
