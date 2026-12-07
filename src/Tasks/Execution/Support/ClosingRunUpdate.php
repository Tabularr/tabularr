<?php

declare(strict_types=1);

namespace App\Tasks\Execution\Support;

use App\Core\Utils\ResultHandler;
use App\Realtime\Mercure\Events\TaskProgressEvent;
use App\Realtime\Mercure\MercurePublisher;
use App\Tasks\Execution\Models\JobLifecycle;
use App\Tasks\Jobs\TaskJobRepository;

/**
 * Publishes the last progress update of a run that something other than its worker ended, with
 * the state its row ended in, as the worker would have published it.
 *
 * An open Task Dashboard moves a run's card from Active Now to History only on a progress update
 * with a terminal status, so a run whose row alone was ended keeps its card in Active Now until
 * the page is loaded again. The reaper that ends a run whose worker is gone calls it when it ends
 * the run, and the background runner calls it for a run it was watching that has ended since,
 * which also covers a reaper whose update the hub did not take. A run can therefore get its
 * final update twice, which changes nothing on the card, and the desktop notice announces a job
 * only once. A run whose row is not terminal gets nothing.
 *
 * It is a class rather than a final one, because the tests of the reaper's repository stand
 * it in.
 */
class ClosingRunUpdate
{
    public function __construct(
        private readonly TaskJobRepository $jobs,
        private readonly MercurePublisher $publisher,
        private readonly ResultHandler $handler,
    ) {}

    /** Publishes the final state of run `$jobId` on its own topic and the topic every page reads. */
    public function publish(int $jobId): void
    {
        $job = $this->jobs->getById($jobId)->log($this->handler, __METHOD__);
        if ($job->isFailure()) {
            return;
        }
        $run = $job->getValue();
        if (JobLifecycle::tryFrom($run->status)?->isTerminal() !== true) {
            return;
        }
        // A canceled run says how far it got, as the cancel's own update does, because its reason
        // names the worker process and is for the log. Any other ending says why it ended.
        $message = $run->status === 'canceled'
            ? $run->latestLogLine ?? ''
            : $run->errorMessage ?? $run->latestLogLine ?? '';
        // The run's outcome is gone with its worker, so only a run a person started raises a
        // desktop notification.
        $event = TaskProgressEvent::make($run->id, $run->status, $run->percent, $message, null, $run->taskKey, DesktopNotice::extra($run->origin, null));
        $this->publisher->publishTaskEvent($run->id, $event)
            ->log($this->handler, __METHOD__);
    }
}
