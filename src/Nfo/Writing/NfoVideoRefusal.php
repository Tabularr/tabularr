<?php

declare(strict_types=1);

namespace App\Nfo\Writing;

/** Why a video or an album folder has no NFO file to write. */
enum NfoVideoRefusal
{
    /** It is an extra, or belongs to no movie, series, or album. */
    case NotCovered;

    /** It holds no season and episode number. */
    case NoNumbers;

    /** The tracks of the album folder are of more than one album, whose file would speak for all of them. */
    case SeveralAlbums;

    /** The track lies where its album would have a folder, so no file speaks for it alone. */
    case NoAlbumFolder;
}
