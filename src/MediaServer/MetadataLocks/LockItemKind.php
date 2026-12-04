<?php

declare(strict_types=1);

namespace App\MediaServer\MetadataLocks;

use App\Core\Utils\CountFormatter;

/** What an item of a media server is. */
enum LockItemKind: string
{
    case Episode = 'episode';
    case Season = 'season';
    case Show = 'show';
    case Movie = 'movie';

    /**
     * Whether the item is one a file of the library is, which an episode and a movie are. A season and
     * a series hold such items.
     */
    public function isOfAFile(): bool
    {
        return $this === self::Episode || $this === self::Movie;
    }

    /** How many of them, as in "13 episodes" or "1 series". */
    public function counted(int $count): string
    {
        return match ($this) {
            self::Episode => CountFormatter::withNoun($count, 'episode', 'episodes'),
            self::Season  => CountFormatter::withNoun($count, 'season', 'seasons'),
            self::Show    => CountFormatter::withNoun($count, 'series', 'series'),
            self::Movie   => CountFormatter::withNoun($count, 'movie', 'movies'),
        };
    }
}
