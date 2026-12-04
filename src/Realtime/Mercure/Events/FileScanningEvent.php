<?php

declare(strict_types=1);

namespace App\Realtime\Mercure\Events;

use App\Realtime\Mercure\MercureEvent;
use App\Realtime\Mercure\MercureEvents;

/**
 * Scanner: work has started for a specific file.
 *
 * Published to the media-rows topic.
 */
final readonly class FileScanningEvent implements MercureEvent
{
    private const int VERSION = 1;

    private function __construct(
        private int    $mediaFileId,
        private string $scanJobId,
    ) {}

    public static function make(int $mediaFileId, string $scanJobId): self
    {
        return new self($mediaFileId, $scanJobId);
    }

    public function eventType(): string
    {
        return MercureEvents::FILE_SCANNING;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'version'       => self::VERSION,
            'event_type'    => MercureEvents::FILE_SCANNING,
            'media_file_id' => $this->mediaFileId,
            'task_job_id'   => $this->scanJobId,
            'timestamp'     => date(DATE_ATOM),
        ];
    }
}
