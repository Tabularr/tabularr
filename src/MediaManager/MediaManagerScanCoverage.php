<?php

declare(strict_types=1);

namespace App\MediaManager;

use App\Config\Registry\ProviderAvailability;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionTypeCatalog;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ListWords;
use App\Core\Utils\MountMapResolver;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\MediaManager\Repositories\MediaManagerTitleRepository;

/**
 * Names the media manager types assigned to none of a scan's folders, so the scan leaves their
 * phases out. See docs/LIBRARY_SCAN_CONTRACT.md "A scan asks only the media managers its folders
 * are assigned to".
 *
 * A title is read by the connection its library path is assigned to and by no other. So a type
 * is kept when a library path over a folder is assigned to a usable connection of it, and the
 * answer sends no request.
 */
class MediaManagerScanCoverage
{
    private readonly HostPlatform $platform;

    public function __construct(
        private readonly ProviderAvailability        $providerAvailability,
        private readonly MediaManagerPathContexts    $pathContexts,
        private readonly MountMapResolver            $mountMapResolver,
        private readonly MediaManagerTitleRepository $titles,
        private readonly ResultHandler               $resultHandler,
        private readonly LoggerInterface             $logger,
        ?HostPlatform                                $platform = null,
    ) {
        $this->platform = $platform ?? HostPlatform::current();
    }

    /**
     * The types among `$types` assigned to none of `$folders`, each logged with its reason.
     *
     * A library path lies over a folder that is it, inside it, or around it. A folder is tried
     * as it is spelled and through the client mounts, and names compare as this host compares
     * them, so every path the sync resolves to a connection is matched.
     *
     * @param list<string> $types connection types of media managers
     * @param list<string> $folders the scanned folders, files, and changed title folders
     * @return list<string>
     */
    public function typesLeftOut(array $types, array $folders): array
    {
        $keys = $this->folderKeys($folders);
        if ($types === [] || $keys === []) {
            return [];
        }

        $leftOut = [];
        foreach ($types as $type) {
            $connections = $this->providerAvailability->usableConnections($type);
            if ($connections === [] || $this->isAssignedOver($type, $keys)) {
                continue;
            }
            $leftOut[] = $type;
            $this->logger->info(sprintf(
                '%s takes no part in this scan, because no library path over the scanned folders is assigned to %s.',
                ConnectionTypeCatalog::label($type),
                ListWords::firstAndMore(array_map(static fn(Connection $connection): string => $connection->name, $connections)),
            ), LogCategory::forClass(self::class));
        }

        return $leftOut;
    }

    /**
     * Warns that a forced scan left every media manager out, because nothing else tells the
     * person who forgot to assign a library path. A location that holds no title warns of
     * nothing.
     *
     * @param list<string> $folders see {@see typesLeftOut()}
     */
    public function warnNothingAssigned(array $folders): void
    {
        $titles = $this->titles->countTitlesOver($folders)->log($this->resultHandler, __METHOD__);
        if ($titles->isSuccess() && $titles->getValue() > 0) {
            $this->logger->warning(self::unassignedWarning($titles->getValue()), LogCategory::forClass(self::class));
        }
    }

    /** The warning of a pass that read nothing, because no library path in its scope is assigned. */
    public static function unassignedWarning(int $titles): string
    {
        return sprintf(
            'No Servarr data was read, because the library paths of the %s in scope are not '
            . 'assigned to a Sonarr, Radarr, or Lidarr connection that is enabled and holds its API key.',
            CountFormatter::withNoun($titles, 'title', 'titles'),
        );
    }

    /**
     * Each folder's on-disk key, as spelled and through the client mounts.
     *
     * @param list<string> $folders
     * @return list<string>
     */
    private function folderKeys(array $folders): array
    {
        $keys = [];
        foreach ($folders as $folder) {
            if (!PathNormalizer::isBlank($folder)) {
                $keys[PathNormalizer::onDiskKey($folder, $this->platform)] = true;
                $keys[PathNormalizer::onDiskKey($this->mountMapResolver->resolveForMatch($folder), $this->platform)] = true;
            }
        }

        return array_map(strval(...), array_keys($keys));
    }

    /** @param list<string> $folderKeys */
    private function isAssignedOver(string $type, array $folderKeys): bool
    {
        foreach ($this->pathContexts->libraryPathsOf($type) as $libraryPath) {
            $pathKey = PathNormalizer::onDiskKey($libraryPath, $this->platform);
            foreach ($folderKeys as $folderKey) {
                if ($pathKey === $folderKey
                    || str_starts_with($folderKey, $pathKey . '/')
                    || str_starts_with($pathKey, $folderKey . '/')) {
                    return true;
                }
            }
        }

        return false;
    }
}
