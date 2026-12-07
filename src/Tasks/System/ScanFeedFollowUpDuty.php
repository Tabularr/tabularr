<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Config\SettingsRegistry;
use App\Core\Background\BackgroundDuty;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\ListWords;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\Library\RecentChanges\RecentChangesSync;
use App\MediaServer\MediaServerService;
use App\MediaServer\Repositories\MediaServerOwedReadRepository;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJobRepository;
use Override;

/**
 * Runs Get Recent Changes from Managers and Servers about a minute and about five minutes after a
 * scan that left files waiting for a media server whose change feed Tabularr reads, see
 * {@see SettingsRegistry::SCAN_FEED_FOLLOW_UP_DELAYS_SECONDS}.
 *
 * A scan reads a server's feed before it reads the server, and a file whose title the feed did not
 * name waits for the feed to name it, because the server has not scanned it yet. Sonarr's trigger
 * starts the server's scan at about the moment Tabularr's starts, so the server often lists the
 * file a minute later, and these runs read it then rather than at the next scan or at the task's
 * next scheduled run. They are runs of the task itself, through its own code and cursor, so they
 * read the feeds and the titles the feeds name and no whole library. Only a file that waits on the
 * server's next library scan counts, because a file that waits on the clock is read again by its
 * own owed reads a minute, five minutes, and fifteen minutes after the scan, see
 * {@see SettingsRegistry::MEDIASERVER_OWED_READ_DELAYS_SECONDS}.
 *
 * The duty keeps nothing between ticks. It reads the scan that finished last and decides from the
 * job rows and the waiting rows, so a restart of the background runner loses no run and adds none.
 * A run is skipped when nothing waits any more, when a scan or the task is queued or at work,
 * because that work reads the feeds itself, when a run of the task was queued at or after the run's
 * time, and when the run's time passed more than
 * {@see SettingsRegistry::SCAN_FEED_FOLLOW_UP_WINDOW_SECONDS} ago, so a scan never has more than
 * two runs and no run starts late. A newer scan replaces the older one's runs with its own.
 */
final class ScanFeedFollowUpDuty implements BackgroundDuty
{
    private const int TICK_SECONDS = 15;

    private ?float $lastTick = null;

    /**
     * @param ?\Closure(): int $wallClock this machine's time as a Unix epoch, which a test sets
     */
    public function __construct(
        private readonly TaskJobRepository $jobs,
        private readonly MediaServerOwedReadRepository $owedReads,
        private readonly RecentChangesSync $feeds,
        private readonly TaskHandler $taskHandler,
        private readonly TaskRegistry $taskRegistry,
        private readonly MonotonicClock $clock,
        private readonly ResultHandler $handler,
        private readonly ?\Closure $wallClock = null,
    ) {}

    #[Override]
    public function name(): string
    {
        return 'scan-feed-follow-up';
    }

    #[Override]
    public function secondsUntilNextTick(): int
    {
        return $this->lastTick === null ? 0
            : max(0, (int) ceil(self::TICK_SECONDS - ($this->clock->now() - $this->lastTick)));
    }

    /** @return Result<null> */
    #[Override]
    public function tick(): Result
    {
        if ($this->secondsUntilNextTick() > 0) {
            return Result::noOp();
        }
        $this->lastTick = $this->clock->now();

        $scan = $this->jobs->latestFinishedScan()->log($this->handler, __METHOD__);
        if ($scan->isFailure() || $scan->getValue() === []) {
            return Result::noOp();
        }
        $found = $scan->getValue();
        $finishedAt = DbClock::parse($found['finished_at']);
        if ($finishedAt === null) {
            return Result::noOp();
        }
        $now = $this->wallClock === null ? time() : ($this->wallClock)();

        foreach (SettingsRegistry::SCAN_FEED_FOLLOW_UP_DELAYS_SECONDS as $delay) {
            $due = $finishedAt + $delay;
            if ($now >= $due && $now < $due + SettingsRegistry::SCAN_FEED_FOLLOW_UP_WINDOW_SECONDS) {
                return $this->runAt($due, $delay, $found['id'], $found['task_key']);
            }
        }

        return Result::noOp();
    }

