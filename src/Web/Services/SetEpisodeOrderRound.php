<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Core\Models\Result;
use App\MediaServer\WatchHistory\WatchAccounts;

/**
 * What one request of the Set Episode Order in Plex dialog asks Plex once for all the series it
 * reads: the server's own id and its accounts, each asked only when a series needs it.
 */
final class SetEpisodeOrderRound
{
    /** The server's own id once it was asked, '' when it did not answer. */
    public ?string $serverId = null;

    /** @var Result<WatchAccounts>|null the server's accounts once they were asked for */
    public ?Result $accounts = null;

    /**
     * @param int $rowId The connection's row id, which the kept reads are kept under.
     * @param int $now When the request reads Plex, as a Unix time.
     */
    public function __construct(
        public readonly int $rowId,
        public readonly int $now,
    ) {}
}
