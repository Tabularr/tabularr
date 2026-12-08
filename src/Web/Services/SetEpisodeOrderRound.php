<?php

declare(strict_types=1);

namespace App\Web\Services;

/**
 * What one request of the Set Episode Order in Media Servers dialog asks Plex once for all the series it
 * reads: the server's own id, asked only when a series needs it.
 */
final class SetEpisodeOrderRound
{
    /** The server's own id once it was asked, '' when it did not answer. */
    public ?string $serverId = null;

    /**
     * @param int $rowId The connection's row id, which the kept reads are kept under.
     * @param int $now When the request reads Plex, as a Unix time.
     */
    public function __construct(
        public readonly int $rowId,
        public readonly int $now,
    ) {}
}
