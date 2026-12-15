<?php

declare(strict_types=1);

namespace App\MediaManager\Models;

use App\Config\Model\MediaKind;
use App\Config\Model\SonarrSeriesType;

/**
 * One title to add to a media manager, as this app last knew it.
 *
 * The folder is the app's own spelling of where the title's files sat: the series or movie
 * folder, or for music the artist folder. Its parent is the root folder the title goes under.
 * Music adds an artist, and `$albumsToMonitor` names the release groups it monitors.
 */
final readonly class MediaManagerTitleAddition
{
    /**
     * @param list<string> $albumsToMonitor MusicBrainz release group ids, for music only.
     * @param SonarrSeriesType|null $seriesType The type a series is added with, or null to leave it to Sonarr, which adds it as Standard.
     */
    public function __construct(
        public MediaKind $kind,
        public string $title,
        public string $folder,
        public string $qualityProfile,
        public bool $monitored,
        public bool $search,
        public ?int $tvdbId = null,
        public ?int $tmdbId = null,
        public ?string $musicbrainzArtistId = null,
        public array $albumsToMonitor = [],
        public ?SonarrSeriesType $seriesType = null,
        public bool $seasonFolders = true,
    ) {}
}
