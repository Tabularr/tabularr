<?php

declare(strict_types=1);

namespace App\Realtime\Mercure;

use App\Core\Events\FlushedEventsAnnouncer;
use App\Core\Models\Result;
use App\Realtime\Mercure\Events\EventsFlushedEvent;

/**
 * Publishes the newest rows of a flush on the events topic.
 *
 * Only {@see ROW_CAP} rows go through the hub. A flush can carry a thousand entries after a
 * burst, and the live events panel shows a handful, so pushing the whole burst into every
 * open browser would render twenty of them at the cost of all of them.
 */
final class MercureFlushedEventsAnnouncer implements FlushedEventsAnnouncer
{
    private const int ROW_CAP = 20;

    public function __construct(
        private readonly MercurePublisher $publisher,
    ) {}

    public function announceFlushed(array $entries): Result
    {
        return $this->publisher->publishEvent(
            MercureTopics::events(),
            EventsFlushedEvent::make(array_slice($entries, -self::ROW_CAP)),
        );
    }
}
