<?php

declare(strict_types=1);

namespace Tests\Support\Connections;

use App\Core\Utils\Cast;
use App\MediaServer\MediaServerDeepLink;

/** Builds a fake server path from an item id and a decoded connection property. */
final class FakeMediaServerDeepLink implements MediaServerDeepLink
{
    public function types(): array
    {
        return ['fakeserver'];
    }

    public function itemPath(string $type, string $remoteId, array $properties): string
    {
        return '/items/' . rawurlencode($remoteId)
            . '?server=' . rawurlencode(Cast::toString($properties['server.handle'] ?? ''));
    }
}
