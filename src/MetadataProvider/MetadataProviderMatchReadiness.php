<?php

declare(strict_types=1);

namespace App\MetadataProvider;

use App\Config\Registry\LibraryRegistry;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRepository;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\MediaServer\MediaServerHeldFolders;
use App\MediaServer\Repositories\MediaServerTitleAbsenceRepository;
use App\MetadataProvider\Models\MetadataProviderTitleSources;
use App\MetadataProvider\Repositories\MetadataProviderSourceIdRepository;

/**
 * Decides which titles the matcher may search: those no usable media manager or media server
 * covers, and those every covering one has answered for without an id.
 *
 * The library path's media manager covers its titles, and has answered when it holds the title
 * or recorded a probe that found nothing. A media server the path names covers a title one of
 * its library folders holds, and has answered when it holds the title or when a wait for it to
 * list the title's changed file ended unlisted. A library only Plex covers therefore waits for
 * Plex, and never hands Plex's job to the matcher.
 */
class MetadataProviderMatchReadiness
{
    public function __construct(
        private readonly LibraryRegistry $libraries,
        private readonly ConnectionRegistry $connections,
        private readonly ConnectionRepository $connectionRepository,
        private readonly MetadataProviderSourceIdRepository $sourceIds,
        private readonly MediaServerHeldFolders $heldFolders,
        private readonly ResultHandler $resultHandler,
        private readonly MediaServerTitleAbsenceRepository $absences,
    ) {}

    /**
     * The given titles the matcher may search now. A title whose answers cannot be read waits.
     *
     * A server's library folders are read once per pass, and only for a title that server has
     * not answered for. A server that cannot say which folders it holds covers every title its
     * path names.
     *
     * @param array<int, MetadataProviderTitleSources> $titles Keyed by title id.
     * @return list<int>
     */
    public function ready(MetadataProviderSyncContext $context, array $titles): array
    {
        if ($titles === []) {
            return [];
        }
        $answered = $this->sourceIds->answeredFor(array_keys($titles))->log($this->resultHandler, __METHOD__);
        $absent = $this->absences->absentFrom(array_keys($titles))->log($this->resultHandler, __METHOD__);
        if ($answered->isFailure() || $absent->isFailure()) {
            return [];
        }

        $ids = [];
        $ready = [];
        foreach ($titles as $titleId => $sources) {
            $held = $answered->getValue()[$titleId] ?? ['connections' => [], 'probed' => false];
            $absentFrom = $absent->getValue()[$titleId] ?? [];
            $waiting = false;
            foreach ($this->covering($sources->titlePath, $ids) as ['id' => $connectionId, 'manager' => $manager, 'connection' => $connection]) {
                if (in_array($connectionId, $held['connections'], true)
                    || ($manager && $held['probed'])
                    || (!$manager && in_array($connectionId, $absentFrom, true))) {
                    continue;
                }
                if ($manager || $this->serverHolds($context, $connection, $sources->titlePath)) {
                    $waiting = true;
                    break;
                }
            }
            if (!$waiting) {
                $ready[] = $titleId;
            }
        }

        return $ready;
    }

    /** Whether one of the server's library folders holds the title path, or the server cannot say. */
    private function serverHolds(MetadataProviderSyncContext $context, Connection $server, string $titlePath): bool
    {
        if (!array_key_exists($server->id, $context->serverFolders)) {
            $context->serverFolders[$server->id] = $this->heldFolders->heldFolders($server);
        }
        $folders = $context->serverFolders[$server->id];

        return $folders === null || array_any($folders, static fn(string $folder): bool => PathNormalizer::pathsOverlap($titlePath, $folder));
    }

    /**
     * The usable media manager and media servers a library path assigns to a title path.
     *
     * @param array<string, int> $ids Database ids by connection config key, filled as they are read.
     * @return list<array{id: int, manager: bool, connection: Connection}>
     */
    private function covering(string $titlePath, array &$ids): array
    {
        $library = $this->libraries->findLibraryPathForPath($titlePath);
        if ($library === null) {
            return [];
        }
        $keys = $library->connectionId === null || $library->connectionId === '' ? [] : [$library->connectionId => true];
        foreach ($library->mediaServers as $key) {
            $keys[$key] ??= false;
        }

        $out = [];
        foreach ($keys as $key => $manager) {
            $connection = $this->connections->getConnection((string) $key);
            if ($connection === null || !$connection->isUsable()) {
                continue;
            }
            if (!isset($ids[$connection->id])) {
                $id = $this->connectionRepository->getIdByConfigKey($connection->id)->log($this->resultHandler, __METHOD__);
                $ids[$connection->id] = $id->isSuccess() ? $id->getValue() : 0;
            }
            if ($ids[$connection->id] > 0) {
                $out[] = ['id' => $ids[$connection->id], 'manager' => $manager, 'connection' => $connection];
            }
        }

        return $out;
    }
}
