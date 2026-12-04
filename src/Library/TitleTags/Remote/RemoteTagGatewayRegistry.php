<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Remote;

use App\Connections\Registry\ConnectionPortRegistry;

/**
 * The remote tag gateway of each connection type, collected from the connection modules.
 *
 * A type with no gateway has no remote tag surface, and the caller reports that rather than
 * guessing at one.
 *
 * @extends ConnectionPortRegistry<RemoteTagGateway>
 */
final class RemoteTagGatewayRegistry extends ConnectionPortRegistry
{
    public function forProvider(string $provider): ?RemoteTagGateway
    {
        return $this->forType($provider);
    }
}
