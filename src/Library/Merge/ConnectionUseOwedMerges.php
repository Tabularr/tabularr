<?php

declare(strict_types=1);

namespace App\Library\Merge;

use App\Connections\Registry\ConnectionUseChange;
use App\Core\Models\Result;

/**
 * Owes a merge of every title a metadata provider, media manager, or media server connection holds a
 * row of when that connection is turned on or off, deleted, marked missing, or brought back.
 *
 * The merge reads each source's row from its lowest connection that is on, as
 * {@see \App\MetadataProvider\Support\MetadataProviderWinningRow} rules for a provider and the
 * merge's own joins do for Sonarr, Radarr, Lidarr, Plex, Jellyfin, and Emby, so such a change moves
 * which row each of those titles reads, and what the merge stored for them is out of date until they
 * are merged again. The debt is written in the transaction of the change, so it outlives a stopped
 * process, and the merge needs no request to any connection. The rows stay, so a title is owed the
 * plain merge, which keeps a title, a year, and the IDs that no source names any more. Any other
 * connection holds no such row and owes nothing.
 */
final readonly class ConnectionUseOwedMerges implements ConnectionUseChange
{
    public function __construct(private MediaTitleOwedMergeRepository $owed) {}

    public function changed(array $connectionIds): Result
    {
        return $this->owed->oweConnectionsChangingUse($connectionIds);
    }
}
