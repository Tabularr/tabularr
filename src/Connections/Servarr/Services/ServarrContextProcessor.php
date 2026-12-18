<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Services;

use App\Config\Registry\LibraryRegistry;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ScanRequests;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Scanner\FolderIdParser;
use App\MediaManager\Models\MediaManagerPathConnection;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;

class ServarrContextProcessor
{
    public function __construct(
        private readonly ConnectionRegistry     $connectionRegistry,
        private readonly LibraryRegistry        $libraryRegistry,
        private readonly MediaManagerSatelliteRepository $mediaManagerSatelliteRepository,
        private readonly LoggerInterface        $logger,
    ) {}

    public function create(string $titlePath): ?ServarrContext
    {
        $resolved = $this->resolveConnectionForPath($titlePath);
        if ($resolved === null) {
            return null;
        }
        [$connection, $dbId] = $resolved;

        $type = strtolower($connection->type);
        $meta = ServarrTypeMeta::forType($type);
        if ($meta === null) {
            $this->logger->debug(
                'Unsupported connection type "'
                . $type . '" for path: ' . LogText::path($titlePath),
                LogCategory::forClass(self::class),
            );
            return null;
        }

        $baseUrl = $this->connectionRegistry->buildConnectionBaseUrl($connection);
        if ($baseUrl === '') {
            return null;
        }

        return new ServarrContext(
            $meta,
            $titlePath,
            $baseUrl,
            $connection->apiKey,
            $dbId,
            $connection->name,
            $this->pathMappingsFor($connection),
            $this->scanRequestsFor($connection),
            $connection->id,
        );
    }

    /**
     * The library paths an enabled media manager connection covers, limited to connections
     * of `$type` when one is given. It reads both sources {@see create()} resolves through,
     * so a title under none of these paths never gets a context.
     *
     * @return list<string>
     */
    public function coveredLibraryPaths(?string $type = null): array
    {
        $paths = [];
        foreach ($this->libraryPathConnections() as $entry) {
            if ($type === null || strtolower($entry->type) === $type) {
                $paths[$entry->candidatePath] = true;
            }
        }
        foreach ($this->libraryRegistry->getLibraries() as $library) {
            foreach ($library->paths as $libraryPath) {
                $connection = $this->connectionRegistry->getConnection($libraryPath->connectionId);
                if ($connection !== null && $connection->enabled && ($type === null || strtolower($connection->type) === $type)) {
                    $paths[PathNormalizer::normalize($libraryPath->path)] = true;
                }
            }
        }
        unset($paths['']);

        return array_keys($paths);
    }

    /**
     * The library paths assigned to a usable connection of `$type`. It joins the database rows
     * and the library registry's paths {@see create()} resolves through, so a failed read of the rows,
     * or an assignment they do not hold yet, leaves every path the registry names.
     *
     * @return list<string>
     */
    public function assignedLibraryPaths(string $type): array
    {
        $paths = [];
        foreach ($this->libraryPathConnections() as $entry) {
            if (strtolower($entry->type) === $type && $entry->toConnection()->isUsable()) {
                $paths[$entry->candidatePath] = true;
            }
        }
        foreach ($this->libraryRegistry->getLibraries() as $library) {
            foreach ($library->paths as $libraryPath) {
                $connection = $this->connectionRegistry->getConnection($libraryPath->connectionId);
                if ($connection !== null && $connection->isUsable() && strtolower($connection->type) === $type) {
                    $paths[PathNormalizer::normalize($libraryPath->path)] = true;
                }
            }
        }
        unset($paths['']);

        return array_map(strval(...), array_keys($paths));
    }

    /**
     * The database ids of the usable connections of `$type`, which a connection's context
     * carries as {@see ServarrContext::getDbId()}. A connection the database does not hold yet
     * has none and is left out.
     *
     * @return list<int>
     */
    public function usableConnectionIds(string $type): array
    {
        $ids = [];
        foreach ($this->connectionRegistry->getConnections() as $connection) {
            if (!$connection->isUsable() || strtolower($connection->type) !== $type || $connection->id === '') {
                continue;
            }
            $id = $this->mediaManagerSatelliteRepository->getConnectionIdByConfigKey($connection->id);
            if ($id->isSuccess() && $id->getValue() > 0) {
                $ids[] = $id->getValue();
            }
        }

        return $ids;
    }

