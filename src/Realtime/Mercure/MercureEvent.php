<?php

declare(strict_types=1);

namespace App\Realtime\Mercure;

/**
 * Contract for a typed Mercure event payload.
 *
 * Every event knows its event_type string and serializes to the array shape that
 * {@see MercurePublisher} sends on the wire.
 */
interface MercureEvent
{
    /**
     * The SSE event-type name, such as 'task.progress'.
     */
    public function eventType(): string;

    /**
     * The full payload array ready for JSON encoding.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array;
}
