<?php

declare(strict_types=1);

namespace App\Connections\Plex\Clients;

/**
 * Why a request to Plex failed, for a caller that answers one kind of failure in its own way,
 * read through {@see \App\Core\Models\Result::getFailureReason()}.
 */
enum PlexRequestFailure
{
    /**
     * Plex answered nothing within the fetch time limit, which a batch of full details does
     * while Plex reads files it has not read before, so a smaller batch can still be answered.
     */
    case TimedOut;
}
