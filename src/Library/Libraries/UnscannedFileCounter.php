<?php

declare(strict_types=1);

namespace App\Library\Libraries;

use App\Config\Model\MediaKind;
use App\Config\Model\PathMapper;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionLibraryFileCountsRegistry;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;

/**
 * Asks the media servers how many files the folders no scan has read yet hold. Setup's First
 * Scan step shows the count, and a sliced scan sizes the slices it has yet to walk by it. It
 * lists no folder, because a sample of title folders missed by 43% to 420% while a media
 * server answers a count per library. See docs/LIBRARY_SCAN_CONTRACT.md "First scan".
 */
readonly class UnscannedFileCounter
{
    public function __construct(
        private ConnectionRegistry                  $connectionRegistry,
        private ConnectionLibraryFileCountsRegistry $counters,
        private ResultHandler                       $resultHandler,
    ) {}

    /**
     * What the media servers count in `$folders`, each server counting the folders the ones
     * before it left. A library that reaches outside the folders is not counted.
     *
     * @param list<string> $folders normalized folders no scan has read yet
     */
    public function count(array $folders): UnscannedFileCount
    {
        $remaining = $folders;
        $files = 0;
        $musicFiles = 0;
        $sources = [];
        $asked = [];
        foreach ($this->servers() as $connection) {
            $counter = $this->counters->forType($connection->type);
            if ($remaining === [] || $counter === null) {
                continue;
            }
            $asked[] = $connection->name;
            $mapper = (new PathMapper($connection->pathMappings))->withRefusalLog($this->resultHandler, __METHOD__);
            $seen = [];
            // Two libraries over the same folders hold the same files, so one counts.
            $wanted = static function (array $libraryFolders) use ($mapper, $remaining, &$seen): bool {
                /** @var list<string> $libraryFolders */
                sort($libraryFolders);
                $key = implode("\n", $libraryFolders);
                if (isset($seen[$key]) || self::holders($libraryFolders, $mapper, $remaining) === null) {
                    return false;
                }

                return $seen[$key] = true;
            };
            $counted = $counter->count($connection, $wanted)->log($this->resultHandler, __METHOD__);
            if ($counted->isFailure()) {
                continue;
            }
            $covered = [];
            foreach ($counted->getValue() as $library) {
                $covered += self::holders($library->folders, $mapper, $remaining) ?? [];
                $files += $library->files;
                if ($library->kind === MediaKind::Music) {
                    $musicFiles += $library->files;
                }
            }
            if ($covered !== []) {
                $sources[] = $connection->name;
                $remaining = array_values(array_diff($remaining, array_keys($covered)));
            }
        }

        return new UnscannedFileCount(
            $files,
            $musicFiles,
            array_values(array_diff($folders, $remaining)),
            $sources,
            $asked,
        );
    }

    /**
     * The folders that hold a media server library, keyed by folder, or null when the library
     * lies outside them. A library with a folder outside every one is not counted, because its
     * total would hold files the scan does not read.
     *
     * @param list<string> $folders the media server library's folders as it names them
     * @param list<string> $remaining the folders no media server counted yet
     * @return array<string, true>|null
     */
    private static function holders(array $folders, PathMapper $mapper, array $remaining): ?array
    {
        if ($folders === []) {
            return null;
        }
        $holders = [];
        foreach ($folders as $folder) {
            $holder = null;
            foreach ($mapper->toLocalCandidates($folder) as $local) {
                foreach ($remaining as $path) {
                    if (PathNormalizer::isDescendantOrSelf($local, $path)) {
                        $holder = $path;
                        break 2;
                    }
                }
            }
            if ($holder === null) {
                return null;
            }
            $holders[$holder] = true;
        }

        return $holders;
    }

    /** @return list<Connection> the usable connections of every type with a counter, in module order */
    private function servers(): array
    {
        $servers = [];
        foreach ($this->counters->types() as $type) {
            foreach ($this->connectionRegistry->getEnabledConnections($type) as $connection) {
                if ($connection->isUsable()) {
                    $servers[] = $connection;
                }
            }
        }

        return $servers;
    }
}
