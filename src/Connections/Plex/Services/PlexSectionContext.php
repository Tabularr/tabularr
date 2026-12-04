<?php

declare(strict_types=1);

namespace App\Connections\Plex\Services;

/**
 * The Plex section a walk step is working in, passed beside the
 * {@see \App\MediaServer\Sync\MediaServerSyncRun} through the {@see PlexSyncService} walk
 * helpers. `$sectionKey` builds section-scoped URLs, `$sectionId` is what the satellites
 * store, and `$sectionTitle` names the section on the progress line and nowhere else.
 */
final readonly class PlexSectionContext
{
    public function __construct(
        public string $sectionKey,
        public ?int   $sectionId,
        public string $sectionTitle = '',
    ) {}

    /**
     * This section's id in the shape the shared satellites store it, which is TEXT because
     * the `mediaserver_*` family also holds GUID-keyed Jellyfin and Emby library ids. Plex's
     * are integers, so this is a plain stringification. Null stays null, meaning Plex
     * omitted `librarySectionID`.
     */
    public function libraryId(): ?string
    {
        return $this->sectionId === null ? null : (string) $this->sectionId;
    }
}
