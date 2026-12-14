<?php

declare(strict_types=1);

namespace App\Library\TitleTags;

use App\Core\Models\Result;

/** Narrow post-metadata-sync boundary for maintaining inbound tag mappings. */
interface TitleTagInboundSync
{
    /**
     * Records what the connections hold, as docs/TITLE_TAG_SYNC.md "A read" says, optionally
     * confined to the titles a read named.
     *
     * A metadata sync passes the titles it wrote, the only titles whose tags it read, so a sync
     * never walks the whole catalog and a sync that changed nothing does no work. `null` reads
     * every title. `$mappingIds` and `$connectionIds` confine it to those links, or to the links of
     * those connections. `$fresh` says the connections named were asked just now; a read of the
     * satellite alone is not fresh, and skips every item no read answered since the update.
     *
     * @param list<int>|null $mediaTitleIds
     * @param list<int>|null $mappingIds
     * @param list<int>|null $connectionIds
     * @return Result<array{mappings: int, added: int, removed: int}>
     */
    public function readTags(?array $mediaTitleIds = null, ?array $mappingIds = null, ?array $connectionIds = null, bool $fresh = false): Result;

    /**
     * Records a person's edit of a title's tags in an app's own editor, which Edit Title of a
     * Sonarr, Radarr, or Lidarr title is: each linked tag the person added or removed there is a
     * person's change made through that connection, and the app's answer is then a read of the
     * title there, which agrees with it.
     *
     * @param list<string> $before the app's tag keys on the item before the edit
     * @param list<string> $after the app's tag keys the answer holds
     * @return Result<array{mappings: int, added: int, removed: int}>
     */
    public function recordEditThere(int $connectionId, int $mediaTitleId, array $before, array $after, ?int $userId = null): Result;
}
