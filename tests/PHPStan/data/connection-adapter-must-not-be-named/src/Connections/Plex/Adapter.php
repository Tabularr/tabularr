<?php

declare(strict_types=1);

// Not flagged: an adapter's own namespace is exempt, and the layer rule keeps adapters apart.

namespace App\Connections\Plex;

use App\Connections\Plex\Clients\PlexApiClient;

final class Adapter
{
    public function __construct(private readonly PlexApiClient $client) {}
}
