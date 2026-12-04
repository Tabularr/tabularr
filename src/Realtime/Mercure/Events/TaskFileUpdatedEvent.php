<?php

declare(strict_types=1);

namespace App\Realtime\Mercure\Events;

use App\Realtime\Mercure\MercureEvent;
use App\Realtime\Mercure\MercureEvents;

/**
 * Per-file row-level status update in the task monitor.
 *
 * Idempotent, because it is keyed on media_file_id and status alone. Applying the same event
 * twice is a no-op, since the row partial replaces #tmr-row-{mediaFileId} in place. It
 * carries no history id, which belongs in the log drawer.
 *
 * Published to /tasks/{jobId}/files.
 */
final readonly class TaskFileUpdatedEvent implements MercureEvent
{
    private const int VERSION = 2;

    private function __construct(
        private int    $jobId,
        private int    $mediaFileId,
        private string $status,
        private string $rowPath,
        private string $lane,
        private string $reason,
    ) {}

    public static function make(int $jobId, string $status, int $mediaFileId, string $lane = 'unchanged', string $reason = ''): self
    {
        $rowPath = '/partials/task-monitor/' . $jobId . '/row/' . $mediaFileId;
        return new self($jobId, $mediaFileId, $status, $rowPath, $lane, $reason);
    }

    public function eventType(): string
    {
        return MercureEvents::TASK_FILE_UPDATED;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'version'       => self::VERSION,
            'event_type'    => MercureEvents::TASK_FILE_UPDATED,
            'task_job_id'   => $this->jobId,
            'media_file_id' => $this->mediaFileId,
            'status'        => $this->status,
            'lane'          => $this->lane,
            'reason'        => $this->reason,
            'row_path'      => $this->rowPath,
            'timestamp'     => date(DATE_ATOM),
        ];
    }
}
