<?php

declare(strict_types=1);

namespace App\Connections\Plex\Notify;

use App\Connections\Plex\Clients\PlexApiClient;
use App\Connections\Plex\Services\PlexFolderRefresh;
use App\Connections\Plex\Services\PlexSectionIndex;
use App\Connections\Registry\Connection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\MediaServer\Notify\LibraryFolderGuard;
use App\MediaServer\Notify\MediaServerNotifyClient;
use App\MediaServer\Notify\MediaServerRequests;
use App\MediaServer\Notify\MediaServerSender;

/**
 * Tells Plex that directories changed, with one plain scan per changed directory and section that
 * contains it. Plex has no change kind, so a deletion is a scan too. No request is forced, because
 * Plex turns `force=1` with a path into a metadata refresh of every item in the section: one forced
 * library scan of a show's folder refreshed all 230 shows of a lab library (Plex 1.43.6.11212, 2026-12-16).
 * A folder the app moved or renamed reads right after the plain scan once its modified time is new,
 * which {@see \App\Core\Files\FolderTimes} sets before the request is sent. Where that time was
 * not set, each item the update names in `refresh` gets one metadata refresh of that item alone at
 * the end of the run, after the run's library scans, through {@see PlexTitleRefreshAfterMove}.
 *
 * The folder its files left is asked for only in a section that
 * holds none of the folders they went to. In one that does, the items follow their files, and a
 * refresh of the old folder can remove them with their added dates and collections, before the
 * new one is read and, when Plex saw both copies of a move between disks, after it too. A changed
 * folder that is gone was moved by somebody, so it is asked for nowhere.
 * Measured on 2026-11-23, Plex 1.43.3 with its default of emptying the trash after every scan.
 *
 * A refresh that reads a folder as gone removes each item Plex listed a file of there, with the
 * item's copies under the section's other locations. A folder that goes while such a copy stays
 * is not asked for. The whole section is, once the run is over, because that scan keeps the copy.
 * Measured on 2026-11-24.
 *
 * The sections come from {@see PlexSectionIndex}, a read that is kept for minutes and is not
 * paced. A path no section contains is skipped with a warning, and so is a section that is gone
 * when its request leaves, which can be hours after the request was built. Each refresh of a folder
 * leaves through {@see PlexFolderRefresh}, which keeps out one that would read a whole library.
 *
 * @phpstan-import-type MediaServerUpdate from MediaServerNotifyClient
 */
