<?php

declare(strict_types=1);

use App\Core\Utils\CountFormatter;
use App\Web\Query\TagPageSummary;

/**
 * The Title Tags page header's count line, such as "624 tags, and 3 connections look for new tags". The page
 * renders it, and the app cards island swaps it out of band after a mode change. With no connection that
 * holds tags it counts the tags alone, because the page's Connections section already says which apps sync
 * tags, and the metadata providers that are turned on hold none.
 */
$headerSub = static function (TagPageSummary $summary): string {
    $tags = CountFormatter::withNoun($summary->tagCount, 'tag', 'tags');
    $syncing = $summary->syncingCount();
    if ($summary->connections === []) {
        return $tags;
    }
    if ($syncing === 0) {
        return $tags . ', and no connection looks for new tags';
    }

    return $tags . ', and ' . CountFormatter::withNoun($syncing, 'connection looks for new tags', 'connections look for new tags');
};
