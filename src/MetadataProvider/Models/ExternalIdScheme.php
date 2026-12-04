<?php

declare(strict_types=1);

namespace App\MetadataProvider\Models;

/**
 * The id schemes a title carries from its sources, which a metadata provider reads or
 * converts. The values are the keys `FolderIdParser` answers.
 */
enum ExternalIdScheme: string
{
    case Tmdb = 'tmdb';
    case Tvdb = 'tvdb';
    case Imdb = 'imdb';

    /** The name of the site that gives out the ids, as a line in the task log names it. */
    public function label(): string
    {
        return match ($this) {
            self::Tmdb => 'TMDB',
            self::Tvdb => 'TVDB',
            self::Imdb => 'IMDb',
        };
    }
}
