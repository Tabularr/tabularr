<?php

declare(strict_types=1);

namespace App\Connections\Plex\Services;

use App\Connections\Plex\Clients\PlexApiClient;
use App\Connections\Registry\Connection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\MediaServer\Notify\LibraryFolderGuard;
use App\MediaServer\Notify\MediaServerSender;

/**
 * Sends every request Tabularr makes that Plex scan or refresh one folder of a library, through
 * {@see LibraryFolderGuard}, so none of them reads a whole library.
 *
 * Every request is a library scan of the folder, never `force=1`, which Plex turns into a metadata
 * refresh of every item in the section. The folders are the locations {@see PlexSectionIndex} reads for
 * every section of the server, and a scan of a path that is or holds one of them is not sent unless
 * a person asked for the rescan, or it is the one library scan of a library's own folder a run
 * sends at its end for a change that lies directly in that folder, {@see refreshLibraryFolder()}.
 * Each request left out is logged with its path and the work that asked for it. A client that builds its requests before it sends them asks
 * {@see leavesOut()} first, so the work that asked does not count one left out as sent. When Plex
 * does not list its sections, nothing can be checked, so the request is not sent either.
 * `ServerScanRequestsPassTheGuardTest` keeps every other caller away from
 * {@see PlexApiClient::refreshSectionPath()}.
 */
final readonly class PlexFolderRefresh
{
    public function __construct(
        private PlexApiClient $plexApiClient,
        private PlexSectionIndex $sectionIndex,
        private LoggerInterface $logger,
    ) {}

    /**
     * Asks Plex to scan the folder in the section.
     *
     * @return Result<bool> whether the request was sent
     */
    public function refresh(Connection $connection, string $baseUrl, string $sectionKey, string $serverPath, MediaServerSender $sender): Result
    {
        $sections = $this->sectionIndex->sections($connection, $baseUrl, [$serverPath]);
        if ($sections === null) {
            return Result::dependencyFailure(
                LogText::name($connection->name) . ' did not list its libraries, so it was not asked to scan ' . LogText::path($serverPath) . '.',
                LogLevel::Warning,
            )->withCategory(LogCategory::forClass(self::class));
        }
        if ($this->leavesOut($connection, $sections, $serverPath, $sender)) {
            return Result::successWithBool(false, '', LogLevel::Debug);
        }
        $sent = $this->plexApiClient->refreshSectionPath($baseUrl, $connection->apiKey, $sectionKey, $serverPath);

        return $sent->isFailure() ? $sent : Result::successWithBool(true, $sent->getMessage(), $sent->getLogLevel())->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Asks Plex to scan one of the section's own folders, as Plex lists it, for a change that lies
     * directly in that folder, which no library scan of a folder below it reaches. A run sends it
     * once, at its end, as the notify client holds it. It walks the whole library where the library
     * has that folder alone, and only that folder where the library has others, while a library scan
     * whose path names the changed file itself reaches nothing (Plex 1.43.x, 782, lab guest 1515,
     * 2026-12-18). It is a library scan, never a metadata refresh.
     *
     * @return Result<bool> whether the request was sent
     */
    public function refreshLibraryFolder(Connection $connection, string $baseUrl, string $sectionKey, string $location): Result
    {
        $sent = $this->plexApiClient->refreshSectionPath($baseUrl, $connection->apiKey, $sectionKey, $location);

        return $sent->isFailure() ? $sent : Result::successWithBool(true, $sent->getMessage(), $sent->getLogLevel())->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Whether the request is left out, because the path is or holds the folder of a section, which
     * is logged with the path and the work that asked.
     *
     * @param list<array{key: string, locations: list<string>}> $sections
     */
    public function leavesOut(Connection $connection, array $sections, string $serverPath, MediaServerSender $sender): bool
    {
        $locations = [];
        foreach ($sections as $section) {
            $locations = [...$locations, ...$section['locations']];
        }
        if (LibraryFolderGuard::folderAt($serverPath, $locations) === null || LibraryFolderGuard::sends($sender)) {
            return false;
        }
        $this->logger->info(LibraryFolderGuard::leftOut($connection->name, $serverPath, $sender), LogCategory::forClass(self::class));

        return true;
    }
}
