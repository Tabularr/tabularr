<?php

declare(strict_types=1);

namespace App\Realtime\Mercure\Events;

use App\Realtime\Mercure\MercureEvent;
use App\Realtime\Mercure\MercureEvents;

/**
 * Whether a running run's worker is still working, which the background runner reads from
 * the worker's process and from when the run last logged a line or wrote its row.
 *
 * It is its own event type rather than a {@see TaskProgressEvent}, because it says nothing
 * about the run's progress, so a page that follows progress never mistakes it for a new line
 * or a new percent. `worker` is `working`, `silent` when the run has written nothing for
 * longer than a working run stays quiet, `stopped` when its worker process is stopped, as by
 * SIGSTOP, or `gone` when its worker process no longer runs.
 * `quiet_seconds` is how long ago the run last wrote anything.
 */
final readonly class TaskWorkerEvent implements MercureEvent
{
    private const int VERSION = 1;

    private function __construct(
        private int $jobId,
        private string $worker,
        private int $quietSeconds,
    ) {}

    public static function make(int $jobId, string $worker, int $quietSeconds): self
    {
        return new self($jobId, $worker, max(0, $quietSeconds));
    }

    public function eventType(): string
    {
        return MercureEvents::TASK_WORKER;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'version'       => self::VERSION,
            'event_type'    => MercureEvents::TASK_WORKER,
            'task_job_id'   => $this->jobId,
            'worker'        => $this->worker,
            'quiet_seconds' => $this->quietSeconds,
            'timestamp'     => date(DATE_ATOM),
        ];
    }
}
