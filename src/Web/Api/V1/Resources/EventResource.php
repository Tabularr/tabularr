<?php

declare(strict_types=1);

namespace App\Web\Api\V1\Resources;

use App\Core\Events\EventEntry;
use App\Core\Utils\NameMark;
use App\Web\Api\V1\Http\Timestamp;

/**
 * The v1 JSON shape of an event, `Event` in `api/openapi.yaml`.
 *
 * An event that repeated is one row, with `repeatCount` occurrences between `createdAt` and
 * `lastAt`.
 */
final class EventResource
{
    /** @return array<string, mixed> */
    public static function toArray(EventEntry $event): array
    {
        return [
            'id'          => $event->id,
            'type'        => $event->type,
            'domain'      => $event->eventType()?->domain()->value,
            'level'       => $event->level,
            'message'     => NameMark::plain($event->message),
            'jobId'       => $event->jobId,
            'repeatCount' => $event->repeatCount,
            'createdAt'   => Timestamp::fromDb($event->createdAt),
            'lastAt'      => Timestamp::fromDb($event->lastAt),
        ];
    }
}
