<?php

declare(strict_types=1);

namespace App\Tasks\Jobs;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ResultHandler;
use App\Library\RecentChanges\ChangeScanQueue;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use Override;

/**
 * Queues the plain targeted scan Get Recent Changes from Managers and Servers asks for, as the watcher queues one.
 *
 * A plain scan waiting in the queue takes the folders in, and otherwise a Library Scan job is
 * launched with {@see TaskQueueRepository::RECENT_CHANGES_TRIGGER}, which a running full scan
 * takes in as it takes in a watch scan. The ids each media server's change gave a folder ride on
 * the scan as {@see TaskJob::FEED_ITEM_IDS_OPTION}, so the scan fetches the folder's title by
 * them, and a scan that carries them is not taken in by a running scan, whose feed reads are
 * already done.
 */
final readonly class ChangeScanLauncher implements ChangeScanQueue
{
    public function __construct(
        private ScanFoldersOwedRepository $owedFolders,
        private FirstScanHold $firstScanHold,
        private TaskHandler $taskHandler,
        private TaskRegistry $taskRegistry,
        private ResultHandler $resultHandler,
        private LoggerInterface $logger,
    ) {}

    #[Override]
    public function foldersToScan(array $folders): array
    {
        return $this->firstScanHold->foldersToScan($folders, TaskQueueRepository::RECENT_CHANGES_TRIGGER);
    }

    #[Override]
    public function queue(array $folders, array $feedItemIds = []): Result
    {
        $absorbed = $this->owedFolders->addAutomaticFolders($folders, TaskQueueRepository::RECENT_CHANGES_TRIGGER, [], $feedItemIds)->log($this->resultHandler, __METHOD__);
        if ($absorbed->isSuccess() && $absorbed->getValue() > 0) {
            $this->logger->verbose(sprintf(
                'Added %s a connection changed to waiting library scan #%d.',
                CountFormatter::withNoun(count($folders), 'folder', 'folders'),
                $absorbed->getValue(),
            ), LogCategory::forClass(self::class));

            return Result::successWithInt($absorbed->getValue(), 'Folders added to a queued scan.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $input = [
            'task_key'       => $this->taskRegistry->scanKeyFor('scan'),
            'target_paths'   => $folders,
            'trigger_source' => TaskQueueRepository::RECENT_CHANGES_TRIGGER,
            'scan_gates'     => 'scan',
        ];
        if ($feedItemIds !== []) {
            $input[TaskJob::FEED_ITEM_IDS_OPTION] = TaskJob::feedItemIdsOption($feedItemIds);
        }
        $launch = $this->taskHandler->launch($input)->log($this->resultHandler, __METHOD__);
        if ($launch->isFailure()) {
            return $launch;
        }
        $jobId = Cast::toInt(Cast::toStringKeyedArray($launch->getValue())['job_id'] ?? 0);
        $this->logger->verbose(sprintf(
            'Queued scan #%d of %s a connection changed.',
            $jobId,
            CountFormatter::withNoun(count($folders), 'folder', 'folders'),
        ), LogCategory::forClass(self::class));

        return Result::successWithInt($jobId, 'Scan queued.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
