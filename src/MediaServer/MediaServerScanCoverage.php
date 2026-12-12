<?php

declare(strict_types=1);

namespace App\MediaServer;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRepository;
use App\Connections\Registry\ConnectionTypeCatalog;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ListWords;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\LibraryPathCache;
use App\MediaServer\Support\MediaServerPathPolicy;

/**
 * Names the media server types that serve none of a scan's folders, so the scan leaves their
 * phases out. See docs/LIBRARY_SCAN_CONTRACT.md "A scan asks only the media servers its folders
 * name".
 *
 * A type serves a folder when a library path over it names one of the type's connections. The
 * answer comes from the library paths alone, so it sends no request. Nothing is left out when a
 * folder lies over no library path, or over one that names no media server, or when the library
 * paths cannot be read.
 */
class MediaServerScanCoverage
{
    public function __construct(
        private readonly ConnectionRegistry   $connectionRegistry,
        private readonly ConnectionRepository $connectionRepository,
        private readonly LibraryPathCache     $libraryPathCache,
        private readonly ResultHandler        $resultHandler,
        private readonly LoggerInterface      $logger,
    ) {}

    /**
     * The types among `$types` that serve none of `$folders`, each logged with its reason.
     *
     * @param list<string> $types connection types of media servers
     * @param list<string> $folders the scanned folders, as local paths
     * @return list<string>
     */
    public function typesLeftOut(array $types, array $folders): array
    {
        if ($types === [] || $folders === []) {
            return [];
        }
        $named = $this->libraryPathPolicy(__METHOD__)?->connectionsOver($folders);
        if ($named === null) {
            return [];
        }

        $leftOut = [];
        foreach ($types as $type) {
            $connections = $this->connectionRegistry->getEnabledConnections($type);
            if ($connections === [] || $this->anyNamed($connections, $named)) {
                continue;
            }
            $leftOut[] = $type;
            $this->logger->info(sprintf(
                '%s takes no part in this scan, because no library path over the scanned folders names %s.',
                ConnectionTypeCatalog::label($type),
                ListWords::firstAndMore(array_map(static fn(Connection $connection): string => $connection->name, $connections)),
            ), LogCategory::forClass(self::class));
        }

        return $leftOut;
    }

    /**
     * Whether a library path over one of `$folders` names `$connection`, which is whether the
     * scan asks it. A folder over no library path, or over one that names no media server,
     * leaves no connection out, as {@see typesLeftOut()} leaves no type out then.
     *
     * @param list<string> $folders the scanned folders, as local paths
     */
    public function serves(Connection $connection, array $folders): bool
    {
        if ($folders === []) {
            return true;
        }
        $named = $this->libraryPathPolicy(__METHOD__)?->connectionsOver($folders);

        return $named === null || $this->anyNamed([$connection], $named);
    }

    /**
     * @param list<Connection> $connections
     * @param list<int> $named
     */
    private function anyNamed(array $connections, array $named): bool
    {
        foreach ($connections as $connection) {
            $id = $this->connectionRepository->getIdByConfigKey($connection->id)->log($this->resultHandler, __METHOD__);
            // A connection whose row cannot be read is not ruled out, so it counts as named.
            if ($id->isFailure() || $id->getValue() < 1 || in_array($id->getValue(), $named, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The media servers each library path names, or null when the library paths cannot be
     * read, which is logged.
     */
    private function libraryPathPolicy(string $origin): ?MediaServerPathPolicy
    {
        $read = $this->libraryPathCache->getAll()->log($this->resultHandler, $origin);

        return $read->isFailure() ? null : MediaServerPathPolicy::fromLibraryPathRows($read->getValue());
    }
}
