<?php

declare(strict_types=1);

namespace App\Connections\Jellyfin\Services;

/**
 * The TV libraries a Jellyfin pass walked, whose episodes it asks about their intro and outro
 * segments when its walks end, see {@see JellyfinFamilySyncService::readSegments()}. One is held by
 * each walk session and dropped with it, so nothing carries over to the next pass.
 */
final class JellyfinFamilySegmentReads
{
    /** @var array<string, true> */
    private array $libraryIds = [];

    public function noteLibrary(string $libraryId): void
    {
        if ($libraryId !== '') {
            $this->libraryIds[$libraryId] = true;
        }
    }

    /** @return list<string> */
    public function libraryIds(): array
    {
        return array_map(strval(...), array_keys($this->libraryIds));
    }
}
