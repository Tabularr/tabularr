<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionAnswerObserver;
use App\Core\Utils\ResultHandler;
use App\Library\RecentChanges\OwedRecentChangesReads;
use App\Library\RecentChanges\RecentChangesSync;
use App\Tasks\Execution\AfterStartupLauncher;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJobRepository;
use Override;

/**
 * Starts a run of Get Recent Changes from Managers and Servers for one connection when the
 * connection monitor sees it answer while it is owed a read, see {@see OwedRecentChangesReads}.
 *
 * A run or a scan that could not read a connection's changes owes it a read, because a change it
 * did not read may name a new folder that no scan reads until a read comes. The scheduled run
 * makes that read while the task's schedule is on, but with the schedule off nothing would, so the
 * monitor's own check starts it: the run reads that connection's changes and the titles they name,
 * and nothing of another connection. Nothing polls for it, because the monitor asks each
 * connection about every five minutes anyway.
 *
 * No run starts while a run of the task waits or works, because that run reads the connection
 * itself when it reads every connection, and the read owed is marked started, so the monitor's
 * next check starts no second run while this one waits. A run that could not read the connection
 * again owes it anew, and the next check that sees it answer starts another. A run started in the
 * first minutes after Tabularr started waits through {@see AfterStartupLauncher}.
 */
final class OwedRecentChangesReadLauncher implements ConnectionAnswerObserver
{
    public function __construct(
        private readonly OwedRecentChangesReads $owed,
        private readonly RecentChangesSync $sync,
        private readonly AfterStartupLauncher $launcher,
        private readonly TaskRegistry $taskRegistry,
        private readonly TaskJobRepository $jobs,
        private readonly ResultHandler $handler,
    ) {}

    #[Override]
    public function answered(Connection $connection): void
    {
        $feeds = array_map(static fn(Connection $feed): string => $feed->id, $this->sync->feedConnections());
        if (!in_array($connection->id, $feeds, true)) {
            return;
        }
        $taskKey = $this->taskRegistry->keyFor(RecentChangesSyncSystemTask::class);
        $active = $this->jobs->countActiveByTaskKey($taskKey)->log($this->handler, __METHOD__);
        if ($active->isFailure() || $active->getValue() > 0) {
            return;
        }
        $started = $this->owed->start($connection->id)->log($this->handler, __METHOD__);
        if ($started->isFailure() || !$started->getValue()) {
            return;
        }
        $launched = $this->launcher->launch([
            'task_key'       => $taskKey,
            'trigger_source' => 'auto',
            'target_summary' => sprintf('Reads the recent changes of %s, which answers again after a read of them failed.', $connection->name),
            'options'        => ['only_connection' => $connection->id],
        ])->log($this->handler, __METHOD__);
        if ($launched->isFailure()) {
            $this->owed->unstart($connection->id)->log($this->handler, __METHOD__);
        }
    }
}