    /** Returns the service's folder id, or its IMDb second choice for Sonarr and Radarr. */
    public function extractExternalId(string $titlePath, string $idType): ?string
    {
        $ids = FolderIdParser::parse($titlePath);
        $id = match (strtolower($idType)) {
            'tvdb' => $ids['tvdb'] ?? $ids['imdb'],
            'tmdb' => $ids['tmdb'] ?? $ids['imdb'],
            'imdb' => $ids['imdb'],
            default => null,
        };
        return $id === null ? null : (string) $id;
    }

    // Private.

    /**
     * The connection's path-mapping rules, always read from the connection registry.
     *
     * The connection reaching {@see create()} may have come from the `connections` table
     * ({@see \App\MediaManager\Models\MediaManagerPathConnection::toConnection()}), whose model
     * carries no mappings, because they are kept in the row's settings rather than a column of
     * their own. Resolving them here by config key
     * means both branches of {@see resolveConnectionForPath()} produce a context that can
     * translate, instead of one that cannot.
     *
     * @return list<array{remote: string, local: string}>
     */
    private function pathMappingsFor(Connection $connection): array
    {
        if ($connection->pathMappings !== []) {
            return $connection->pathMappings;
        }

        return $this->connectionRegistry->getConnection($connection->id)->pathMappings ?? [];
    }

    /**
     * The connection's Scan Requests choice, always read from the connection registry.
     *
     * Same reason {@see pathMappingsFor()} exists. A connection resolved through the
     * `connections` table ({@see \App\MediaManager\Models\MediaManagerPathConnection::toConnection()})
     * carries the constructor default, because that table has no column for the choice, which
     * is kept in the row's settings. Reading the value object's own choice there would
     * report every *arr as Off, which disables the media manager box on the dialogs and skips
     * the rescan on a run that asked for one. The value object's choice stands in only when
     * no config entry answers to the key.
     */
    private function scanRequestsFor(Connection $connection): ScanRequests
    {
        return $this->connectionRegistry->getConnection($connection->id)->scanRequests
            ?? $connection->scanRequests;
    }

    /**
     * The database's library path rows of the media managers, or none when they do not read.
     * The failure is logged, which makes it an Events row, and the callers keep every path
     * the library registry names, so a failed read narrows the paths to the registry's rather than to none.
     *
     * @return list<MediaManagerPathConnection>
     */
    private function libraryPathConnections(): array
    {
        $connections = $this->mediaManagerSatelliteRepository->getLibraryPathConnections()->log(new ResultHandler($this->logger), __METHOD__);

        return $connections->isSuccess() ? $connections->getValue() : [];
    }

    /**
     * Resolve connection data for a title path. Tries the database first, through library_paths
     * to connections, then falls back to the library registry. Returns the resolved connection settings
     * together with the connections-table id, which the config value object cannot carry, or
     * null when the path maps to no connection.
     *
     * @return array{0: Connection, 1: int|null}|null  [connection, db_id]
     */
    private function resolveConnectionForPath(string $titlePath): ?array
    {
        // Primary: the database, library_paths to connections.
        $dbConnection = $this->mediaManagerSatelliteRepository->resolveMediaManagerConnectionForPath($titlePath);
        if ($dbConnection !== null) {
            return [$dbConnection->toConnection(), $dbConnection->id ?: null];
        }

        // Fallback: the library registry.
        $connection = $this->libraryRegistry->resolveConnectionForPath($titlePath);
        if ($connection === null) {
            return null;
        }

        $dbId = null;
        if ($connection->id !== '') {
            $result = $this->mediaManagerSatelliteRepository->getConnectionIdByConfigKey($connection->id);
            $dbId = $result->isSuccess() ? $result->getValue() : null;
        }

        return [$connection, $dbId];
    }
}
