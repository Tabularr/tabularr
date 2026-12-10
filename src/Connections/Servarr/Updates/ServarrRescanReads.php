<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Updates;

/**
 * The titles a Sonarr or Radarr rescan read after the app changed or renamed their files, which
 * {@see ServarrSyncCoordinator} reads again once every rescan has ended.
 *
 * A file Sonarr or Radarr reads again under a new name gets a new file ID, and its quality is
 * read again from the name, so Release Info would show the old ID and quality until Get Latest
 * from Media Managers ran. Each title is held once, by its connection type.
 */
final class ServarrRescanReads
{
    /** @var array<string, array<string, string>> type => normalized title path => title path */
    private array $titles = [];

    public function add(string $type, string $titlePath): void
    {
        $this->titles[$type][$titlePath] = $titlePath;
    }

    /** @return array<string, list<string>> */
    public function byType(): array
    {
        return array_map(static fn(array $paths): array => array_values($paths), $this->titles);
    }
}
