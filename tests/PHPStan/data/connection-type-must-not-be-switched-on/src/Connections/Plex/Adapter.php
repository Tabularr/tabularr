<?php

declare(strict_types=1);

// Not flagged: App\Connections\Plex is PlexModule's namespace, so it is an adapter.

namespace App\Connections\Plex\Clients;

final class Adapter
{
    public function isPlex(string $type): bool
    {
        return $type === 'plex';
    }
}
