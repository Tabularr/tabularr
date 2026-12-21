<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Files\DiskOps;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\PathGuard;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Library\Libraries\LibraryRepository;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskQueueRepository;

/**
 * Queues Auto-Scan Folders with Changed Files: one Scan & Update of the folders whose files
 * Check Files on Disk found missing or changed.
 *
 * A folder is queued once for one state of the disk. A scan's finish makes every open table
 * check again, so a file no scan can reconcile would otherwise queue its folder for as long as
 * a page shows it. A folder is left out while a queued or running auto scan targets it, and
 * after one has ended until something in it changed on disk after that scan started.
 */
class ChangedFolderScan
{
    /** The `jobs.trigger_source` of the scans queued here. */
    public const string TRIGGER_SOURCE = 'auto-missing';

    public function __construct(
        private readonly Config                $config,
        private readonly TaskQueueRepository   $taskQueueRepository,
        private readonly TaskRegistry          $taskRegistry,
        private readonly TaskHandler           $taskHandler,
        private readonly LibraryRepository     $libraryRepository,
        private readonly UnreachableRootGuard  $rootGuard,
        private readonly ChangedFolderScanLock $lock,
        private readonly ResultHandler         $resultHandler,
        private readonly LoggerInterface       $logger,
    ) {}

    /**
     * Queues the folders of the files a check found missing or changed, when Check Files on Disk
     * and Auto-Scan Folders with Changed Files are both on. It is best effort: a failed read or
     * launch is logged and queues nothing, and a later check asks again.
     *
     * The launch is deferred, so it writes the job without the queue drain and the Mercure
     * publish of {@see TaskHandler::launch()}, and the job starts on the next drain.
     *
     * @param array<string, int|null> $changed Each file's path, and its modification time or null when the disk has no such file.
     */
    public function queue(array $changed): void
    {
        if (!$this->config->settingBool('ui.check_file') || !$this->config->settingBool('ui.check_file_auto_scan')) {
            return;
        }

        $now = time();
        $changedAt = [];
        foreach ($changed as $filePath => $modifiedAt) {
            $folder = dirname($filePath);
            if ($filePath !== '-' && $folder !== '.' && $folder !== '') {
                $changedAt[$folder] = max($changedAt[$folder] ?? 0, self::credibleTime($modifiedAt, $now));
            }
        }
        if ($changedAt === []) {
            return;
        }

        // A share may take the whole patience to answer, so it is asked before the lock is held.
        $ended = $this->endedScanStarts();
        if ($ended === null) {
            return;
        }
        foreach ($this->folderTimes(array_keys(array_intersect_key($changedAt, $ended))) as $folder => $folderTime) {
            $changedAt[$folder] = max($changedAt[$folder], self::credibleTime($folderTime, $now));
        }

        $this->lock->run(function () use ($changedAt): void {
            $this->queueUncovered($changedAt);
        });
    }

    /**
     * Queues the folders no auto scan covers. The jobs are read again under the lock, because
     * another check may have queued a folder, and a scan may have ended, since the first read.
     *
     * @param array<string, int> $changedAt When something in each folder last changed, or 0 when the disk gave no time.
     */
    private function queueUncovered(array $changedAt): void
    {
        $scanKey = $this->taskRegistry->scanKeyFor('scan-and-update');
        $unfinished = $this->taskQueueRepository->unfinishedTargetPaths($scanKey, self::TRIGGER_SOURCE)
            ->log($this->resultHandler, __METHOD__);
        $ended = $this->endedScanStarts();
        if ($unfinished->isFailure() || $ended === null) {
            return;
        }

        $folders = array_values(array_filter(
            array_diff(array_keys($changedAt), $unfinished->getValue()),
            static fn(string $folder): bool => !isset($ended[$folder]) || $changedAt[$folder] >= $ended[$folder],
        ));
        if ($folders === []) {
            $this->logger->debug(
                'Auto-scan skipped: each folder has an auto scan queued or running, or nothing in it changed since its last one.',
                LogCategory::forClass(self::class),
            );

            return;
        }

        // The checks above find its scans by their trigger source, so it joins only its own.
        $launch = $this->taskHandler->launchDeferred([
            'task_key'       => $scanKey,
            'target_paths'   => $folders,
            'trigger_source' => self::TRIGGER_SOURCE,
            'scan_gates'     => 'scan-and-update',
            TaskHandler::JOINS_OWN_SOURCE_INPUT => true,
        ])->log($this->resultHandler, __METHOD__);
        if ($launch->isFailure()) {
            return;
        }

        $this->logger->verbose(sprintf(
            'Auto-scan queued (deferred) for %s with missing or stale files: %s',
            CountFormatter::withNoun(count($folders), 'folder', 'folders'),
            implode(', ', array_map(LogText::path(...), $folders)),
        ), LogCategory::forClass(self::class));
    }

    /**
     * When the latest auto scan of each folder started, for the ended scans that still hold their
     * folders back, or null when the jobs cannot be read.
     *
     * @return array<string, int>|null
     */
    private function endedScanStarts(): ?array
    {
        $ended = $this->taskQueueRepository->endedTargetStarts(
            $this->taskRegistry->scanKeyFor('scan-and-update'),
            self::TRIGGER_SOURCE,
            SettingsRegistry::AUTO_SCAN_REPEAT_SECONDS,
            SettingsRegistry::AUTO_SCAN_FAILED_RETRY_SECONDS,
        )->log($this->resultHandler, __METHOD__);

        return $ended->isFailure() ? null : $ended->getValue();
    }

    /**
     * When an entry was last added to or removed from each folder, which is when a file in it was
     * deleted or replaced. A folder that is gone takes the time of the nearest folder above it
     * that is on disk, up to the library path. A folder the disk gave no answer about is left out.
     *
     * @param list<string> $folders
     * @return array<string, int>
     */
    private function folderTimes(array $folders): array
    {
        if ($folders === []) {
            return [];
        }
        $libraryPaths = $this->libraryRepository->listPathStrings(null)->log($this->resultHandler, __METHOD__);
        if ($libraryPaths->isFailure()) {
            return [];
        }

        $lineages = [];
        $positions = [];
        $questions = [];
        foreach ($folders as $folder) {
            for ($at = $folder, $below = ''; $at !== $below && PathGuard::isAllowed($at, $libraryPaths->getValue()); $below = $at, $at = dirname($at)) {
                $lineages[$folder][] = $at;
                if (!isset($positions[$at])) {
                    $positions[$at] = count($questions);
                    $questions[] = [DiskOps::STAT, $at];
                }
            }
        }
        if ($questions === []) {
            return [];
        }
        $answers = $this->rootGuard->ask($questions, SettingsRegistry::MEDIA_TABLE_CHECK_PATIENCE_SECONDS);

        $times = [];
        foreach ($lineages as $folder => $lineage) {
            foreach ($lineage as $at) {
                $answer = $answers[$positions[$at]] ?? null;
                if (is_array($answer)) {
                    $times[$folder] = RowCast::int($answer['mtime'] ?? null);
                }
                if ($answer !== false) {
                    break;
                }
            }
        }

        return $times;
    }

    /**
     * The time as one to compare with a scan's start, or 0 for no time and for a time still to
     * come, which a wrong clock or a wrong file date gives and which reads as newer than any scan.
     */
    private static function credibleTime(?int $time, int $now): int
    {
        return $time !== null && $time <= $now ? $time : 0;
    }
}
