<?php

declare(strict_types=1);

namespace App\Tasks\User\Manage;

use App\Core\Files\UnfinishedUploads;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\Plans\UploadPlan;
use Override;

/**
 * The staging ids of the Upload Files runs that have not ended, read from their plans.
 *
 * A run whose plan does not validate makes the whole answer a failure, because its staging id
 * cannot be read and a sweep then keeps every upload, which costs only disk space until the run
 * ends.
 */
final class UnfinishedUploadRuns implements UnfinishedUploads
{
    public function __construct(
        private readonly TaskJobRepository $jobs,
        private readonly TaskRegistry      $taskRegistry,
    ) {}

    /** @return Result<array<string, true>> */
    #[Override]
    public function stagingIds(): Result
    {
        $runs = $this->jobs->unfinishedOf($this->taskRegistry->keyFor(UploadFiles::class));
        if ($runs->isFailure()) {
            return $runs;
        }

        $ids = [];
        foreach ($runs->getValue() as $run) {
            $plan = UploadPlan::fromArray($run->plan());
            $upload = $plan->isSuccess() ? $plan->getValue() : null;
            if (!$upload instanceof UploadPlan) {
                return Result::invalidArgumentFailure(sprintf('Upload #%d carries a plan that does not validate.', $run->id))
                    ->withCause($plan)->withCategory(LogCategory::forClass(self::class));
            }
            $ids[$upload->stagingId] = true;
        }

        return Result::successWithArray($ids, 'The unfinished uploads read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
