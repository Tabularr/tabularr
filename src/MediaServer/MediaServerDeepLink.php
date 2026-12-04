<?php

declare(strict_types=1);

namespace App\MediaServer;

use App\Connections\Registry\ConnectionPort;

/** Builds an item's path below a media server's web URL. */
interface MediaServerDeepLink extends ConnectionPort
{
    /**
     * The item path, or an empty string when no link can be built.
     * @param array<string, mixed> $properties The connection's decoded properties_json map.
     */
    public function itemPath(string $type, string $remoteId, array $properties): string;
}
