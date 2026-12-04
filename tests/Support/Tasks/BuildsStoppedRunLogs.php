<?php

declare(strict_types=1);

namespace Tests\Support\Tasks;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Library\Scanner\Parallel\ProviderLaneStateRepository;
use App\Tasks\Logging\StoppedRunLog;
use App\Tasks\Logging\TaskLogRepository;

/**
 * Builds what a test that stops a run needs: a {@see StoppedRunLog}, through {@see StoppedRunLogs},
 * and the lane states a stop deletes.
 */
trait BuildsStoppedRunLogs
{
    /**
     * A log over a folder of its own under the temp directory, which saves to `$repository`,
     * or to one that stores nothing when none is given.
     */
    protected static function stoppedRunLog(?string $directory = null, ?TaskLogRepository $repository = null, ?LoggerInterface $logger = null, ?int $maxBytes = null): StoppedRunLog
    {
        return StoppedRunLogs::inDirectory($directory, $repository, $logger, $maxBytes);
    }

    /** Lane states that hold no row, so every delete a stop asks for deletes nothing. */
    protected static function noProviderLaneStates(): ProviderLaneStateRepository
    {
        $states = self::createStub(ProviderLaneStateRepository::class);
        $states->method('forgetRunsOfEndedScans')->willReturn(Result::successWithInt(0));
        $states->method('forgetRun')->willReturn(Result::successWithInt(0));

        return $states;
    }
}
