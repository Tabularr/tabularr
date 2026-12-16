<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ResultHandler;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;

/**
 * Queues the scan that reads the files a scan left because they were still being written.
 *
 * A scan leaves such a file as it is, see docs/LIBRARY_SCAN_CONTRACT.md "A file still being
 * written waits for the scan after the write". The folder watcher scans a folder after the last
 * write of a copy it sees, and a page that shows a changed file has Check Files on Disk queue a
 * scan, but a share written from another machine, a library with the watcher off, and a file no
 * page shows have neither. So the scan queues one plain scan of the files' folders for when they
 * stop changing, the hot window of the file-use check after this scan. A scan that leaves the files
 * again, as a scan during a long copy does, launches the same scan again, which moves its start
 * later rather than queueing another, so one scan reads the folders once the copy has ended. One
 * that the watcher or a page started first finds the files read already, which costs a walk of
 * the folders and nothing more.
 */
class StillWrittenScanLauncher
{
    /** Who starts the scan, which the Tasks page and the run's log name as Tabularr itself. */
    public const string TRIGGER_SOURCE = 'auto';

    public function __construct(
        private readonly TaskHandler $taskHandler,
        private readonly TaskRegistry $taskRegistry,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * Queues the scan of the folders of `$paths`, which nothing queues for no path. It is best
     * effort: a failed launch is logged, and the next scan of those folders reads the files.
     *
     * @param list<string> $paths the files a scan left because they were still being written
     */
    public function queue(array $paths): void
    {
        $folders = array_values(array_unique(array_map(static fn(string $path): string => dirname($path), $paths)));
        if ($folders === []) {
            return;
        }

        $launch = $this->taskHandler->launchDelayed([
            'task_key'       => $this->taskRegistry->scanKeyFor('scan'),
            'target_paths'   => $folders,
            'trigger_source' => self::TRIGGER_SOURCE,
            'scan_gates'     => 'scan',
        ], SettingsRegistry::FILE_USE_HOT_WINDOW_SECONDS)->log($this->resultHandler, __METHOD__);
        if ($launch->isFailure()) {
            return;
        }

        $this->logger->verbose(sprintf(
            'Queued a scan of %s in %d seconds for the files still being written: %s',
            CountFormatter::withNoun(count($folders), 'folder', 'folders'),
            SettingsRegistry::FILE_USE_HOT_WINDOW_SECONDS,
            implode(', ', array_map(LogText::path(...), $folders)),
        ), LogCategory::forClass(self::class));
    }
}
