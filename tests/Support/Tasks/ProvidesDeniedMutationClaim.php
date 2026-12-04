<?php

declare(strict_types=1);

namespace Tests\Support\Tasks;

use App\Core\Models\Result;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Locking\FileMutationClaim;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Execution\TaskDeadline;
use App\Tasks\Jobs\TaskQueueRepository;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\FileTransferFactory;

/** Attaches a job whose source file stays claimed by another run. */
trait ProvidesDeniedMutationClaim
{
    /** Refuses the mutation through the existing batch claim backend with a zero timeout. */
    private function denyMutation(AbstractBatchProcessor $task, TaskRunFile $file): void
    {
        $queue = self::createStub(TaskQueueRepository::class);
        $queue->method('tryClaimFileForProcessing')->willReturn(Result::successWithBool(false));
        $batch = new BatchContext([$file]);
        $batch->setFileMutationClaim(new FileMutationClaim(
            $queue,
            FileTransferFactory::silentLogger(),
            82,
            new TaskDeadline(new SettableMonotonicClock()),
        ));
        (new \ReflectionProperty(AbstractBatchProcessor::class, 'currentBatch'))->setValue($task, $batch);
    }
}
