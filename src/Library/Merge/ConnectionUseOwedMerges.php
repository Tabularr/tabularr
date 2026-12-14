<?php

declare(strict_types=1);

namespace App\Library\Merge;

use App\Connections\Registry\ConnectionUseChange;
use App\Core\Models\Result;

/**
 * Records a metadata provider, media manager, or media server connection that is turned on or off,
 * deleted, marked missing, or brought back, so every title it holds a row of is owed a merge.
 *
 * The merge reads each source's row from its lowest connection that is on, as
 * {@see \App\MetadataProvider\Support\MetadataProviderWinningRow} rules for a provider and the
 * merge's own joins do for Sonarr, Radarr, Lidarr, Plex, Jellyfin, and Emby, so such a change moves
 * which row each of those titles reads, and what the merge stored for them is out of date until they
 * are merged again. The record is written in the transaction of the change, so it outlives a
 * stopped process, and the merge needs no request to any connection. It names the connection rather
 * than each title, so the save does not wait for the read of every title the connection holds, and
 * the next repayment of owed merges owes those titles first, see
 * {@see MediaTitleOwedMergeRepository::oweRecordedConnections()}. The rows stay, so a title is owed
 * the plain merge, which keeps a title, a year, and the IDs that no source names any more. Any other
 * connection holds no such row, and its record owes nothing.
 */
final readonly class ConnectionUseOwedMerges implements ConnectionUseChange
{
    public function __construct(private MediaTitleOwedMergeRepository $owed) {}

    public function changed(array $connectionIds): Result
    {
        return $this->owed->recordConnectionsChangingUse($connectionIds);
    }
}
