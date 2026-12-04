<?php

declare(strict_types=1);

namespace App\Library\RecentChanges;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionPort;
use App\Core\Models\Result;

/**
 * What a connection's service changed since a moment, read from its own change record.
 *
 * Sonarr, Radarr and Lidarr answer from their history, Plex from each section's items updated
 * since the moment, and Jellyfin and Emby from the items saved since it. A record can be
 * trimmed, so an answer says what to read again and never that nothing else changed.
 * docs/LIBRARY_SCAN_CONTRACT.md "Get Recent Changes from Managers and Servers reads what a service says changed".
 */
interface ConnectionChangeFeed extends ConnectionPort
{
    /**
     * The key of the state that names the server a media server's feed read. A cursor of another server
     * at the connection's address says nothing of this one, so its read starts over.
     */
    public const string SERVER_STATE = 'server';

    /**
     * Every change the service stamped at or after `$query->since`, with the paths it names as
     * the service spells them. A failure means the service did not answer.
     *
     * @return Result<ConnectionChangePage>
     */
    public function changesSince(Connection $connection, ConnectionChangeQuery $query): Result;
}
