<?php

declare(strict_types=1);

namespace App\Connections\Registry;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * Counts and deletes everything a connection stored, through the {@see ConnectionDataPurge} of
 * every domain, in steps that let other writes in between.
 */
class ConnectionDataClears
{
    /** The longest pause after a step, which lets a waiting write take the lock. */
    private const int MAX_PAUSE_US = 100_000;

    public function __construct(
        private readonly ConnectionDataClearRepository $repository,
        private readonly ConnectionDataPurge $purge,
    ) {}

    /**
     * Counts what a clear of the connection deletes that a person would miss.
     *
     * @return Result<list<ConnectionDataCount>>
     */
    public function countData(int $connectionId): Result
    {
        return $this->purge->countData($connectionId);
    }

    /**
     * Deletes everything the connection stored and finishes the owed clear. It stops between two
     * steps when `$goOn` answers false or the owed row is gone.
     *
     * @param callable(int, int): bool $goOn Called after each step with the rows deleted so far and the rows counted before.
     * @return Result<ConnectionDataClearOutcome>
     */
    public function run(ConnectionDataClear $clear, callable $goOn): Result
    {
        $counts = $this->countData($clear->connectionId);
        if ($counts->isFailure()) {
            return $counts;
        }
        $total = array_sum(array_map(static fn(ConnectionDataCount $count): int => $count->count, $counts->getValue()));
        $begun = $this->repository->begin($clear->connectionId, $total);
        if ($begun->isFailure()) {
            return $begun;
        }
        if (!$begun->getValue()) {
            return self::outcome(0, false);
        }

        $deleted = 0;
        $startedAt = hrtime(true);
        foreach ($this->purge->clear($clear->connectionId) as $step) {
            if ($step->isFailure()) {
                return $step;
            }
            $deleted += $step->getValue();
            $advanced = $this->repository->advance($clear->connectionId, $step->getValue());
            if ($advanced->isFailure()) {
                return $advanced;
            }
            if (!$advanced->getValue() || !$goOn($deleted, $total)) {
                return self::outcome($deleted, false);
            }
            usleep(min(self::MAX_PAUSE_US, intdiv(hrtime(true) - $startedAt, 1000)));
            $startedAt = hrtime(true);
        }
        $finished = $this->repository->finish($clear->connectionId);
        if ($finished->isFailure()) {
            return $finished;
        }

        return self::outcome($deleted, true);
    }

    /** @return Result<ConnectionDataClearOutcome> */
    private static function outcome(int $rows, bool $finished): Result
    {
        return Result::successWithObject(new ConnectionDataClearOutcome($rows, $finished), $finished ? 'Connection data cleared.' : 'The clear stopped before its end.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
