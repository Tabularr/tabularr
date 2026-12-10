<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Updates;

use App\Connections\Servarr\Services\ServarrSyncService;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\MediaManager\MediaManagerChangeSink;
use App\MediaManager\TitleMoveWatch;

/**
 * Best-effort Servarr sync fired after files or folders are moved, renamed, or copied.
 *
 * Each changed path routes to one Servarr action. A title folder move or rename goes to
 * {@see ServarrProcessor::syncTitleFolderPath()}: Sonarr and Radarr update their title
 * path, Lidarr album folders rescan both ends, and artist paths are PUT only after
 * trackfile ownership and the old artist.path agree. Anything else that changed, a file or
 * a non-title subfolder, goes to {@see ServarrProcessor::rescan()} of the new location. A
 * copy rescans the destination only, and the source is untouched.
 *
 * Before a title folder move, {@see ServarrRefreshPassGuard} waits out a scheduled refresh
 * pass, and after it rescans each moved title once a pass that began meanwhile has ended.
 *
 * A Sonarr or Radarr rescan after a file was renamed, moved, or changed in place is waited for,
 * and each title it read is then read again in one pass of {@see ServarrSyncService}, because the
 * rescan gives a renamed file a new id and reads its quality from the new name. Release Info then
 * shows them at once rather than after the next Get Latest from Media Managers.
 *
 * Every call is wrapped so a Servarr hiccup such as a hub that is down or a bad API key
 * never fails the file operation that triggered it. The after hooks run once the disk and
 * database mutation is complete.
 */
final class ServarrSyncCoordinator implements MediaManagerChangeSink
{
    public function __construct(
        private readonly ServarrProcessor        $servarrProcessor,
        private readonly LoggerInterface         $logger,
        private readonly ServarrRefreshPassGuard $refreshPassGuard,
        private readonly ServarrSyncService      $titleReads,
    ) {}

    /** @param list<string> $titlePaths */
    public function beforeTitleFolderMove(array $titlePaths, bool $updateMediaManager): TitleMoveWatch
    {
        if (!$updateMediaManager || $titlePaths === []) {
            return TitleMoveWatch::none();
        }

        try {
            return $this->refreshPassGuard->waitBeforeMove($titlePaths);
        } catch (\Throwable $e) {
            $this->logger->error('beforeTitleFolderMove failed for ' . $titlePaths[0] . ': ' . $e->getMessage(), LogCategory::forClass(self::class));
            return TitleMoveWatch::none();
        }
    }

    /**
     * @param list<array{kind: string, oldPath: string, newPath: string}> $pathChanges
     * @param bool $updateMediaManager Whether external Sonarr/Radarr/Lidarr updates are enabled.
     *                                 Local title-folder identity is always updated.
     */
    public function afterMoveOrRename(array $pathChanges, bool $updateMediaManager = true, ?TitleMoveWatch $watch = null): void
    {
        /** @var array<string, true> $rescannedDirs De-dupes file moves that land in the same directory. */
        $rescannedDirs = [];
        /** @var list<string> $syncedTitles */
        $syncedTitles = [];
        $reads = new ServarrRescanReads();

        foreach ($pathChanges as $change) {
            try {
                if ($change['kind'] === 'folder') {
                    $synced = $this->servarrProcessor->syncTitleFolderPath(
                        $change['oldPath'],
                        $change['newPath'],
                        updateServarr: $updateMediaManager,
                    );
                    if ($synced) {
                        $syncedTitles[] = $change['newPath'];
                    } elseif ($updateMediaManager) {
                        $this->servarrProcessor->rescan($change['newPath']);
                    }
                    continue;
                }

                if (!$updateMediaManager) {
                    continue;
                }

                $scope = dirname($change['newPath']);
                if (isset($rescannedDirs[$scope])) {
                    continue;
                }
                $rescannedDirs[$scope] = true;
                $this->servarrProcessor->rescan($change['newPath'], $reads);
            } catch (\Throwable $e) {
                $this->logger->error('afterMoveOrRename failed for ' . LogText::path($change['newPath']) . ': ' . $e->getMessage(), LogCategory::forClass(self::class));
            }
        }

        $this->readAgain($reads);

        if ($watch === null || !$updateMediaManager || $syncedTitles === []) {
            return;
        }
        try {
            $this->refreshPassGuard->repairAfterMove($watch, $syncedTitles);
        } catch (\Throwable $e) {
            $this->logger->error('afterMoveOrRename could not repair after a refresh pass for ' . $syncedTitles[0] . ': ' . $e->getMessage(), LogCategory::forClass(self::class));
        }
    }

    /**
     * @param list<string> $destinationPaths
     */
    public function afterCopy(array $destinationPaths): void
    {
        foreach ($destinationPaths as $path) {
            try {
                $this->servarrProcessor->rescan($path);
            } catch (\Throwable $e) {
                $this->logger->error('afterCopy failed for ' . LogText::path($path) . ': ' . $e->getMessage(), LogCategory::forClass(self::class));
            }
        }
    }

    /** @param list<string> $paths */
    public function afterInPlaceChange(array $paths): void
    {
        $reads = new ServarrRescanReads();
        $this->rescanPaths($paths, 'afterInPlaceChange', $reads);
        $this->readAgain($reads);
    }

    /** @param list<string> $paths */
    public function afterDelete(array $paths): void
    {
        $this->rescanPaths($paths, 'afterDelete');
    }

    /** @param list<string> $paths */
    private function rescanPaths(array $paths, string $operation, ?ServarrRescanReads $reads = null): void
    {
        /** @var array<string, true> $seen */
        $seen = [];
        foreach ($paths as $path) {
            if (isset($seen[$path])) {
                continue;
            }
            $seen[$path] = true;
            try {
                $this->servarrProcessor->rescan($path, $reads);
            } catch (\Throwable $e) {
                $this->logger->error($operation . ' failed for ' . LogText::path($path) . ': ' . $e->getMessage(), LogCategory::forClass(self::class));
            }
        }
    }

    /** Reads again, in one pass per type, each title whose rescan ended. */
    private function readAgain(ServarrRescanReads $reads): void
    {
        foreach ($reads->byType() as $type => $titlePaths) {
            try {
                $this->titleReads->syncChangedTitles($type, $titlePaths);
            } catch (\Throwable $e) {
                $this->logger->error('The read after the rescan of ' . LogText::path($titlePaths[0]) . ' failed: ' . $e->getMessage(), LogCategory::forClass(self::class));
            }
        }
    }
}
