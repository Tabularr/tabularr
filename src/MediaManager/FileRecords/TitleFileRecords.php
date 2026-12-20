<?php

declare(strict_types=1);

namespace App\MediaManager\FileRecords;

use App\Core\Utils\PathNormalizer;

/**
 * The files a media manager records for one title, by the paths Tabularr knows them at.
 *
 * Two records can name one path for a moment, as when the media manager renamed a file to the path of
 * another one that Tabularr renamed itself.
 */
final readonly class TitleFileRecords
{
    /**
     * @param int $connectionId The connection that holds the title.
     * @param int $itemId The title's ID at the media manager.
     * @param string $manager The connection as a person knows it, such as Lab Sonarr.
     * @param array<string, non-empty-list<ManagedFileRecord>> $byPath By {@see PathNormalizer::onDiskKey()} of the path.
     * @param array<string, string> $paths The paths, by the same keys.
     * @param bool $changesTogether Whether the rename of one file can change what is recorded for the others, as in Lidarr, which reads every file of an album as new once one is, and in Radarr, which shows the file it read last.
     */
    public function __construct(
        public int $connectionId,
        public int $itemId,
        public string $manager,
        public array $byPath,
        public array $paths = [],
        public bool $changesTogether = false,
    ) {}

    /** The record at the path, the one with the ID `$preferred` when two name it, or null. */
    public function at(string $path, int $preferred = 0): ?ManagedFileRecord
    {
        $records = $this->byPath[PathNormalizer::onDiskKey($path)] ?? [];

        return array_find($records, static fn(ManagedFileRecord $record): bool => $record->id === $preferred) ?? $records[count($records) - 1] ?? null;
    }

    /** @return list<ManagedFileRecord> */
    public function all(): array
    {
        return array_merge(...array_values($this->byPath));
    }
}
