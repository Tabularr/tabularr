<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Remote;

/**
 * A remote tag as the satellite column stores it, as the user reads it, and as the
 * catalog table keys it.
 *
 * `key` is what a satellite value equals. Sonarr, Radarr and Lidarr store numeric tag
 * ids in `mediamanager_titles.tags_json`, and the media servers store label names in
 * `mediaserver_titles.labels_json`. Mirroring a push writes `key`, so a gateway returning
 * anything else would desynchronize the column it updates.
 *
 * `catalogId` is the `remote_tag_id` of `mediamanager_tags` or `mediaserver_labels`, which for
 * Plex is the numeric label key.
 */
final readonly class RemoteTagIdentity
{
    public function __construct(
        public string $key,
        public string $label,
        public ?string $catalogId = null,
    ) {}

    public function catalogId(): string
    {
        return $this->catalogId ?? $this->key;
    }
}
