<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Core\Files\UnreachableRootGuard;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\JobHeldFolderRepository;
use App\Tasks\Jobs\RunFolderHold;

/**
 * Queues one library scan of the folders that scans left because a run held them, once the run is done
 * with them.
 *
 * The worker asks when its run ends, however the run ended, and when the run has finished a title
 * whose files all stayed in its folder. {@see HeldFolderDuty} asks for a run that was killed with its
 * worker. The folders are marked as released first, so the scan reads them, and their rows go only once
 * the scan is queued, so a stop between the two leaves the debt for the duty.
 */
class HeldFolderScans
{
    /** Who starts the scan, which the Tasks page and the run's log name as Tabularr itself. */
    private const string TRIGGER_SOURCE = 'auto';

    public function __construct(
        private readonly JobHeldFolderRepository $folders,
        private readonly RunFolderHold $hold,
        private readonly MediaFileRepository $files,
        private readonly TaskHandler $taskHandler,
        private readonly TaskRegistry $taskRegistry,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
        private readonly StoppedMoveTitles $stoppedMoves,
        private readonly UnreachableRootGuard $guard,
    ) {}

    /** Lets library scans read the folder of a title the open run has finished, where it may. */
    public function titleFinished(string $titlePath): void
    {
        $folder = $this->hold->finishedTitle($titlePath);
        if ($folder !== null) {
            $this->settle($this->hold->jobId(), $folder);
        }
    }

    /** Lets library scans read every folder run `$jobId` held, or the one at `$folder`, and queues the scan of those a scan left. */
    public function settle(int $jobId, ?string $folder = null): void
    {
        // A run that is over and did not tell Sonarr and Radarr of the titles it moved whole has them
        // told before a library scan reads their folders, so the scan finds each title at its new folder.
        if ($folder === null) {
            $this->stoppedMoves->tellOf($jobId);
        }
        $asked = $this->folders->release($jobId, $folder)->log($this->resultHandler, __METHOD__);
        if ($asked->isFailure() || !$this->queue($jobId, $asked->getValue())) {
            return;
        }
        $this->folders->forgetReleased($jobId, $folder)->log($this->resultHandler, __METHOD__);
    }

    /**
     * @param list<string> $folders
     * @return bool Whether nothing is owed any more.
     */
    private function queue(int $jobId, array $folders): bool
    {
        // A folder the run moved away whole is gone with every row it had. Each folder is asked through
        // the guard, because the background runner settles the folders of a killed run too, and a read
        // of a hard NFS mount that stopped answering waits until the share answers. A folder whose share
        // gives no answer keeps the run's rows, so a later settle queues its scan.
        $targets = [];
        foreach ($folders as $folder) {
            $there = $this->guard->stat($folder);
            if ($there === null) {
                return false;
            }
            if ($there !== false || $this->files->holdsLiveFileUnder($folder)) {
                $targets[] = $folder;
            }
        }
        if ($targets === []) {
            return true;
        }
        $launch = $this->taskHandler->launch([
            'task_key'       => $this->taskRegistry->scanKeyFor('scan'),
            'target_paths'   => $targets,
            'trigger_source' => self::TRIGGER_SOURCE,
            'scan_gates'     => 'scan',
        ])->log($this->resultHandler, __METHOD__);
        if ($launch->isFailure()) {
            return false;
        }
        $this->logger->verbose(sprintf(
            'Queued a library scan of %s that scans left while task #%d moved files there.',
            CountFormatter::withNoun(count($targets), 'folder', 'folders'),
            $jobId,
        ), LogCategory::forClass(self::class));

        return true;
    }
}
