<?php

declare(strict_types=1);

namespace App\Web\Repositories;

/**
 * The title facts the right-click Copy submenu copies. An ID the title lacks is empty, and only
 * an album carries the MusicBrainz artist, release group and release.
 */
final readonly class MediaCopyTitle
{
    public function __construct(
        public int $id,
        public string $title,
        public int $year,
        public string $kind,
        public string $path,
        public string $tvdbId,
        public string $tmdbId,
        public string $imdbId,
        public string $musicBrainzArtistId = '',
        public string $musicBrainzReleaseGroupId = '',
        public string $musicBrainzReleaseId = '',
    ) {}
}
