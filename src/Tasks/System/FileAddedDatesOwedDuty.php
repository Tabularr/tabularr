<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Core\Background\BackgroundDuty;
use App\Core\Models\Result;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\Library\Statistics\FileAddedDatesOwed;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJobRepository;
use Override;

/**
 * Starts Rebuild Title Metadata, with only the waiting titles, by itself while the files of a media
 * server turned on or off, or deleted, still wait for their File Added date, see
 * {@see FileAddedDatesOwed}.
 *
 * A save that turns a server on or off queues that run itself, so this duty catches only what no
 * save queued: an update that found a server already off, and a run that a stop, a restart, or
 * Cancel ended before it dated every file, which goes on from the place it reached. It looks once a
 * minute while files wait, and every {@see SETTLED_SECONDS} once none waits, and it starts nothing
 * while a run of the task waits or runs, or for {@see REST_SECONDS} after one ended.
 */
final class FileAddedDatesOwedDuty implements BackgroundDuty
{
    private const int TICK_SECONDS = 60;

    /** How long after a run of the task ended the duty waits before it starts another. */
    public const int REST_SECONDS = 600;

    /** How long the duty waits between two looks once no file waits. */
    public const int SETTLED_SECONDS = 600;

    private ?float $lastTick = null;

    private int $wait = self::TICK_SECONDS;

    public function __construct(
        private readonly FileAddedDatesOwed $fileDates,
        private readonly TaskHandler $taskHandler,
        private readonly TaskRegistry $taskRegistry,
        private readonly TaskJobRepository $jobs,
        private readonly MonotonicClock $clock,
        private readonly ResultHandler $handler,
    ) {}

    #[Override]
    public function name(): string
    {
        return 'file-added-dates-owed';
    }

    #[Override]
    public function secondsUntilNextTick(): int
    {
        return $this->lastTick === null ? 0
            : max(0, (int) ceil($this->wait - ($this->clock->now() - $this->lastTick)));
    }

    /** @return Result<null> */
    #[Override]
    public function tick(): Result
    {
        if ($this->secondsUntilNextTick() > 0) {
            return Result::noOp();
        }
        $this->lastTick = $this->clock->now();
        $owed = $this->fileDates->anyOwed()->log($this->handler, __METHOD__);
        if ($owed->isFailure() || !$owed->getValue()) {
            $this->wait = $owed->isFailure() ? self::TICK_SECONDS : self::SETTLED_SECONDS;

            return Result::noOp();
        }
        $this->wait = self::TICK_SECONDS;
        $taskKey = $this->taskRegistry->keyFor(RebuildTitleMetadataSystemTask::class);
        $active = $this->jobs->countActiveByTaskKey($taskKey)->log($this->handler, __METHOD__);
        if ($active->isFailure() || $active->getValue() > 0) {
            return Result::noOp();
        }
        $recent = $this->jobs->countFinishedWithinSeconds($taskKey, self::REST_SECONDS)->log($this->handler, __METHOD__);
        if ($recent->isFailure() || $recent->getValue() > 0) {
            return Result::noOp();
        }
        $launched = $this->taskHandler->launch([
            'task_key'       => $taskKey,
            'target_paths'   => [],
            'trigger_source' => 'auto',
            'options'        => [RebuildTitleMetadataSystemTask::OWED_ONLY => true],
            'target_summary' => 'The files of each media server turned on or off, dated again by the media servers in use.',
        ])->log($this->handler, __METHOD__);

        return $launched->isFailure() ? Result::noOp() : Result::success();
    }

    /** Nothing is held between passes. */
    #[Override]
    public function shutdown(): void {}
}
