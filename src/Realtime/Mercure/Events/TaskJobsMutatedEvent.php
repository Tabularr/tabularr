<?php

declare(strict_types=1);

namespace App\Realtime\Mercure\Events;

use App\Realtime\Mercure\MercureEvent;
use App\Realtime\Mercure\MercureEvents;

/**
 * The task job list changed out of band, through a bulk status set, a bulk delete of history
 * rows or a change of the reviewed mark.
 *
 * A broadcast about the list rather than progress for one job, so it is its own event type
 * rather than a {@see TaskProgressEvent} with a sentinel job id. Every dashboard consumer
 * keys off a real task_job_id, so a job-progress event announcing job 0 is dropped by all of
 * them and only the acting tab, which refreshes itself directly, updates.
 *
 * It is a refresh signal that carries how many runs changed rather than their ids, because an
 * action on every run a filter matches can change tens of thousands. Every consumer refetches
 * the list. `status` is present only for {@see TaskJobsMutation::StatusSet}, because a
 * deletion has no resulting status, and `reviewed` only for {@see TaskJobsMutation::Reviewed}.
 */
final readonly class TaskJobsMutatedEvent implements MercureEvent
{
    private const int VERSION = 2;

    private function __construct(
        private TaskJobsMutation $action,
        private int              $jobCount,
        private ?string          $status,
        private ?bool            $reviewed = null,
    ) {}

    /** `$jobCount` runs were set to `$status`. */
    public static function statusSet(int $jobCount, string $status): self
    {
        return new self(TaskJobsMutation::StatusSet, $jobCount, $status);
    }

    /** `$jobCount` runs were deleted. */
    public static function deleted(int $jobCount): self
    {
        return new self(TaskJobsMutation::Deleted, $jobCount, null);
    }

    /** `$jobCount` runs were marked reviewed, or had the mark cleared. */
    public static function reviewed(int $jobCount, bool $reviewed): self
    {
        return new self(TaskJobsMutation::Reviewed, $jobCount, null, $reviewed);
    }

    public function eventType(): string
    {
        return MercureEvents::TASK_JOBS_MUTATED;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $base = [
            'version'    => self::VERSION,
            'event_type' => MercureEvents::TASK_JOBS_MUTATED,
            'action'     => $this->action->value,
            'job_count'  => $this->jobCount,
            'timestamp'  => date(DATE_ATOM),
        ];
        if ($this->status !== null) {
            $base['status'] = $this->status;
        }
        if ($this->reviewed !== null) {
            $base['reviewed'] = $this->reviewed;
        }

        return $base;
    }
}
