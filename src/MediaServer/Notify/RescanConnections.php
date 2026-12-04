<?php

declare(strict_types=1);

namespace App\MediaServer\Notify;

use App\Config\Model\LibraryPath;
use App\Config\Registry\LibraryRegistry;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypeCatalog;
use App\Core\Utils\PathNormalizer;

/**
 * The connections Ask Connections to Rescan asks about a folder, and no others.
 *
 * A library path names the media manager it is bound to and the media servers that hold it. A
 * folder is covered by the path it is under, and by every path under it. See
 * docs/MEDIA_MANAGERS.md "Rescan and rename".
 */
final readonly class RescanConnections
{
    public function __construct(
        private LibraryRegistry    $libraryRegistry,
        private ConnectionRegistry $connectionRegistry,
    ) {}

    /**
     * The connections that cover any of the paths, the media managers first.
     *
     * @param list<string> $paths
     * @return list<Connection>
     */
    public function covering(array $paths, bool $mediaManagers = true, bool $mediaServers = true): array
    {
        $covered = [];
        foreach ($paths as $path) {
            $own = $this->libraryRegistry->findLibraryPathForPath($path);
            $covered = [...$covered, ...($own === null ? [] : [$own]), ...$this->pathsUnder($path)];
        }

        return [
            ...($mediaManagers ? $this->mediaManagersOf($covered) : []),
            ...($mediaServers ? $this->mediaServersOf($covered) : []),
        ];
    }

    /**
     * The names a person reads, the media managers first.
     *
     * @param list<string> $paths
     * @return list<string>
     */
    public function namesCovering(array $paths, bool $mediaManagers = true, bool $mediaServers = true): array
    {
        return array_values(array_unique(array_map(self::nameOf(...), $this->covering($paths, $mediaManagers, $mediaServers))));
    }

    /**
     * The library paths at or below the folder, which a run over the folder takes whole.
     *
     * @return list<LibraryPath>
     */
    public function pathsUnder(string $folder): array
    {
        return array_values(array_filter(
            $this->allPaths(),
            static fn(LibraryPath $path): bool => PathNormalizer::isAncestorOrEqualOnDisk($folder, $path->path),
        ));
    }

    /** @return list<LibraryPath> */
    public function allPaths(): array
    {
        $paths = [];
        foreach ($this->libraryRegistry->getLibraries() as $library) {
            $paths = [...$paths, ...array_values($library->paths)];
        }

        return $paths;
    }

    /**
     * @param list<LibraryPath> $paths
     * @return list<Connection>
     */
    public function mediaManagersOf(array $paths): array
    {
        return $this->usable(
            array_map(static fn(LibraryPath $path): string => $path->connectionId ?? '', $paths),
            ConnectionRole::MediaManager,
        );
    }

    /** A connection's name, or its product's when it was saved without one. */
    public static function nameOf(Connection $connection): string
    {
        return ConnectionTypeCatalog::displayName($connection->name, $connection->type);
    }

    /**
     * @param list<LibraryPath> $paths
     * @return list<Connection>
     */
    private function mediaServersOf(array $paths): array
    {
        $keys = [];
        foreach ($paths as $path) {
            $keys = [...$keys, ...$path->mediaServers];
        }

        return $this->usable($keys, ConnectionRole::MediaServer);
    }

    /**
     * @param list<string> $keys
     * @return list<Connection>
     */
    private function usable(array $keys, ConnectionRole $role): array
    {
        $connections = [];
        foreach (array_unique($keys) as $key) {
            $connection = $key === '' ? null : $this->connectionRegistry->getConnection($key);
            if ($connection !== null && $connection->isUsable() && ConnectionRole::forType($connection->type) === $role) {
                $connections[] = $connection;
            }
        }

        return $connections;
    }
}
