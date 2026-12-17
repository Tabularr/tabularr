<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\LibraryRepository;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJobRepository;

/**
 * Queues the scan that reads the files a scan left because they were still being written.
 *
 * A scan leaves such a file as it is, see docs/LIBRARY_SCAN_CONTRACT.md "A file still being
 * written waits for the scan after the write". The folder watcher scans a folder after the last
 * write of a copy it sees, and a page that shows a changed file has Check Files on Disk queue a
 * scan, but a share written from another machine, a library with the watcher off, and a file no
 * page shows have neither. So the scan queues one plain scan of the files' folders for when they
 * stop changing, the hot window of the file-use check after this scan. A file that lies in a
 * library's own folder, or in a folder that holds a library, is scanned alone, because a scan of
 * that folder walks the whole library.
 *
 * A scan that leaves the files again while that scan waits launches the same scan again, which
 * moves its start later rather than queueing another. The scan this launcher queued that finds the
 * same files still being written queues the next one twice as far ahead as it waited itself, up to
 * {@see LONGEST_WAIT_SECONDS}, so a file written for hours in place, as a download client or a
 * recorder writes one, is scanned a few times rather than every two minutes, and one that never
 * stops changing is scanned four times an hour. One that the watcher or a page started first finds
 * the files read already, which costs a walk of the folders and nothing more.
 */
class StillWrittenScanLauncher
{
    /** Who starts the scan, which the Tasks page and the run's log name as Tabularr itself. */
    public const string TRIGGER_SOURCE = 'auto';

    /** The longest a scan this launcher queues waits, which is eight times the first wait. */
    public const int LONGEST_WAIT_SECONDS = 8 * SettingsRegistry::FILE_USE_HOT_WINDOW_SECONDS;

    public function __construct(
        private readonly TaskHandler $taskHandler,
        private readonly TaskRegistry $taskRegistry,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
        private readonly LibraryRepository $libraries,
        private readonly TaskJobRepository $jobs,
    ) {}

    /**
     * Queues the scan of the folders of `$paths`, or of the files themselves in a library's own
     * folder, which nothing queues for no path. It is best effort: a failed launch is logged, and
     * the next scan of those folders reads the files.
     *
     * @param list<string> $paths the files a scan left because they were still being written
     * @param int $leftBy the run of the scan that left them, which says how long the next one waits
     */
    public function queue(array $paths, int $leftBy = 0): void
    {
        $targets = $this->targetsOf($paths);
        if ($targets === []) {
            return;
        }
        $wait = $this->waitAfter($leftBy, $targets);

        $launch = $this->taskHandler->launchDelayed([
            'task_key'       => $this->taskRegistry->scanKeyFor('scan'),
            'target_paths'   => $targets,
            'trigger_source' => self::TRIGGER_SOURCE,
            'scan_gates'     => 'scan',
        ], $wait)->log($this->resultHandler, __METHOD__);
        if ($launch->isFailure()) {
            return;
        }

        $this->logger->verbose(sprintf(
            'Queued a scan of %s in %d seconds for the files still being written: %s',
            CountFormatter::withNoun(count($targets), 'path', 'paths'),
            $wait,
            implode(', ', array_map(LogText::path(...), $targets)),
        ), LogCategory::forClass(self::class));
    }

    /**
     * The folder of each path, or the path itself where its folder is a library's own folder or
     * holds one. A library list that cannot be read scans each folder.
     *
     * @param list<string> $paths
     * @return list<string>
     */
    private function targetsOf(array $paths): array
    {
        if ($paths === []) {
            return [];
        }
        $listed = $this->libraries->listActivePaths()->log($this->resultHandler, __METHOD__);
        $libraryFolders = $listed->isSuccess() ? array_values(array_filter($listed->getValue(), static fn(mixed $folder): bool => is_string($folder) && !PathNormalizer::isBlank($folder))) : [];
        $targets = [];
        foreach ($paths as $path) {
            $folder = dirname($path);
            $holdsALibrary = false;
            foreach ($libraryFolders as $libraryFolder) {
                if (PathNormalizer::isAncestorOrEqualOnDisk(rtrim($folder, '/\\'), rtrim($libraryFolder, '/\\'))) {
                    $holdsALibrary = true;
                    break;
                }
            }
            $targets[] = $holdsALibrary ? $path : $folder;
        }

        return array_values(array_unique($targets));
    }

    /**
     * How long the scan of `$targets` waits: twice as long as the run that left the files waited,
     * up to {@see LONGEST_WAIT_SECONDS}, when this launcher queued that run for the same paths, and
     * the hot window of the file-use check for any other run.
     *
     * @param list<string> $targets
     */
    private function waitAfter(int $leftBy, array $targets): int
    {
        $first = SettingsRegistry::FILE_USE_HOT_WINDOW_SECONDS;
        if ($leftBy < 1) {
            return $first;
        }
        $read = $this->jobs->getById($leftBy);
        $job = $read->isSuccess() ? $read->getValue() : null;
        if ($job === null || $job->triggerSource !== self::TRIGGER_SOURCE || $job->notBefore === null) {
            return $first;
        }
        $theirs = $job->targetPaths;
        $ours = $targets;
        sort($theirs);
        sort($ours);
        $queued = DbClock::parse($job->queuedAt);
        $start = DbClock::parse($job->notBefore);
        if ($theirs !== $ours || $queued === null || $start === null) {
            return $first;
        }

        return min(self::LONGEST_WAIT_SECONDS, max($first, 2 * ($start - $queued)));
    }
}
