<?php

declare(strict_types=1);

namespace App\MediaServer;

use App\Config\Loading\ConfigNormalizer;
use App\Config\Model\PathMapper;
use App\Connections\Registry\ConnectionProperty;
use App\Connections\Registry\ConnectionRepository;
use App\Connections\Registry\FolderWatchStatus;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\LibraryPathCache;
use App\MediaServer\Support\MediaServerPathPolicy;
use App\MediaServer\Sync\MediaServerSyncPipeline;

/** Stores folder monitoring discoveries without changing a connection's configured choices. */
class FolderWatchStatusStore
{
    public function __construct(
        private readonly ConnectionRepository $connections,
        private readonly LibraryPathCache $paths,
        private readonly ResultHandler $resultHandler,
    ) {}

    /** @return array<string, FolderWatchStatus> */
    public function statuses(): array
    {
        $statuses = $this->connections->folderWatchStatuses()->log($this->resultHandler, __METHOD__);
        return $statuses->isFailure() ? [] : $statuses->getValue();
    }

    public function record(int $connectionId, FolderWatchStatus $status): void
    {
        if ($connectionId > 0) {
            $this->connections->mergeProperties($connectionId, [ConnectionProperty::WatchesFolders->value => $status->value])
                ->log($this->resultHandler, __METHOD__);
        }
    }

    /** @param list<array<array-key, mixed>>|null $libraries */
    public function recordJellyfin(int $connectionId, PathMapper $mapper, ?array $libraries): void
    {
        // Library paths that cannot be read say nothing about which libraries are the
        // server's, so the status is Unknown, as it is when the server's libraries cannot be
        // read. A status found earlier would read as what this check found, and Test Connection
        // answers with it.
        $paths = $this->libraryPathPolicy(__METHOD__)?->pathsFor($connectionId);
        if ($paths === null) {
            $this->record($connectionId, FolderWatchStatus::Unknown);
            return;
        }
        $states = [];
        foreach ($libraries ?? [] as $library) {
            $locations = array_values(array_filter((array) ($library['Locations'] ?? []), is_string(...)));
            if (!MediaServerSyncPipeline::overlapsAnyPath($locations, $mapper, $paths)) {
                continue;
            }
            $options = is_array($library['LibraryOptions'] ?? null) ? $library['LibraryOptions'] : [];
            $enabled = $options['EnableRealtimeMonitor'] ?? null;
            $states[] = is_bool($enabled) ? $enabled : null;
        }
        $status = self::fromLibraryStates($states);
        $this->record($connectionId, $status);
    }

    /** @param list<bool|null> $states */
    public static function fromLibraryStates(array $states): FolderWatchStatus
    {
        if ($states === [] || in_array(null, $states, true)) {
            return FolderWatchStatus::Unknown;
        }
        if (!in_array(false, $states, true)) {
            return FolderWatchStatus::Yes;
        }
        return in_array(true, $states, true) ? FolderWatchStatus::Some : FolderWatchStatus::No;
    }

    /** @param array<string, mixed> $definition */
    public function idForTest(array $definition): int
    {
        $key = Cast::toString($definition['_prev_id'] ?? $definition['_orig_id'] ?? $definition['id'] ?? '');
        $id = $this->connections->getIdByConfigKey($key)->log($this->resultHandler, __METHOD__);
        return $id->isFailure() ? 0 : $id->getValue();
    }

    /**
     * @param array<string, mixed> $definition
     * @param list<array<array-key, mixed>>|null $libraries
     */
    public function recordJellyfinTest(array $definition, ?array $libraries): void
    {
        $this->recordJellyfin(
            $this->idForTest($definition),
            (new PathMapper(ConfigNormalizer::normalizePathMappings($definition['path_mappings'] ?? null)))->withRefusalLog($this->resultHandler, __METHOD__),
            $libraries,
        );
    }

    /**
     * The media servers each library path names, or null when the library paths cannot be
     * read, which is logged.
     */
    private function libraryPathPolicy(string $origin): ?MediaServerPathPolicy
    {
        $read = $this->paths->getAll()->log($this->resultHandler, $origin);

        return $read->isFailure() ? null : MediaServerPathPolicy::fromLibraryPathRows($read->getValue());
    }
}
