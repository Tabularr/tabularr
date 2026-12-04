<?php

declare(strict_types=1);

namespace App\Connections\Jellyfin;

use App\Connections\Registry\ConnectionProperty;
use App\Connections\Registry\ConnectionTypeDescriptor;
use App\Core\Utils\Cast;
use App\MediaServer\MediaServerDeepLink;

/**
 * Jellyfin uses #/details?id= from 10.8. Emby uses #!/item?id= in its web client.
 * Both take serverId from the connection's discovered MediaServerId, the server's own Id.
 * Emby's client needs that handle. A missing property still emits a link without serverId.
 */
final class JellyfinFamilyDeepLink implements MediaServerDeepLink
{
    public function types(): array
    {
        return array_map(
            static fn(ConnectionTypeDescriptor $descriptor): string => $descriptor->type,
            JellyfinModule::descriptors(),
        );
    }

    public function itemPath(string $type, string $remoteId, array $properties): string
    {
        $route = match ($type) {
            'jellyfin' => '/web/index.html#/details?id=',
            'emby' => '/web/index.html#!/item?id=',
            default => '',
        };
        if ($route === '') {
            return '';
        }

        $serverId = Cast::toString($properties[ConnectionProperty::MediaServerId->value] ?? '');
        $serverIdParam = $serverId === '' ? '' : '&serverId=' . rawurlencode($serverId);

        return $route . rawurlencode($remoteId) . $serverIdParam;
    }
}
