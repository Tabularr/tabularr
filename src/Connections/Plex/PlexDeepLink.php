<?php

declare(strict_types=1);

namespace App\Connections\Plex;

use App\Connections\Registry\ConnectionProperty;
use App\Connections\Registry\ConnectionTypeDescriptor;
use App\Core\Utils\Cast;
use App\MediaServer\MediaServerDeepLink;

/**
 * Plex addresses an item by its server's machine identifier and a metadata key.
 * The connection's discovered machine identifier is required. A wrong server returns 404.
 */
final class PlexDeepLink implements MediaServerDeepLink
{
    public function types(): array
    {
        return array_map(
            static fn(ConnectionTypeDescriptor $descriptor): string => $descriptor->type,
            PlexModule::descriptors(),
        );
    }

    public function itemPath(string $type, string $remoteId, array $properties): string
    {
        $machineIdentifier = Cast::toString($properties[ConnectionProperty::PlexMachineIdentifier->value] ?? '');
        if ($machineIdentifier === '') {
            return '';
        }

        return '/web/index.html#!/server/'
            . rawurlencode($machineIdentifier)
            . '/details?key='
            . rawurlencode('/library/metadata/' . $remoteId);
    }
}
