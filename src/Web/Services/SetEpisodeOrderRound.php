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
     * The sentence that names the server and why it could not be read, once a read got no answer or
     * the connection monitor holds it unavailable, '' while it answers. Each series after that is
     * given this sentence and the server is asked nothing more.
     */
    public string $notRead = '';

    /**
     * @param int $rowId The connection's row id, which the kept reads are kept under.
     * @param int $now When the request reads Plex, as a Unix time.
     */
    public function __construct(
        public readonly int $rowId,
        public readonly int $now,
    ) {}
}
