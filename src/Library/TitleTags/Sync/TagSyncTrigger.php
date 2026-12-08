<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Sync;

use App\Core\Models\Result;

/**
 * Starts the tag sync of the connections that sync with their app, after that app's sync.
 *
 * A Sonarr, Radarr or Lidarr connection syncs its tags after the Servarr phase of Scan &
 * Update, and a Plex, Jellyfin or Emby connection after a full sync of its server. A plain
 * library scan never calls it.
 * `App\Tasks` implements it, because starting a sync queues a task.
 */
interface TagSyncTrigger
{
    /**
     * Queues one reconcile for every connection of the given types whose tag sync is on and
     * runs with its app, narrowed to `$connectionIds` when the app's sync covered only those.
     * The types are the connection types whose app just synced.
     *
     * @param list<string> $types
     * @param list<int>|null $connectionIds
     * @return Result<list<int>> the connections the queued reconcile covers
     */
    public function afterAppSync(array $types, ?array $connectionIds = null): Result;
}
