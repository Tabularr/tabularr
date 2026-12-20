<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Processors;

use App\Core\Models\Result;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\ItemResult;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\RingStop;
use App\Tasks\Batch\Results\TaskSkip;

/**
 * What the batch of one item answers about the files that trade names with it, which a task passes to
 * the shared rename, see {@see AbstractBatchProcessor::ringTurn()}. The batch belongs to the task that
 * runs, while {@see \App\Tasks\User\Manage\RenameFiles} also renames for other tasks.
 */
final readonly class RingTurn
{
    /**
     * @param \Closure(non-empty-list<string>, list<string>): ?RingStop $stop What keeps the files from trading names, asked without a claim.
     * @param \Closure(non-empty-list<string>, list<string>): ?RingStop $claim The same, and claims them all for the item when nothing does.
     * @param \Closure(RingStop, TaskSkip): Result<ProcessOutcome> $stopped What the item reports when it keeps its name.
     * @param \Closure(array<string, ProcessOutcome>): void $settle Settles the files, each by the path it had.
     */
    public function __construct(
        public \Closure $stop,
        public \Closure $claim,
        public \Closure $stopped,
        public \Closure $settle,
    ) {}

    /**
     * What the file at `$path`, the item of this batch that is worked on, reports when `$stop` keeps its
     * ring from trading names. The file that stops them says why itself, in its own words where the task
     * has some or with `$own`, and every other one names it with `$others`.
     *
     * @return Result<ProcessOutcome>
     */
    public function kept(string $path, RingStop $stop, TaskSkip $own, TaskSkip $others): Result
    {
        $why = FileReportDetail::text($stop->why);
        if ($stop->path === $path && $stop->inUse === null) {
            return $stop->own ?? ItemResult::skippedReason($own->withDetail($why));
        }

        return ($this->stopped)($stop, $others->withDetail($why));
    }
}
