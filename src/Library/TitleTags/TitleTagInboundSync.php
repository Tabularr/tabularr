<?php

declare(strict_types=1);

namespace App\Library\TitleTags;

use App\Core\Models\Result;

/** Narrow post-metadata-sync boundary for maintaining inbound tag mappings. */
interface TitleTagInboundSync
{
    /**
     * Reconciles inbound mappings, optionally confined to the titles a sync touched.
     *
     * A metadata sync passes its own touched-title set, the only titles whose remote tags and
     * labels can have moved, so a routine sync never walks the whole catalog and a sync that
     * changed nothing does no work. `null` is the full sweep the explicit Sync action and
     * Sync Title Tags ask for. `$mappingIds` and `$connectionIds` confine it to
     * those links, or to the links of those connections.
     *
     * @param list<int>|null $mediaTitleIds
     * @param list<int>|null $mappingIds
     * @param list<int>|null $connectionIds
     * @return Result<array{mappings: int, added: int, removed: int}>
     */
    public function syncInbound(?array $mediaTitleIds = null, ?array $mappingIds = null, ?array $connectionIds = null): Result;
}
