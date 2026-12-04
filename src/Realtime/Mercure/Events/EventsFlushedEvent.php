<?php

declare(strict_types=1);

namespace App\Realtime\Mercure\Events;

use App\Core\Events\EventEntry;
use App\Realtime\Mercure\MercureEvent;
use App\Realtime\Mercure\MercureEvents;

/**
 * Batched event rows published after a successful flush.
 *
 * @phpstan-type EventRow array{
 *     id: int|null,
 *     created_at: string,
 *     last_at: string,
 *     level: string,
 *     type: string,
 *     message: string,
 *     origin: string|null,
 *     source_tag: string,
 *     pid: int,
 *     job_id: int|null,
 *     repeat_count: int
 * }
 */
final readonly class EventsFlushedEvent implements MercureEvent
{
    /**
     * @param list<EventRow> $rows
     */
    private function __construct(
        private array $rows,
    ) {}

    /**
     * @param list<EventEntry> $entries
     */
    public static function make(array $entries): self
    {
        $rows = [];
        foreach ($entries as $entry) {
            $rows[] = [
                'id' => $entry->id,
                'created_at' => $entry->createdAt,
                'last_at' => $entry->lastAt,
                'level' => $entry->level,
                'type' => $entry->type,
                'message' => $entry->message,
                'origin' => $entry->origin,
                'source_tag' => $entry->sourceTag,
                'pid' => $entry->pid,
                'job_id' => $entry->jobId,
                'repeat_count' => $entry->repeatCount,
            ];
        }

        return new self($rows);
    }

    public function eventType(): string
    {
        return MercureEvents::EVENTS_FLUSHED;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'version' => 1,
            'event_type' => MercureEvents::EVENTS_FLUSHED,
            'rows' => $this->rows,
        ];
    }
}
