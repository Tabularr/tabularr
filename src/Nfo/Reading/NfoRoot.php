<?php

declare(strict_types=1);

namespace App\Nfo\Reading;

/** The root elements an NFO file is read for. Every other root is left unread. */
enum NfoRoot: string
{
    case Movie = 'movie';
    case Show = 'tvshow';
    case Season = 'season';
    case Episode = 'episodedetails';
    case Album = 'album';
    case Artist = 'artist';

    /** Whether the root speaks of music, whose tags {@see NfoMusicReader} knows. */
    public function isMusic(): bool
    {
        return $this === self::Album || $this === self::Artist;
    }
}
