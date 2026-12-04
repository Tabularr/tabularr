<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Core\Events\EventRepository;
use App\Core\Health\SystemHealthService;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Statistics\LibraryTotals;
use App\Library\Statistics\LibraryTotalsCache;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\Staging\StagedOutputRepository;
use App\Updates\UpdateAvailability;
use App\Updates\UpdateService;
use App\Web\Api\V1\Http\Timestamp;
use App\Web\Api\V1\Queries\LibraryQuery;
use App\Web\Api\V1\Resources\HealthResource;

/**
 * Every number a dashboard tile shows, read in one pass for `GET /api/v1/system/summary`.
 *
 * Each read is an index seek or a stored row, so a dashboard can ask every few seconds. The
 * library totals come from {@see LibraryTotalsCache}, which recounts only after a file
 * changed. The shape is `SystemSummary` in `api/openapi.yaml`, and a dashboard picks the
 * values it shows, so nothing here is optional per caller.
 *
 * Not final, because the controller's unit test doubles it.
 */
class SystemSummaryReader
{
    /**
     * How far back the error and warning counts reach, as a `DateTimeImmutable::modify()` step.
     *
     * The spec and the dashboard guides promise 24 hours, so this is the API's contract and no
     * setting.
     */
    public const string EVENT_WINDOW = '-24 hours';

    public function __construct(
        private readonly LibraryTotalsCache $libraryTotals,
        private readonly LibraryQuery $libraries,
        private readonly TaskJobRepository $jobs,
        private readonly TaskRegistry $taskRegistry,
        private readonly StagedOutputRepository $stagedOutputs,
        private readonly EventRepository $events,
        private readonly SystemHealthService $systemHealth,
        private readonly UpdateService $updates,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * The summary as of now, or the first read that failed.
     *
     * @return Result<array<string, mixed>>
     */
    public function read(): Result
    {
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $library = $this->library();
        if ($library->isFailure()) {
            return $library;
        }
        $tasks = $this->tasks();
        if ($tasks->isFailure()) {
            return $tasks;
        }
        $scanPercent = $this->jobs->activeScanPercent()->log($this->resultHandler, __METHOD__);
        if ($scanPercent->isFailure()) {
            return $scanPercent;
        }
        $staged = $this->staged();
        if ($staged->isFailure()) {
            return $staged;
        }
        $since = $now->modify(self::EVENT_WINDOW);
        $problems = $this->events->countProblemsSince($since->format('Y-m-d H:i:s.v'))->log($this->resultHandler, __METHOD__);
        if ($problems->isFailure()) {
            return $problems;
        }
        $percent = $scanPercent->getValue();
        $issues = $this->systemHealth->issues();

        return Result::successWithArray([
            'time'    => Timestamp::fromUnix($now->getTimestamp()),
            'library' => $library->getValue(),
            'tasks'   => $tasks->getValue(),
            'scan'    => ['running' => $percent !== null, 'percent' => $percent],
            'staged'  => $staged->getValue(),
            'events'  => [
                'errors'   => $problems->getValue()['error'],
                'warnings' => $problems->getValue()['warning'],
                'since'    => Timestamp::fromUnix($since->getTimestamp()),
            ],
            'health'  => HealthResource::summary($issues),
            'update'  => $this->update(),
        ], 'System summary read.', LogLevel::Debug);
    }

    /** @return Result<array<string, mixed>> */
    private function library(): Result
    {
        $totals = $this->libraryTotals->read()->log($this->resultHandler, __METHOD__);
        if ($totals->isFailure()) {
            return $totals;
        }
        $libraries = $this->libraries->count('library')->log($this->resultHandler, __METHOD__);
        if ($libraries->isFailure()) {
            return $libraries;
        }

        return Result::successWithArray(self::libraryFields($libraries->getValue(), $totals->getValue()), 'Library summarized.', LogLevel::Debug);
    }

    /** @return Result<array<string, mixed>> */
    private function tasks(): Result
    {
        $unfinished = $this->jobs->countUnfinished()->log($this->resultHandler, __METHOD__);
        if ($unfinished->isFailure()) {
            return $unfinished;
        }
        $unreviewed = $this->jobs->countUnreviewedFailures()->log($this->resultHandler, __METHOD__);
        if ($unreviewed->isFailure()) {
            return $unreviewed;
        }
        $latest = $this->jobs->latestFinished()->log($this->resultHandler, __METHOD__);
        if ($latest->isFailure()) {
            return $latest;
        }

        return Result::successWithArray([
            'running'          => $unfinished->getValue()['running'],
            'queued'           => $unfinished->getValue()['queued'],
            'failedUnreviewed' => $unreviewed->getValue(),
            'lastFinished'     => $this->lastFinished($latest->getValue()),
        ], 'Tasks summarized.', LogLevel::Debug);
    }

    /** @return Result<array<string, mixed>> */
    private function staged(): Result
    {
        $files = $this->stagedOutputs->countWaiting()->log($this->resultHandler, __METHOD__);
        if ($files->isFailure()) {
            return $files;
        }
        $bytes = $this->stagedOutputs->totalBytes()->log($this->resultHandler, __METHOD__);
        if ($bytes->isFailure()) {
            return $bytes;
        }

        return Result::successWithArray(['files' => $files->getValue(), 'bytes' => $bytes->getValue()], 'Staged outputs summarized.', LogLevel::Debug);
    }

    /** @return array<string, mixed> */
    private static function libraryFields(int $libraries, LibraryTotals $totals): array
    {
        return [
            'libraries'    => $libraries,
            'titles'       => $totals->titles,
            'titlesByKind' => $totals->titlesByKind,
            'files'        => $totals->files,
            'bytes'        => $totals->bytes,
        ];
    }

    /** @return array<string, mixed>|null */
    private function lastFinished(?TaskJob $job): ?array
    {
        if ($job === null) {
            return null;
        }

        return [
            'id'         => $job->id,
            'taskKey'    => $job->taskKey,
            'taskName'   => $this->taskRegistry->get($job->taskKey)?->getLabel(),
            'status'     => $job->status,
            'finishedAt' => Timestamp::fromDb($job->finishedAt),
            'counts'     => ['changed' => $job->resultChanged, 'failed' => $job->resultFailed],
        ];
    }

    /** @return array<string, mixed> */
    private function update(): array
    {
        $status = $this->updates->status();

        return [
            'state'          => $status->state->value,
            'available'      => $status->state === UpdateAvailability::Available,
            'currentVersion' => $status->currentVersion,
            'latestVersion'  => $status->latestVersion === '' ? null : $status->latestVersion,
            'checkedAt'      => Timestamp::fromDb($status->checkedAt),
        ];
    }
}
