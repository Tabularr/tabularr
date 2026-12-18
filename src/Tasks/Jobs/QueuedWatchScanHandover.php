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
 * Hands a running library scan the folders that waiting plain scans owe, and ends the ones it
 * walked.
 *
 * {@see ScanFoldersOwedRepository::foldersWithin()} reads them and
 * {@see ScanFoldersOwedRepository::takeWalked()} ends them in one transaction once the walk has
 * returned. This tells each open dashboard about every waiting scan that ended because nothing
 * was left in it.
 */
final readonly class QueuedWatchScanHandover implements QueuedWatchScans
{
    public function __construct(
        private ScanFoldersOwedRepository $owedFolders,
        private MercurePublisher          $mercurePublisher,
        private LoggerInterface           $logger,
        private ResultHandler             $resultHandler,
    ) {}

    /** @return Result<QueuedWatchFolders> */
    #[Override]
    public function foldersWithin(array $roots, int $byJobId): Result
    {
        return $this->owedFolders->foldersWithin($roots, $byJobId)->log($this->resultHandler, __METHOD__);
    }

    /** @return Result<int> */
    #[Override]
    public function takeWalked(QueuedWatchFolders $read, array $walked, int $byJobId): Result
    {
        $takeResult = $this->owedFolders->takeWalked($read, $walked, $byJobId)->log($this->resultHandler, __METHOD__);
        if ($takeResult->isFailure()) {
            return $takeResult;
        }
        $taken = $takeResult->getValue();

        foreach ($taken->endedJobIds as $jobId) {
            $this->mercurePublisher->publishJobQueued($jobId, $taken->taskKey, JobLifecycle::Completed->value, 100)
                ->log($this->resultHandler, __METHOD__);
        }
        if ($taken->folders !== [] || $taken->askedAgain > 0) {
            $this->logger->verbose(sprintf(
                'The running library scan took %s it walked from the waiting scans, and %s ended with nothing left.%s',
                CountFormatter::withNoun(count($taken->folders), 'folder', 'folders'),
                CountFormatter::withNoun(count($taken->endedJobIds), 'waiting scan', 'waiting scans'),
                $taken->askedAgain === 0 ? '' : sprintf(
                    ' %s asked for again while it walked %s owed to %s waiting scan.',
                    CountFormatter::withNoun($taken->askedAgain, 'folder', 'folders'),
                    $taken->askedAgain === 1 ? 'stays' : 'stay',
                    $taken->askedAgain === 1 ? 'its' : 'their',
                ),
            ), LogCategory::forClass(self::class));
        }

        return Result::successWithInt(count($taken->endedJobIds), 'Took the walked folders the waiting scans owed.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
