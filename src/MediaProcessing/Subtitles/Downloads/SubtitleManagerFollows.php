<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Downloads;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionPort;
use App\Core\Models\Result;

/**
 * Reads which media managers a subtitle manager follows from its own settings, and names the
 * media manager connection of Tabularr that is the same service.
 *
 * Bazarr follows one Sonarr and one Radarr, and holds the address and the key of each. The
 * adapter compares those with the connections it is handed and answers only the connection
 * keys, so no key it read leaves the adapter.
 */
interface SubtitleManagerFollows extends ConnectionPort
{
    /**
     * @param list<Connection> $mediaManagers the media manager connections Tabularr holds
     * @return Result<array<string, string>> the key of the connection that is the same service,
     *         keyed by the library kind's value, such as `series`, leaving out a kind whose
     *         service no connection is
     */
    public function followed(Connection $connection, array $mediaManagers): Result;
}