    /** Nothing is held between passes. */
    #[Override]
    public function shutdown(): void {}

    /**
     * Launches the run whose time is `$due`, unless a run of the task was queued at or after it,
     * a scan or the task is queued or at work, or nothing waits.
     *
     * @return Result<null>
     */
    private function runAt(int $due, int $delay, int $scanJobId, string $scanTaskKey): Result
    {
        $taskKey = $this->taskRegistry->keyFor(RecentChangesSyncSystemTask::class);
        $queued = $this->jobs->countCreatedSince($taskKey, DbClock::fromTimestamp($due))->log($this->handler, __METHOD__);
        if ($queued->isFailure() || $queued->getValue() > 0) {
            return Result::noOp();
        }
        $busyKeys = [$taskKey, ...array_map(static fn(TaskDefinition $definition): string => $definition->getKey(), $this->taskRegistry->scanFamily())];
        foreach ($busyKeys as $key) {
            $active = $this->jobs->countActiveByTaskKey($key)->log($this->handler, __METHOD__);
            if ($active->isFailure() || $active->getValue() > 0) {
                return Result::noOp();
            }
        }

        [$servers, $files] = $this->waiting();
        if ($servers === [] || $files === 0) {
            return Result::noOp();
        }
        $summary = sprintf(
            'Runs %s after %s #%d, because %s %s for %s to list %s.',
            CountFormatter::withNoun(intdiv($delay, 60), 'minute', 'minutes'),
            $this->taskRegistry->labelFor($scanTaskKey),
            $scanJobId,
            CountFormatter::withNoun($files, 'file', 'files'),
            $files === 1 ? 'waits' : 'wait',
            ListWords::joined($servers),
            $files === 1 ? 'it' : 'them',
        );
        $launched = $this->taskHandler->launch([
            'task_key'       => $taskKey,
            'trigger_source' => 'auto',
            'target_summary' => $summary,
        ])->log($this->handler, __METHOD__);

        return $launched->isFailure() ? Result::noOp() : Result::success();
    }

    /**
     * The names of the media servers whose change feed Tabularr reads that files wait for, in
     * alphabetical order, and how many files wait for any of them, each file counted once
     * however many servers it waits for. A file waits when it waits on the server's next
     * library scan and the server does not list it yet.
     *
     * @return array{list<string>, int}
     */
    private function waiting(): array
    {
        $names = [];
        foreach ($this->feeds->feedConnections() as $connection) {
            if (MediaServerService::tryFrom(strtolower($connection->type)) !== null) {
                $names[$connection->id] = $connection->name;
            }
        }
        if ($names === []) {
            return [[], 0];
        }
        $ids = $this->owedReads->connectionIds(array_map(strval(...), array_keys($names)))->log($this->handler, __METHOD__);
        if ($ids->isFailure() || $ids->getValue() === []) {
            return [[], 0];
        }
        $counts = $this->owedReads->unansweredLibraryWaits(array_values($ids->getValue()))->log($this->handler, __METHOD__);
        if ($counts->isFailure()) {
            return [[], 0];
        }
        $servers = [];
        foreach ($ids->getValue() as $key => $id) {
            $name = $names[$key] ?? '';
            if (($counts->getValue()[$id] ?? 0) > 0 && $name !== '') {
                $servers[$name] = true;
            }
        }
        if ($servers === []) {
            return [[], 0];
        }
        $files = $this->owedReads->unansweredLibraryWaitFiles(array_values($ids->getValue()))->log($this->handler, __METHOD__);
        if ($files->isFailure()) {
            return [[], 0];
        }
        $servers = array_map(strval(...), array_keys($servers));
        sort($servers);

        return [$servers, $files->getValue()];
    }
}
