<?php

declare(strict_types=1);

namespace App\Realtime\Mercure\Events;

use App\Realtime\Mercure\MercureEvent;
use App\Realtime\Mercure\MercureEvents;

/**
 * One season or title of a run that reports by one changed its state or its counts, as when its
 * first file starts or its last file ends. The task monitor pulls its page again, so a title of
 * twenty files is two updates rather than twenty.
 *
 * Idempotent, because it carries the unit row's id and state alone, and the pull reads the row.
 *
 * Published to /tasks/{jobId}/files.
 */
final readonly class TaskUnitUpdatedEvent implements MercureEvent
{
    private const int VERSION = 1;

    private function __construct(
        private int    $jobId,
        private int    $unitId,
        private string $state,
    ) {}

    public static function make(int $jobId, int $unitId, string $state): self
    {
        return new self($jobId, $unitId, $state);
    }

    public function eventType(): string
    {
        return MercureEvents::TASK_UNIT_UPDATED;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'version'     => self::VERSION,
            'event_type'  => MercureEvents::TASK_UNIT_UPDATED,
            'task_job_id' => $this->jobId,
            'unit_id'     => $this->unitId,
            'state'       => $this->state,
            'timestamp'   => date(DATE_ATOM),
        ];
    }
}
