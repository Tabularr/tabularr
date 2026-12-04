<?php

declare(strict_types=1);

namespace App\MediaManager\Models;

/**
 * One title as one media manager connection holds it.
 *
 * `connectionId` is the `connections` row and `remoteId` the item id that connection's
 * `mediamanager_titles` row stores. `type` routes the reference to its editor. `titlePath` is
 * the title's folder, which an editor checks the media manager holds the item at.
 */
final readonly class MediaManagerTitleRef
{
    public function __construct(
        public int    $connectionId,
        public string $type,
        public string $remoteId,
        public string $titlePath,
    ) {}
}
