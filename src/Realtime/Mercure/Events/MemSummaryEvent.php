<?php

declare(strict_types=1);

namespace App\Realtime\Mercure\Events;

use App\Realtime\Mercure\MercureEvent;
use App\Realtime\Mercure\MercureEvents;

/**
 * Worker memory summary, published when RSS changes by 1 MB or more between requests.
 *
 * Published to /mem. It is the only event with no `version` field.
 */
final readonly class MemSummaryEvent implements MercureEvent
{
    private function __construct(
        private string $currentMb,
    ) {}

    /**
     * @param string $currentMb Formatted memory string, such as "645 MB" or "1.9 GB".
     */
    public static function make(string $currentMb): self
    {
        return new self($currentMb);
    }

    public function eventType(): string
    {
        return MercureEvents::MEM_SUMMARY;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'event_type' => MercureEvents::MEM_SUMMARY,
            'current_mb' => $this->currentMb,
        ];
    }
}
