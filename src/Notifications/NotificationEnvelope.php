<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Core\AppVersion;
use App\Core\Utils\NameMark;

/**
 * The JSON body every target receives: the event's id, type and sentence around its `data`.
 * `NotificationEnvelope` in `api/openapi.yaml` describes the same shape.
 *
 * Every sentence Tabularr wrote in it is plain words, because a target draws it as it is: a name
 * Tabularr stores in its {@see NameMark}, as a run's closing sentence or a health issue's message
 * holds one, loses the mark, here for the event's message and in the v1 resources for `data`.
 * A path, a file name, a folder name, or a title in `data` stays as it is stored, U+2061 and
 * U+2062 included, so a script that sends it back to the API names the same file.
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
            'message'    => NameMark::plain($event->message),
            'app'        => ['name' => AppVersion::NAME, 'version' => AppVersion::full()],
            'data'       => (object) $data,
        ];
    }
}
