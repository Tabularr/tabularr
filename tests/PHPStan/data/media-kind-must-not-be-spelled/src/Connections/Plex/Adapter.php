<?php

declare(strict_types=1);

// Not flagged: App\Connections\Plex is an adapter, which keeps its remote's words.

namespace App\Connections\Plex\Clients;

final class Adapter
{
    public function isMovieSection(string $type): bool
    {
        return $type === 'movie';
    }
}
