<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Core\Background\BackgroundDuty;
use App\Core\Models\Result;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\Library\Merge\MediaTitleOwedMergeRepository;
use App\Library\Statistics\FileAddedDatesOwed;
use App\Tasks\Execution\AfterStartupLauncher;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJobRepository;
use Override;

/**
 * Starts Rebuild Title Metadata, with only the waiting titles, by itself while a connection turned
 * on or off, deleted, marked missing, or brought back still waits for its titles to be owed a merge,
 * see {@see MediaTitleOwedMergeRepository::oweRecordedConnections()}, or the files of a media server
 * so changed still wait for their File Added date, see {@see FileAddedDatesOwed}.
 *
 * A save that turns a connection on or off queues that run itself, so this duty catches only what
 * no save queued: an update that found a server already off, and a run that a stop, a restart, or
 * Cancel ended before it owed every title or dated every file, which goes on from there. It looks
 * once a minute while anything waits, and every {@see SETTLED_SECONDS} once nothing waits, and it
 * starts nothing while a run of the task waits or runs, or for {@see REST_SECONDS} after one ended.
 * A run it starts in the first minutes after Tabularr started waits until the startup wait ends,
 * through {@see AfterStartupLauncher}, and a save that left work starts that run at once, through
 * {@see \App\Tasks\Execution\TaskHandler::launchNow()}.
 */
final class ConnectionUseOwedDuty implements BackgroundDuty
{
    private const int TICK_SECONDS = 60;

    /** How long after a run of the task ended the duty waits before it starts another. */
    public const int REST_SECONDS = 600;

    /** How long the duty waits between two looks once no title and no file waits. */
    public const int SETTLED_SECONDS = 600;

    private ?float $lastTick = null;

    private int $wait = self::TICK_SECONDS;

    public function __construct(
        private readonly FileAddedDatesOwed $fileDates,
        private readonly MediaTitleOwedMergeRepository $titles,
        private readonly AfterStartupLauncher $launcher,
        private readonly TaskRegistry $taskRegistry,
        private readonly TaskJobRepository $jobs,
        private readonly MonotonicClock $clock,
        private readonly ResultHandler $handler,
    ) {}

    #[Override]
    public function name(): string
    {
        return 'connection-use-owed';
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
        $owed = $this->titles->anyConnectionRecorded()->log($this->handler, __METHOD__);
        if ($owed->isSuccess() && !$owed->getValue()) {
            $owed = $this->fileDates->anyOwed()->log($this->handler, __METHOD__);
        }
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
        $launched = $this->launcher->launch([
            'task_key'       => $taskKey,
            'target_paths'   => [],
            'trigger_source' => 'auto',
            'options'        => [RebuildTitleMetadataSystemTask::OWED_ONLY => true],
            'target_summary' => 'The titles and files of each connection that was turned on or off, which a stopped run or an update left waiting.',
        ])->log($this->handler, __METHOD__);

        return $launched->isFailure() ? Result::noOp() : Result::success();
    }

    /** Nothing is held between passes. */
    #[Override]
    public function shutdown(): void {}
}
