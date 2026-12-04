<?php

declare(strict_types=1);

namespace App\Notifications;

/**
 * What one flush's insert wrote and what the pending limits held back.
 *
 * `$droppedByTarget` counts the drafts each target's own limit dropped, keyed by target id
 * with the target's name beside the count. `$droppedOverall` counts those the limit across
 * every target dropped.
 */
final readonly class NotificationDeliveryWrite
{
    /** @param array<int, array{name: string, dropped: int}> $droppedByTarget */
    public function __construct(
        public int $written,
        public array $droppedByTarget,
        public int $droppedOverall,
    ) {}
}
