<?php

declare(strict_types=1);

namespace App\Tasks\Scripts;

use App\Core\Utils\ResultHandler;
use App\Realtime\Mercure\Events\ScriptTasksUpdatedEvent;
use App\Realtime\Mercure\MercurePublisher;
use App\Realtime\Mercure\MercureTopics;

/**
 * Tells an open Settings → Script Tasks page that a `script_tasks` row moved, so it reads its
 * list again.
 *
 * Each writer of `script_tasks` calls it after a write that moved a row, in whichever process
 * wrote it: {@see ScriptTaskSwitch} for the page and the runner's watch, {@see ScriptTaskProbeRun}
 * for a check, and {@see ScriptTaskLoader} for a file a task worker found changed. The
 * repository does not, because `MercurePublisher` needs the task registry, which reads the
 * repository. A failed publish is logged and never fails the write.
 */
class ScriptTaskChangeNotifier
{
    public function __construct(
        private readonly MercurePublisher $publisher,
        private readonly ResultHandler $resultHandler,
    ) {}

    public function changed(): void
    {
        $this->publisher->publishEvent(MercureTopics::scriptTasks(), new ScriptTasksUpdatedEvent())
            ->log($this->resultHandler, __METHOD__);
    }
}
