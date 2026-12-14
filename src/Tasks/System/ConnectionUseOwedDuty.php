<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Config\SettingsRegistry;
use App\Core\Background\BackgroundDuty;
use App\Core\Models\Result;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\Library\Merge\MediaTitleOwedMergeRepository;
use App\Library\Statistics\FileAddedDatesOwed;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJobRepository;
use Override;

/**
 * Starts Rebuild File Added Dates by itself while the files of a media server turned on or off, or
 * deleted, still wait for their File Added date, see {@see FileAddedDatesOwed}, and Rebuild Title
 * Metadata, with only the waiting titles, while a connection turned on or off, deleted, marked
 * missing, or brought back still waits for its titles to be owed a merge, see
 * {@see MediaTitleOwedMergeRepository::oweRecordedConnections()}.
 *
 * A save that turns a connection on or off queues both runs itself, so this duty catches only what
 * no save queued: an update that found a server already off, and a run that a stop, a restart, or
 * Cancel ended before it dated every file or owed every title, which goes on from there. It looks
 * once a minute while anything waits, and every {@see SETTLED_SECONDS} once nothing waits. Each of
 * the two tasks is judged on its own: the duty starts nothing of a task while a run of it waits or
 * runs, or for {@see REST_SECONDS} after one ended, and the dating is started first when both wait.
 *
 * Nothing Tabularr starts by itself runs in the first minutes after it starts, so a run the duty
 * starts within {@see SettingsRegistry::TASK_AFTER_STARTUP_DELAY_SECONDS} of the Background runner's
 * start waits on its row until that wait ends, and the Tasks page shows when it starts. A save, a
 * restore, or an import a person makes meanwhile starts the waiting run at once, through
 * {@see \App\Tasks\Execution\TaskHandler::launchNow()}.
 */
final class ConnectionUseOwedDuty implements BackgroundDuty
{
    private const int TICK_SECONDS = 60;

    /** How long after a run of a task ended the duty waits before it starts another run of it. */
    public const int REST_SECONDS = 600;

    /** How long the duty waits between two looks once no title and no file waits. */
    public const int SETTLED_SECONDS = 600;

    private ?float $lastTick = null;

    private int $wait = self::TICK_SECONDS;

    /** When the Background runner that holds the duty started, on the monotonic clock. */
    private readonly float $startedAt;

    public function __construct(
        private readonly FileAddedDatesOwed $fileDates,
        private readonly MediaTitleOwedMergeRepository $titles,
        private readonly TaskHandler $taskHandler,
        private readonly TaskRegistry $taskRegistry,
        private readonly TaskJobRepository $jobs,
        private readonly MonotonicClock $clock,
        private readonly ResultHandler $handler,
    ) {
        $this->startedAt = $this->clock->now();
    }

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
        $files = $this->fileDates->anyOwed()->log($this->handler, __METHOD__);
        $titles = $this->titles->anyConnectionRecorded()->log($this->handler, __METHOD__);
        $failed = $files->isFailure() || $titles->isFailure();
        $filesWait = $files->isSuccess() && $files->getValue();
        $titlesWait = $titles->isSuccess() && $titles->getValue();
        $this->wait = $failed || $filesWait || $titlesWait ? self::TICK_SECONDS : self::SETTLED_SECONDS;

        $started = $filesWait && $this->start(
            RebuildFileAddedDatesSystemTask::class,
            [],
            'The files of each media server that was turned on or off, which a stopped run or an update left waiting.',
        );
        $started = ($titlesWait && $this->start(
            RebuildTitleMetadataSystemTask::class,
            [RebuildTitleMetadataSystemTask::OWED_ONLY => true],
            'The titles of each connection that was turned on or off, which a stopped run or an update left waiting.',
        )) || $started;

        return $started ? Result::success() : Result::noOp();
    }

    /** Nothing is held between passes. */
    #[Override]
    public function shutdown(): void {}

    /**
     * Starts a run of the task unless one waits or runs, or one ended within {@see REST_SECONDS}. A
     * run started before the startup wait ends waits on its row for the rest of it.
     *
     * @param class-string $task
     * @param array<string, mixed> $options
     */
    private function start(string $task, array $options, string $summary): bool
    {
        $taskKey = $this->taskRegistry->keyFor($task);
        $active = $this->jobs->countActiveByTaskKey($taskKey)->log($this->handler, __METHOD__);
        if ($active->isFailure() || $active->getValue() > 0) {
            return false;
        }
        $recent = $this->jobs->countFinishedWithinSeconds($taskKey, self::REST_SECONDS)->log($this->handler, __METHOD__);
        if ($recent->isFailure() || $recent->getValue() > 0) {
            return false;
        }

        $input = [
            'task_key'       => $taskKey,
            'target_paths'   => [],
            'trigger_source' => 'auto',
            ...($options === [] ? [] : ['options' => $options]),
            'target_summary' => $summary,
        ];
        $startupLeft = SettingsRegistry::TASK_AFTER_STARTUP_DELAY_SECONDS - (int) floor($this->clock->now() - $this->startedAt);
        $launched = $startupLeft > 0
            ? $this->taskHandler->launchDelayed($input, $startupLeft)
            : $this->taskHandler->launch($input);

        return $launched->log($this->handler, __METHOD__)->isSuccess();
    }
}
