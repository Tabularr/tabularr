<?php

declare(strict_types=1);

// Flagged: each adapter class is reported once, at its first name in the file.

namespace App\Domain;

use App\Connections\Registry\ConnectionRole;
use App\Connections\Servarr\Updates\ServarrProcessor;
use App\Connections\Servarr\{Models\ServarrContext, Models\ServarrTitleRef};

/** Not flagged: {@see \App\Connections\Servarr\Updates\ServarrCommandProcessor} is a comment. */
final class Caller extends \App\Connections\Plex\Support\PlexBase implements \App\Connections\Jellyfin\Probes\JellyfinProbe
{
    public function __construct(private readonly ServarrProcessor $processor) {}

    public function call(ServarrContext $context): ?ServarrTitleRef
    {
        $role = ConnectionRole::MediaManager;
        $probe = new \App\Connections\Tdarr\TdarrQueueProbe();
        $again = new ServarrProcessor();

        return $context instanceof \App\Connections\Servarr\Models\ServarrContext ? null : null;
    }

    public function name(): string
    {
        return \App\Connections\Servarr\Clients\ServarrItemClient::class;
    }
}
