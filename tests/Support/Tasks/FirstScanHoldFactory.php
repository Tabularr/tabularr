<?php

declare(strict_types=1);

namespace Tests\Support\Tasks;

use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\LibraryFirstScans;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\FirstScanHold;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Jobs\TaskJobRepository;
use Override;
use Tests\Support\Logging\SpyLogger;

/**
 * Builds the first scan hold over a {@see LibraryFirstScans} double and a fixed list of active
 * jobs, the newest first. The double answers only the read that leaves out the jobs of the named
 * trigger sources, as the repository does, and fails the read of every active job, so a hold that
 * reads the thousands of runs the watcher can queue fails its tests.
 */
final class FirstScanHoldFactory
{
    /** @param list<TaskJob> $active */
    public static function over(LibraryFirstScans $firstScans, array $active = []): FirstScanHold
    {
        $jobs = new class ($active) extends TaskJobRepository {
            /** @param list<TaskJob> $active */
            public function __construct(private readonly array $active)
            {
                // The parent's database is never built. Only the active jobs are read.
            }

            #[Override]
            public function listActiveJobs(int $limit = 200): Result
            {
                return Result::databaseFailure('The hold reads only the active jobs that can start a first scan.');
            }

            #[Override]
            public function listActiveJobsNotTriggeredBy(array $triggerSources): Result
            {
                /** @var Result<list<TaskJob>> $result */
                $result = Result::successWithArray(
                    array_values(array_filter($this->active, static fn(TaskJob $job): bool => !in_array($job->triggerSource, $triggerSources, true))),
                    'Active jobs read in memory.',
                );

                return $result;
            }
        };
        $logger = new SpyLogger();

        return new FirstScanHold($firstScans, $jobs, new TaskRegistry(), new ResultHandler($logger), $logger);
    }
}
