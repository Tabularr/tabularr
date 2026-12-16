<?php

declare(strict_types=1);

namespace Tests\Support\Tasks;

use App\Core\Models\Result;
use App\Tasks\Batch\Locking\FileMutationClaim;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Execution\TaskDeadline;
use App\Tasks\Jobs\TaskQueueRepository;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\FileTransferFactory;

/** Gives a batch a run whose claims hold every file but those another run has in work. */
trait HoldsFolderClaims
{
    /** @var list<string> The names of the files another run has in work. */
    private array $inWork = [];

    /** @var list<string> The paths the run holds now. */
    private array $claimed = [];

    private function claimsFiles(BatchContext $batch): BatchContext
    {
        $queue = self::createStub(TaskQueueRepository::class);
        $queue->method('tryClaimFileForProcessing')->willReturnCallback(function (int $jobId, int $id, ?string $path, array $along = []): Result {
            $along = array_values(array_filter($along, is_string(...)));
            if (array_intersect(array_map(static fn(string $held): string => basename($held), $along), $this->inWork) !== []) {
                return Result::successWithBool(false);
            }
            $this->claimed = array_values(array_unique([...$this->claimed, ...$along]));

            return Result::successWithBool(true);
        });
        $release = function (array $along): Result {
            $along = array_values(array_filter($along, is_string(...)));
            $this->claimed = array_values(array_diff($this->claimed, $along));

            return Result::successWithInt(count($along));
        };
        $queue->method('releaseFolderClaim')->willReturnCallback(static fn(int $jobId, array $along): Result => $release($along));
        $queue->method('releaseFileClaim')->willReturnCallback(static fn(int $jobId, int $id, ?string $path, array $along = []): Result => $release($along));
        $batch->setFileMutationClaim(new FileMutationClaim($queue, FileTransferFactory::silentLogger(), 82, new TaskDeadline(new SettableMonotonicClock()), 1000));

        return $batch;
    }
}
