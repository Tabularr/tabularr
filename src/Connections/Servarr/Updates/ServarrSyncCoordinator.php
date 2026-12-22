<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Updates;

use App\Connections\Servarr\Resolution\ServarrRunTitleReads;
use App\Connections\Servarr\Services\ServarrSyncService;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\MediaManager\FileRecords\KeptFileRecords;
use App\MediaManager\MediaManagerChangeSink;
use App\MediaManager\PathChanges;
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
 * Each title is asked once for each call, however many of its files or folders changed and however
 * many pages its files come in, because
 * Sonarr and Radarr rescan a whole series or movie for each request and Lidarr rescans each folder
 * it is named. A rescan of a whole Lidarr root folder, which a track loose in it asks for, waits for
 * the end of the run and is sent once however many such tracks the run changed, and a call made
 * outside a run is a run of its own. The changed paths are grouped by {@see ServarrProcessor::rescanScope()}, the folder
 * of the title that holds them, and that folder is rescanned; a path no known title holds is
 * rescanned on its own, once for each folder. The folder moves go first, so the files that moved
 * with a title are already covered by its move and ask nothing more.
 *
 * Before a title folder move, {@see ServarrRefreshPassGuard} waits out a scheduled refresh
 * pass, and after it rescans each moved title once a pass that began meanwhile has ended.
 *
 * A Sonarr or Radarr rescan after a file was renamed, moved, or changed in place is waited for,
 * and each title it read is then read again in one pass of {@see ServarrSyncService}, because the
 * rescan gives a renamed file a new ID and reads its quality from the new name. Release Info then
 * shows them at once rather than after the next Get Latest from Media Managers.
 *
 * A library scan knows a file by its path, so it drops the record of a file that Tabularr renamed itself.
 * {@see KeptFileRecords} gives such a file its record again between the rescan and that read.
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
        private readonly KeptFileRecords         $fileRecords,
        /**
         * The series and movies the run read for the titles whose files it renames. Optional for the tests that
         * build the coordinator without one, and the container names it.
         */
        private readonly ?ServarrRunTitleReads   $runReads = null,
    ) {}

    public function beginRun(): void
    {
        $this->runReads?->open();
        $this->servarrProcessor->beginRun();
        $this->fileRecords->beginRun();
    }

    public function endRun(): void
    {
        $this->servarrProcessor->endRun();
        try {
            $this->fileRecords->endRun();
        } catch (\Throwable $e) {
            $this->logger->error('endRun could not give renamed files their records again: ' . $e->getMessage(), LogCategory::forClass(self::class));
        } finally {
            $this->runReads?->close();
        }
    }

    /** Runs the work in the open run, or in a run of its own that ends with it. */
    private function inRun(\Closure $work): void
    {
        if ($this->servarrProcessor->runIsOpen()) {
            $work();

            return;
        }
        $this->beginRun();
        try {
            $work();
        } finally {
            $this->endRun();
        }
    }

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
     * @param list<array{kind: string, oldPath: string, newPath: string}>|PathChanges $pathChanges the changes,
     *     whose files may come a page at a time, and each title is still asked once for all of them
     * @param bool $updateMediaManager Whether external Sonarr/Radarr/Lidarr updates are enabled.
     *                                 Local title-folder identity is always updated.
     */
    public function afterMoveOrRename(array|PathChanges $pathChanges, bool $updateMediaManager = true, ?TitleMoveWatch $watch = null): void
    {
        $changes = $pathChanges instanceof PathChanges ? $pathChanges : PathChanges::of($pathChanges);
        $this->inRun(fn() => $this->moveOrRename($changes, $updateMediaManager, $watch));
    }

    private function moveOrRename(PathChanges $pathChanges, bool $updateMediaManager, ?TitleMoveWatch $watch): void
    {
        /** @var array<string, true> $asked The rescans sent, by the folder each covers. */
        $asked = [];
        /** @var list<string> $syncedTitles */
        $syncedTitles = [];
        $reads = new ServarrRescanReads();

        foreach ($pathChanges->folders() as $change) {
            try {
                $this->fileRecords->folderMoved($change['oldPath'], $change['newPath']);
                $synced = $this->servarrProcessor->syncTitleFolderPath(
                    $change['oldPath'],
                    $change['newPath'],
                    updateServarr: $updateMediaManager,
                );
                if ($synced) {
                    $syncedTitles[] = $change['newPath'];
                    $title = $this->servarrProcessor->rescanScope($change['newPath']);
                    $asked[$title !== '' ? $title : $change['newPath']] = true;
                } elseif ($updateMediaManager) {
                    $this->rescanOnce($change['newPath'], $asked);
                }
            } catch (\Throwable $e) {
                $this->logger->error('afterMoveOrRename failed for ' . LogText::path($change['newPath']) . ': ' . $e->getMessage(), LogCategory::forClass(self::class));
            }
        }

        foreach ($updateMediaManager ? $pathChanges->filePages() : [] as $page) {
            foreach ($page as $change) {
                try {
                    $this->rescanOnce($change['newPath'], $asked, $reads, dirname($change['newPath']));
                } catch (\Throwable $e) {
                    $this->logger->error('afterMoveOrRename failed for ' . LogText::path($change['newPath']) . ': ' . $e->getMessage(), LogCategory::forClass(self::class));
                }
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
        $this->rescanPaths($destinationPaths, 'afterCopy');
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
        $this->inRun(function () use ($paths, $operation, $reads): void {
            /** @var array<string, true> $asked */
            $asked = [];
            foreach ($paths as $path) {
                try {
                    $this->rescanOnce($path, $asked, $reads);
                } catch (\Throwable $e) {
                    $this->logger->error($operation . ' failed for ' . LogText::path($path) . ': ' . $e->getMessage(), LogCategory::forClass(self::class));
                }
            }
        });
    }

    /**
     * Rescans the title that holds the path, or the path itself when no known title holds it,
     * unless this call has asked for that rescan already. A path no title holds is known by
     * `$unheldKey`, the folder of a changed file or the path itself.
     *
     * @param array<string, true> $asked the rescans this call sent, by the folder each covers
     */
    private function rescanOnce(string $path, array &$asked, ?ServarrRescanReads $reads = null, ?string $unheldKey = null): void
    {
        $title = $this->servarrProcessor->rescanScope($path);
        $key = $title !== '' ? $title : ($unheldKey ?? $path);
        if (isset($asked[$key])) {
            return;
        }
        $asked[$key] = true;
        // Lidarr is waited for only where a file of the album was renamed, whose records the album gets back.
        $waits = $reads !== null && $title !== '' && $this->fileRecords->waitsFor($title);
        $isAsked = $this->servarrProcessor->rescan($title !== '' ? $title : $path, $reads, $waits);
        if ($title !== '') {
            // A library scan gives renamed files new IDs, so the steps after it read the title again.
            $this->runReads?->forgetTitle($title);
        }
        if ($waits && $isAsked) {
            $this->fileRecords->settle($title);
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
