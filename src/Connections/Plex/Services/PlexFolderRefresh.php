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
 * every section of the server. A scan of a path that is or holds a folder of the section it is sent
 * to, or that is the folder of another section, is not sent unless a person asked for the rescan, or
 * it is a library scan of a library's own folder through {@see refreshLibraryFolder()}. A path that
 * holds another section's folder is sent, because Plex reads a library scan in the section it is
 * sent to alone: a scan of a series' folder in one section read that section's copy of the series
 * in about 2 seconds and nothing of a section over one of the series' season folders (Plex
 * 1.43.6.11212, lab guest 1547, 2026-12-19).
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
        if ($this->leavesOut($connection, $sections, $sectionKey, $serverPath, $sender)) {
            return Result::successWithBool(false, '', LogLevel::Debug);
        }
        $sent = $this->plexApiClient->refreshSectionPath($baseUrl, $connection->apiKey, $sectionKey, $serverPath);

        return $sent->isFailure() ? $sent : Result::successWithBool(true, $sent->getMessage(), $sent->getLogLevel())->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Asks Plex to scan one of the section's own folders, as Plex lists it, for a change that lies
     * directly in that folder, which no library scan of a folder below it reaches, or for a change in
     * a title folder that holds the section's folder, as a section over one season folder of a series.
     * A run sends the first once, at its end, as the notify client holds it, and the second once with
     * the title folder's own library scans. It walks the whole library where the library has that
     * folder alone, and only that folder where the library has others, while a library scan whose path
     * names the changed file itself reaches nothing (Plex 1.43.x, 782, lab guest 1515, 2026-12-18). It
     * is a library scan, never a metadata refresh.
     *
     * @return Result<bool> whether the request was sent
     */
    public function refreshLibraryFolder(Connection $connection, string $baseUrl, string $sectionKey, string $location): Result
    {
        $sent = $this->plexApiClient->refreshSectionPath($baseUrl, $connection->apiKey, $sectionKey, $location);

        return $sent->isFailure() ? $sent : Result::successWithBool(true, $sent->getMessage(), $sent->getLogLevel())->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Whether the request to the section is left out, because the path is or holds a folder of that
     * section, or is the folder of another section, which is logged with the path and the work that
     * asked.
     *
     * @param list<array{key: string, locations: list<string>}> $sections
     */
    public function leavesOut(Connection $connection, array $sections, string $sectionKey, string $serverPath, MediaServerSender $sender): bool
    {
        $locations = [];
        foreach ($sections as $section) {
            $locations = [...$locations, ...array_filter(
                $section['locations'],
                static fn(string $location): bool => $section['key'] === $sectionKey || LibraryFolderGuard::isFolder($serverPath, $location),
            )];
        }
        if (LibraryFolderGuard::folderAt($serverPath, $locations) === null || LibraryFolderGuard::sends($sender)) {
            return false;
        }
        $this->logger->info(LibraryFolderGuard::leftOut($connection->name, $serverPath, $sender), LogCategory::forClass(self::class));

        return true;
    }
}
