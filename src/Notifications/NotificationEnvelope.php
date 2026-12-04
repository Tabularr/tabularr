<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Core\AppVersion;

/**
 * The JSON body every target receives: the event's id, type and sentence around its `data`.
 * `NotificationEnvelope` in `api/openapi.yaml` describes the same shape.
 *
 * `apiVersion` is `v1`, because the payloads are the v1 resource shapes and change only as v1
 * does. Fields follow the API's conventions: camelCase, RFC 3339 in UTC, and
 * `null` for an absent value.
 */
final class NotificationEnvelope
{
    public const string API_VERSION = 'v1';

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public static function toArray(NotificationEvent $event, array $data): array
    {
        return [
            'id'         => $event->id,
            'type'       => $event->type->value,
            'apiVersion' => self::API_VERSION,
            'occurredAt' => $event->occurredAt,
            'message'    => $event->message,
            'app'        => ['name' => AppVersion::NAME, 'version' => AppVersion::full()],
            'data'       => (object) $data,
        ];
    }
}
