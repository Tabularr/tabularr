<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Remote;

/**
 * One title as the remote application addresses it.
 *
 * Plex's batch edit changes nothing without the exact `libraryId` and `libraryType`.
 * `sharesRemoteItem` says another title keeps the same Sonarr or Radarr item id, so the
 * gateway reads whether the service holds the item at `titlePath` before it sends.
 * `externalId` is the id the title had at its provider when the row was read, which is the
 * TheTVDB id of a Sonarr series, the TMDB id of a Radarr movie, and the MusicBrainz id of a
 * Lidarr artist. The gateway sends only to an item id that still answers with it.
 */
final readonly class RemoteTagItem
{
    public function __construct(
        public int $mediaTitleId,
        public string $remoteId,
        public ?string $libraryId = null,
        public ?string $libraryType = null,
        public ?string $titlePath = null,
        public bool $sharesRemoteItem = false,
        public ?string $externalId = null,
    ) {}
}