final readonly class PlexNotifyClient implements MediaServerNotifyClient
{
    /** What the key of a scan of a whole section starts with. */
    private const string SECTION = 'section ';

    /** What the key of a scan of one of a section's own folders starts with. */
    private const string LIBRARY_FOLDER = 'library folder ';

    /** What the key of the metadata refresh of one moved title starts with. */
    private const string ITEM = 'item ';

    public function __construct(
        private PlexApiClient    $plexApiClient,
        private PlexSectionIndex $plexSectionIndex,
        private PlexFolderRefresh $folderRefresh,
        private PlexTitleRefreshAfterMove $titleRefresh,
        private LoggerInterface  $logger,
        private ResultHandler    $resultHandler,
    ) {}

    public function types(): array
    {
        return ['plex'];
    }

    public function asksDifferentlyBesideACopy(): bool
    {
        return true;
    }

    /**
     * A library scan of a title folder walks that folder alone, known or new, renamed whole or
     * made new (Plex 1.43.6.11212, 230 shows, 2026-12-16), so one per title reaches every change in it.
     */
    public function asksForTitleFolders(): bool
    {
        return true;
    }

    /** Plex walks the title folder it is asked for alone, whether it holds the title or not. */
    public function readsHeldTitles(): bool
    {
        return false;
    }

    public function requests(Connection $connection, string $baseUrl, array $updates, MediaServerSender $sender): MediaServerRequests
    {
        $sections = $this->plexSectionIndex->sections($connection, $baseUrl, self::paths($updates));
        $answered = $this->plexSectionIndex->wasAnswered($connection);
        if ($sections === null || $sections === []) {
            return new MediaServerRequests([], [], $answered);
        }

        $method = __METHOD__;
        /** @var array<string, \Closure(): (Result<mixed>|null)> $scans */
        $scans = [];
        /** @var array<string, list<string>> $covered by section, the folders its whole scan is for */
        $covered = [];
        /** @var array<string, array{sectionKey: string, path: string}> $refreshes */
        $refreshes = [];
        $left = [];
        foreach ($updates as $update) {
            $left = [...$left, ...$update['left'] ?? []];
        }
        $vacated = [];
        foreach ($left as $move) {
            $from = PathNormalizer::normalize($move['from']);
            // A rename inside one folder leaves nothing.
            if (!in_array($from, array_map(PathNormalizer::normalize(...), $move['to']), true)) {
                $vacated[$from] = true;
            }
        }
        $changed = array_filter($updates, static fn(array $update): bool => !isset($update['left']) && !isset($update['gone']));
        // Held for the end of the run, so each goes after the library scan that moves its title,
        // once Plex lists the title at its new folder.
        $waits = [];
        foreach ($changed as $update) {
            foreach ($update['refresh'] ?? [] as $item) {
                $key = self::itemKey($item['id'], $item['from']);
                $scans[$key] = $this->titleRefresh($connection, $baseUrl, $item['id'], $item['from']);
                $waits[] = $key;
            }
        }
        // A section whose own folder lies inside a changed title folder, as one over a season folder
        // of a series, is not read by the title folder's library scan in another section, so it is
        // sent one library scan of its own folder, which holds that title's files alone. A changed
        // path that is a section's own folder and no title's folder names a file lying directly in
        // that folder, which touches no folder inside it, so no section inside it is asked.
        /** @var array<string, array{sectionKey: string, location: string}> $inside */
        $inside = [];
        $holdsASection = [];
        foreach ($changed as $update) {
            if (!LibraryFolderGuard::isTitleFolder($update['path'], $update['title'] ?? null)
                && array_any($sections, static fn(array $section): bool => self::locationAt($update['path'], $sections, $section['key']) !== null)) {
                continue;
            }
            foreach ($sections as $section) {
                foreach (LibraryFolderGuard::foldersInside($update['path'], $section['locations']) as $location) {
                    $inside[self::refreshKey($section['key'], $location)] = ['sectionKey' => $section['key'], 'location' => $location];
                    $holdsASection[PathNormalizer::normalize($update['path'])] = true;
                }
            }
        }
        // A folder that files left and others stayed in follows the folders they went to.
        usort($changed, static fn(array $a, array $b): int => isset($vacated[PathNormalizer::normalize($a['path'])]) <=> isset($vacated[PathNormalizer::normalize($b['path'])]));
        foreach ($changed as $update) {
            $copied = [];
            foreach ($update['removed'] ?? [] as $folder) {
                if ($folder['copies'] === null) {
                    $copied = [...$copied, ...PlexSectionIndex::matchingSectionKeys($folder['from'], array_values(array_filter(
                        $sections,
                        static fn(array $section): bool => count($section['locations']) > 1,
                    )))];
                }
                foreach ($folder['copies'] ?? [] as $copy) {
                    $copied = [...$copied, ...PlexSectionIndex::sectionKeysHoldingApart($folder['from'], $copy, $sections)];
                }
            }
            foreach ($this->sectionKeys($update['path'], $sections, !isset($holdsASection[PathNormalizer::normalize($update['path'])])) as $sectionKey) {
                if (in_array($sectionKey, $copied, true)) {
                    $covered[$sectionKey][] = $update['path'];
                    $scans[self::SECTION . $sectionKey] = $this->sectionScan($connection, $baseUrl, $sectionKey);
                    continue;
                }
                $refreshes[self::refreshKey($sectionKey, $update['path'])] = ['sectionKey' => $sectionKey, 'path' => $update['path']];
            }
        }
        // After the folders the files went to, so a section that lists none of them learns of
        // the loss last.
        foreach ($left as $move) {
            $kept = [];
            foreach ($move['to'] as $path) {
                $kept = [...$kept, ...PlexSectionIndex::matchingSectionKeys($path, $sections)];
            }
            foreach (array_diff($this->sectionKeys($move['from'], $sections), $kept) as $sectionKey) {
                $refreshes[self::refreshKey($sectionKey, $move['from'])] ??= ['sectionKey' => $sectionKey, 'path' => $move['from']];
            }
        }

        $requests = [];
        $coveredBy = [];
        $leftOut = false;
        foreach ($refreshes as $refresh) {
            if (array_any($covered[$refresh['sectionKey']] ?? [], static fn(string $path): bool => PathNormalizer::isUnderRemoteRoot(PathNormalizer::normalize($refresh['path']), PathNormalizer::normalize($path)))) {
                continue;
            }
            // The library scan of a section's own folder inside a changed title folder, below, is
            // the one request this folder gets in that section.
            if (isset($inside[self::refreshKey($refresh['sectionKey'], $refresh['path'])])) {
                continue;
            }
            // A changed file that lies in the library's own folder, with no title folder around it,
            // is reached by no library scan of a folder below it, so the run scans that folder once
            // at its end, which walks the whole library where the library has that folder alone and
            // less than the whole section where it has others. That is a library scan, never a
            // metadata refresh.
            $location = $sender->byPerson() ? null : self::locationAt($refresh['path'], $sections, $refresh['sectionKey']);
            if ($location !== null) {
                if (!isset($scans[self::SECTION . $refresh['sectionKey']])) {
                    $scans[self::libraryFolderKey($refresh['sectionKey'], $location)] ??= $this->libraryFolderScan($connection, $baseUrl, $refresh['sectionKey'], $location);
                }
                $this->logger->verbose(sprintf(
                    '%s is asked for a library scan of the library\'s own folder %s once the run is over, because a changed file lies in it.',
                    LogText::name($connection->name),
                    LogText::path($location),
                ), LogCategory::forClass(self::class));
                continue;
            }
            if ($this->folderRefresh->leavesOut($connection, $sections, $refresh['sectionKey'], $refresh['path'], $sender)) {
                $leftOut = true;
                continue;
            }
            $key = self::refreshKey($refresh['sectionKey'], $refresh['path']);
            $coveredBy[$key] = self::SECTION . $refresh['sectionKey'];
            $requests[$key] = function () use ($baseUrl, $connection, $refresh, $method, $sender): ?Result {
                if (!$this->stillHolds($connection, $baseUrl, $refresh['sectionKey'])) {
                    return null;
                }

                return $this->folderRefresh
                    ->refresh($connection, $baseUrl, $refresh['sectionKey'], $refresh['path'], $sender)
                    ->log($this->resultHandler, $method);
            };
        }

        foreach ($inside as $key => $folder) {
            if (isset($scans[self::SECTION . $folder['sectionKey']])) {
                continue;
            }
            $coveredBy[$key] = self::SECTION . $folder['sectionKey'];
            $requests[$key] = $this->libraryFolderScan($connection, $baseUrl, $folder['sectionKey'], $folder['location']);
        }

        return new MediaServerRequests($requests, $scans, $answered, $coveredBy, $waits, $leftOut);
    }

    /**
     * Every path the sections are asked for.
     *
     * @param list<MediaServerUpdate> $updates
     * @return list<string>
     */
    private static function paths(array $updates): array
    {
        $paths = [];
        foreach ($updates as $update) {
            foreach ($update['left'] ?? [] as $move) {
                $paths = [...$paths, $move['from'], ...$move['to']];
            }
            foreach ($update['removed'] ?? [] as $folder) {
                $paths = [...$paths, ...$folder['copies'] ?? []];
            }
            if (!isset($update['left']) && !isset($update['gone'])) {
                $paths[] = $update['path'];
            }
        }

        return $paths;
    }

    /**
     * Plex finds a moved video by its contents, and one that has an identical copy elsewhere keeps its
     * old path beside the new one. A library scan of the old folder after the new one drops that path
     * and keeps the rating keys, added dates, collections, and marks, while one sent before Plex read
     * the new folder replaces the title's items (Plex 1.43.6, lab guests 1565 and 1572, 2026-12-20).
     */
    public function keepsLeftFolders(): bool
    {
        return true;
    }

    /** Plex lists no file whose name starts with a dot, which every waiting file's name does. */
    public function listsFilesOfUnmarkedWaitingFolders(Connection $connection, string $baseUrl): ?bool
    {
        return false;
    }

    public function dropLeftFolder(Connection $connection, string $baseUrl, array $itemIds, string $from, string $to): MediaServerRequests
    {
        $sections = $this->plexSectionIndex->sections($connection, $baseUrl, [$from, $to]);
        if ($sections === null) {
            return new MediaServerRequests([], serverAnswered: false);
        }
        $together = array_diff(
            array_intersect(PlexSectionIndex::matchingSectionKeys($from, $sections), PlexSectionIndex::matchingSectionKeys($to, $sections)),
            PlexSectionIndex::sectionKeysHoldingApart($from, $to, $sections),
        );
        $requests = [];
        $coveredBy = [];
        $isRead = true;
        foreach ($together === [] ? [] : $itemIds as $itemId) {
            $title = PlexTitleFiles::read($this->plexApiClient, $connection, $baseUrl, $itemId)->log($this->resultHandler, __METHOD__);
            if ($title->isFailure()) {
                $isRead = false;
                continue;
            }
            $files = $title->getValue()->files ?? [];
            $old = array_filter($files, static fn(string $file): bool => LibraryFolderGuard::holds($from, $file));
            if ($old === []) {
                continue;
            }
            $listed = array_fill_keys(array_map(PathNormalizer::normalize(...), $files), true);
            $root = strlen(PathNormalizer::toUnix(rtrim($from, '/\\')));
            $new = rtrim(PathNormalizer::toUnix($to), '/');
            if (array_any($old, static fn(string $file): bool => !isset($listed[PathNormalizer::normalize($new . substr(PathNormalizer::toUnix($file), $root))]))) {
                $isRead = false;
                continue;
            }
            $section = $title->getValue()->section ?? '';
            if (!in_array($section, $together, true) || $this->folderRefresh->leavesOut($connection, $sections, $section, $from, MediaServerSender::MoveOrRename)) {
                continue;
            }
            $key = self::refreshKey($section, $from);
            $coveredBy[$key] = self::SECTION . $section;
            $requests[$key] = function () use ($connection, $baseUrl, $section, $from, $to): ?Result {
                if (!$this->stillHolds($connection, $baseUrl, $section)) {
                    return null;
                }
                $this->logger->info(sprintf(
                    '%s is asked for a library scan of %s, which a title left for %s, because it still lists a file there beside the new one.',
                    LogText::name($connection->name),
                    LogText::path($from),
                    LogText::path($to),
                ), LogCategory::forClass(self::class));

                return $this->folderRefresh->refresh($connection, $baseUrl, $section, $from, MediaServerSender::MoveOrRename)->log($this->resultHandler, __METHOD__);
            };
        }

        return new MediaServerRequests($isRead ? $requests : [], serverAnswered: $isRead, coveredBy: $coveredBy);
    }

    private function stillHolds(Connection $connection, string $baseUrl, string $sectionKey): bool
    {
        if ($this->plexSectionIndex->holds($connection, $baseUrl, $sectionKey)) {
            return true;
        }
        $this->logger->warning(
            'Skipping a Plex scan of section ' . $sectionKey . ': ' . LogText::name($connection->name) . ' no longer lists it, or does not answer.',
            LogCategory::forClass(self::class),
        );

        return false;
    }

    public function atRunEnd(Connection $connection, string $baseUrl, string $key): ?\Closure
    {
        if (str_starts_with($key, self::ITEM)) {
            $parts = explode("\0", substr($key, strlen(self::ITEM)));

            return count($parts) < 2 ? null : $this->titleRefresh($connection, $baseUrl, $parts[0], array_slice($parts, 1));
        }

        if (str_starts_with($key, self::LIBRARY_FOLDER)) {
            $parts = explode("\0", substr($key, strlen(self::LIBRARY_FOLDER)), 2);

            return count($parts) < 2 ? null : $this->libraryFolderScan($connection, $baseUrl, $parts[0], $parts[1]);
        }

        return str_starts_with($key, self::SECTION) ? $this->sectionScan($connection, $baseUrl, substr($key, strlen(self::SECTION))) : null;
    }

    /**
     * The key of the library scan of one of a section's own folders, which names the section and
     * the folder as Plex lists it, so the request is made again from the key after the run's
     * process ended.
     */
    private static function libraryFolderKey(string $sectionKey, string $location): string
    {
        return self::LIBRARY_FOLDER . $sectionKey . "\0" . $location;
    }

    /** @return \Closure(): (Result<mixed>|null) */
    private function libraryFolderScan(Connection $connection, string $baseUrl, string $sectionKey, string $location): \Closure
    {
        return function () use ($baseUrl, $connection, $sectionKey, $location): ?Result {
            if (!$this->stillHolds($connection, $baseUrl, $sectionKey)) {
                return null;
            }

            return $this->folderRefresh
                ->refreshLibraryFolder($connection, $baseUrl, $sectionKey, $location)
                ->log($this->resultHandler, __METHOD__);
        };
    }

    /**
     * The key of the metadata refresh of one moved title, which names the item and the folders it
     * left, so the request is made again from the key after the run's process ended.
     *
     * @param list<string> $from
     */
    private static function itemKey(string $ratingKey, array $from): string
    {
        return self::ITEM . implode("\0", [$ratingKey, ...$from]);
    }

    /**
     * @param list<string> $from
     * @return \Closure(): (Result<mixed>|null)
     */
    private function titleRefresh(Connection $connection, string $baseUrl, string $ratingKey, array $from): \Closure
    {
        return function () use ($connection, $baseUrl, $ratingKey, $from): null {
            $this->titleRefresh->refresh($connection, $baseUrl, $ratingKey, $from);

            return null;
        };
    }

    /** @return \Closure(): (Result<mixed>|null) */
    private function sectionScan(Connection $connection, string $baseUrl, string $sectionKey): \Closure
    {
        return function () use ($baseUrl, $connection, $sectionKey): ?Result {
            if (!$this->stillHolds($connection, $baseUrl, $sectionKey)) {
                return null;
            }

            return $this->plexApiClient
                ->refreshSection($baseUrl, $connection->apiKey, $sectionKey)
                ->log($this->resultHandler, __METHOD__);
        };
    }

    /**
     * The section's own folder the path is, as the server lists it, or null when the path is none
     * of them.
     *
     * @param list<array{key: string, locations: list<string>}> $sections
     */
    private static function locationAt(string $path, array $sections, string $sectionKey): ?string
    {
        $section = array_find($sections, static fn(array $one): bool => $one['key'] === $sectionKey);
        $asked = PathNormalizer::toUnix(rtrim($path, '/\\'));

        return $section === null ? null : array_find(
            $section['locations'],
            static fn(string $location): bool => PathNormalizer::isUnderRemoteRoot($asked, PathNormalizer::toUnix(rtrim($location, '/\\')))
                && PathNormalizer::isUnderRemoteRoot(PathNormalizer::toUnix(rtrim($location, '/\\')), $asked),
        );
    }

    private static function refreshKey(string $sectionKey, string $path): string
    {
        return $sectionKey . "\0" . PathNormalizer::normalize($path);
    }

    /**
     * The sections holding the path, with a warning when there are none and no section's folder lies
     * inside the path either.
     *
     * @param list<array{key: string, locations: list<string>}> $sections
     * @return list<string>
     */
    private function sectionKeys(string $path, array $sections, bool $warn = true): array
    {
        $keys = PlexSectionIndex::matchingSectionKeys($path, $sections);
        if ($keys === [] && $warn) {
            $this->logger->warning(
                'Skipping Plex notification for ' . LogText::path($path) . ': no section location contains it.',
                LogCategory::forClass(self::class),
            );
        }

        return $keys;
    }
}
