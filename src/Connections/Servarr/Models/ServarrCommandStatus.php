<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Models;

/**
 * The state of a Sonarr or Radarr command, as `GET /command/{id}` reports it in `status`.
 *
 * Queued and Started are the two states a command is still running in. Completed is the one
 * successful end, and every other state is an end that is not a success.
 */
enum ServarrCommandStatus: string
{
    case Queued = 'queued';
    case Started = 'started';
    case Completed = 'completed';
    case Failed = 'failed';
    case Aborted = 'aborted';
    case Canceled = 'cancelled';
    case Orphaned = 'orphaned';

    /** Whether the command has stopped running, successfully or not. */
    public function isFinished(): bool
    {
        return $this !== self::Queued && $this !== self::Started;
    }
}
