<?php

declare(strict_types=1);

namespace App\Realtime\Mercure\Events;

use App\Realtime\Mercure\MercureEvent;
use App\Realtime\Mercure\MercureEvents;

/**
 * Published after an update-library-statistics task finishes, so a browser subscribed to
 * /library/stats reloads the library-stats-panel.
 */
final readonly class LibraryStatsReadyEvent implements MercureEvent
{
    private function __construct(
        private ?int $libraryId,
    ) {}

    public static function forLibrary(?int $libraryId): self
    {
        return new self($libraryId);
    }

    public function eventType(): string
    {
        return MercureEvents::LIBRARY_STATS_READY;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'version'    => 1,
            'event_type' => MercureEvents::LIBRARY_STATS_READY,
            'library_id' => $this->libraryId,
        ];
    }
}
