<?php

declare(strict_types=1);

namespace App\Web\Api\V1\Resources;

use App\Connections\Registry\ConnectionRole;
use App\Web\Api\V1\Http\Timestamp;
use App\Web\Api\V1\Queries\ConnectionRecord;

/**
 * The v1 JSON shape of a connection, `Connection` in `api/openapi.yaml`. It carries no
 * address, key or property, so nothing a connection authenticates with leaves the app.
 */
final class ConnectionResource
{
    /** Each role's value, in the snake case API.md "Names and values" gives enum values. */
    public const array ROLES = [
        'media_manager'     => ConnectionRole::MediaManager,
        'media_server'      => ConnectionRole::MediaServer,
        'processing'        => ConnectionRole::Processing,
        'metadata_provider' => ConnectionRole::MetadataProvider,
    ];

    /** @return array<string, mixed> */
    public static function toArray(ConnectionRecord $connection): array
    {
        $role = ConnectionRole::forType($connection->type);
        $roleValue = $role === null ? false : array_search($role, self::ROLES, true);

        return [
            'key'       => $connection->key,
            'name'      => $connection->name,
            'type'      => $connection->type,
            'role'      => $roleValue === false ? null : $roleValue,
            'enabled'   => $connection->enabled,
            'createdAt' => Timestamp::fromDb($connection->createdAt),
            'updatedAt' => Timestamp::fromDb($connection->updatedAt),
        ];
    }
}
