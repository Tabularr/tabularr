<?php

declare(strict_types=1);

namespace App\Core\Events;

use App\Core\Models\Result;

/**
 * Tells whoever watches the events page that a flush stored new events.
 *
 * It is a port, declared here and implemented in `App\Realtime\Mercure`, so
 * {@see EventFlusher} can announce a flush without `App\Core` depending on the real-time
 * domain. Core states what happened and Realtime decides how to push it.
 */
interface FlushedEventsAnnouncer
{
    /**
     * Announces the entries one flush stored, oldest first.
     *
     * @param list<EventEntry> $entries
     * @return Result<null>
     */
    public function announceFlushed(array $entries): Result;
}
