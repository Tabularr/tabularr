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
}
