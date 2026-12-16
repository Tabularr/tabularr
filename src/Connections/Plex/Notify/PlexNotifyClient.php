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
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\MediaServer\Notify\MediaServerNotifyClient;
use App\MediaServer\Notify\MediaServerRequests;
use App\MediaServer\Notify\MediaServerSender;

/**
 * Tells Plex that directories changed, with one section refresh per changed directory and
 * section that contains it. Plex has no change kind, so a deletion is a refresh too.
 *
 * A folder the app moved or renamed is asked for with a forced refresh, which mends the
 * subtitles beside its videos. The folder its files left is asked for only in a section that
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

    public function __construct(
        private PlexApiClient    $plexApiClient,
        private PlexSectionIndex $plexSectionIndex,
        private PlexFolderRefresh $folderRefresh,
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

    public function requests(Connection $connection, string $baseUrl, array $updates, MediaServerSender $sender): MediaServerRequests
    {
        $sections = $this->plexSectionIndex->sections($connection, $baseUrl, self::paths($updates));
        $answered = $this->plexSectionIndex->wasAnswered($connection);
        if ($sections === null || $sections === []) {
            return new MediaServerRequests([], [], $answered);
        }

        $method = __METHOD__;
        /** @var array<string, \Closure(): void> $scans */
        $scans = [];
        /** @var array<string, list<string>> $covered by section, the folders its whole scan is for */
        $covered = [];
        /** @var array<string, array{sectionKey: string, path: string, force: bool}> $refreshes */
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
        // A folder that files left and others stayed in follows the folders they went to.
        usort($changed, static fn(array $a, array $b): int => isset($vacated[PathNormalizer::normalize($a['path'])]) <=> isset($vacated[PathNormalizer::normalize($b['path'])]));
        foreach ($changed as $update) {
            $forced = ($update['arrived'] ?? false) ? PlexSectionIndex::sectionKeysAbove($update['path'], $sections) : [];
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
            foreach ($this->sectionKeys($update['path'], $sections) as $sectionKey) {
                if (in_array($sectionKey, $copied, true)) {
                    $covered[$sectionKey][] = $update['path'];
                    $scans[self::SECTION . $sectionKey] = $this->sectionScan($connection, $baseUrl, $sectionKey);
                    continue;
                }
                $key = self::refreshKey($sectionKey, $update['path']);
                $refreshes[$key] = [
                    'sectionKey' => $sectionKey,
                    'path' => $update['path'],
                    'force' => in_array($sectionKey, $forced, true) || ($refreshes[$key]['force'] ?? false),
                ];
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
                $refreshes[self::refreshKey($sectionKey, $move['from'])] ??= ['sectionKey' => $sectionKey, 'path' => $move['from'], 'force' => false];
            }
        }

        $requests = [];
        foreach ($refreshes as $refresh) {
            if (array_any($covered[$refresh['sectionKey']] ?? [], static fn(string $path): bool => PathNormalizer::isUnderRemoteRoot(PathNormalizer::normalize($refresh['path']), PathNormalizer::normalize($path)))
                || $this->folderRefresh->leavesOut($connection, $sections, $refresh['path'], $refresh['force'], $sender)) {
                continue;
            }
            $requests[self::refreshKey($refresh['sectionKey'], $refresh['path'])] = function () use ($baseUrl, $connection, $refresh, $method, $sender): void {
                if (!$this->stillHolds($connection, $baseUrl, $refresh['sectionKey'])) {
                    return;
                }
                $this->folderRefresh
                    ->refresh($connection, $baseUrl, $refresh['sectionKey'], $refresh['path'], $refresh['force'], $sender)
                    ->log($this->resultHandler, $method);
            };
        }

        return new MediaServerRequests($requests, $scans, $answered);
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
        return str_starts_with($key, self::SECTION) ? $this->sectionScan($connection, $baseUrl, substr($key, strlen(self::SECTION))) : null;
    }

    /** @return \Closure(): void */
    private function sectionScan(Connection $connection, string $baseUrl, string $sectionKey): \Closure
    {
        return function () use ($baseUrl, $connection, $sectionKey): void {
            if (!$this->stillHolds($connection, $baseUrl, $sectionKey)) {
                return;
            }
            $this->plexApiClient
                ->refreshSection($baseUrl, $connection->apiKey, $sectionKey)
                ->log($this->resultHandler, __METHOD__);
        };
    }

    private static function refreshKey(string $sectionKey, string $path): string
    {
        return $sectionKey . "\0" . PathNormalizer::normalize($path);
    }

    /**
     * The sections holding the path, with a warning when there are none.
     *
     * @param list<array{key: string, locations: list<string>}> $sections
     * @return list<string>
     */
    private function sectionKeys(string $path, array $sections): array
    {
        $keys = PlexSectionIndex::matchingSectionKeys($path, $sections);
        if ($keys === []) {
            $this->logger->warning(
                'Skipping Plex notification for ' . LogText::path($path) . ': no section location contains it.',
                LogCategory::forClass(self::class),
            );
        }

        return $keys;
    }
}
