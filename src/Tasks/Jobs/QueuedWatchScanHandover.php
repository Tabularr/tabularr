<?php

declare(strict_types=1);

namespace App\Tasks\Jobs;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ResultHandler;
use App\Library\Scanner\QueuedWatchFolders;
use App\Library\Scanner\QueuedWatchScans;
use App\Realtime\Mercure\MercurePublisher;
use App\Tasks\Execution\Models\JobLifecycle;
use Override;

/**
 * Hands a running library scan the folders that queued watch scans hold, and takes the ones it
 * walked out of those jobs.
 *
 * {@see TaskQueueRepository::findQueuedWatchScanPaths()} reads them and
 * {@see TaskQueueRepository::takeQueuedWatchScanPaths()} takes them in one transaction once
 * the walk has returned. This tells each open dashboard about every job that ended because
 * nothing was left in it.
 */
final readonly class QueuedWatchScanHandover implements QueuedWatchScans
{
    public function __construct(
        private TaskQueueRepository $taskQueueRepository,
        private MercurePublisher    $mercurePublisher,
        private LoggerInterface     $logger,
        private ResultHandler       $resultHandler,
    ) {}

    /** @return Result<QueuedWatchFolders> */
    #[Override]
    public function foldersWithin(array $roots, int $byJobId): Result
    {
        $read = $this->taskQueueRepository->findQueuedWatchScanPaths($roots)
            ->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return $read;
        }
        // Only the task list reads the time, so a failed write changes no take.
        $this->taskQueueRepository->recordWatchIntakeRead($byJobId, $read->getValue()['readAt'])
            ->log($this->resultHandler, __METHOD__);

        return Result::successWithObject(
            new QueuedWatchFolders($read->getValue()['paths'], $read->getValue()['readAt'], $read->getValue()['files']),
            'Read the queued watch-scan folders.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<int> */
    #[Override]
    public function takeWalked(QueuedWatchFolders $read, array $walked, int $byJobId): Result
    {
        $takeResult = $this->taskQueueRepository->takeQueuedWatchScanPaths($walked, $read->readAt, $byJobId)
            ->log($this->resultHandler, __METHOD__);
        if ($takeResult->isFailure()) {
            return $takeResult;
        }
        $taken = $takeResult->getValue();

        foreach ($taken['ended'] as $jobId) {
            $this->mercurePublisher->publishJobQueued($jobId, $taken['taskKey'], JobLifecycle::Completed->value, 100)
                ->log($this->resultHandler, __METHOD__);
        }
        if ($taken['paths'] !== [] || $taken['changed'] !== []) {
            $this->logger->verbose(sprintf(
                'The running library scan took %s it walked from queued watch scans, and %s ended with nothing left.%s',
                CountFormatter::withNoun(count($taken['paths']), 'folder', 'folders'),
                CountFormatter::withNoun(count($taken['ended']), 'job', 'jobs'),
                $taken['changed'] === [] ? '' : sprintf(
                    ' %s changed while it walked and %s every folder: #%s.',
                    CountFormatter::withNoun(count($taken['changed']), 'job', 'jobs'),
                    count($taken['changed']) === 1 ? 'keeps' : 'keep',
                    implode(', #', $taken['changed']),
                ),
            ), LogCategory::forClass(self::class));
        }

        return Result::successWithInt(count($taken['ended']), 'Took the walked watch-scan folders.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
