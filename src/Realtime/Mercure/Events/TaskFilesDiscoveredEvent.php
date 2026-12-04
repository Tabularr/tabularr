<?php

declare(strict_types=1);

namespace App\Realtime\Mercure\Events;

use App\Realtime\Mercure\MercureEvent;
use App\Realtime\Mercure\MercureEvents;

/**
 * Batch discovery event: the worker has discovered a set of files and seeded their job_files
 * rows. Carries the media_file_id list so the client can fetch row partials for any ids not
 * already in the table.
 *
 * An accelerator, safe to miss, because the authoritative GET /files on open and on
 * reconnect returns the complete state.
 *
 * Published to /tasks/{jobId}/files.
 */
final readonly class TaskFilesDiscoveredEvent implements MercureEvent
{
    private const int VERSION = 1;

    /** @param int[] $mediaFileIds */
    private function __construct(
        private int   $jobId,
        private array $mediaFileIds,
    ) {}

    /**
     * @param int[] $mediaFileIds
     */
    public static function make(int $jobId, array $mediaFileIds): self
    {
        return new self($jobId, array_values($mediaFileIds));
    }

    public function eventType(): string
    {
        return MercureEvents::TASK_FILES_DISCOVERED;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'version'        => self::VERSION,
            'event_type'     => MercureEvents::TASK_FILES_DISCOVERED,
            'task_job_id'    => $this->jobId,
            'media_file_ids' => $this->mediaFileIds,
            'timestamp'      => date(DATE_ATOM),
        ];
    }
}
