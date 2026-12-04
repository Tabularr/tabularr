<?php

declare(strict_types=1);

use App\Core\Utils\CountFormatter;
use App\Web\Query\TagPageSummary;

/**
 * The Title Tags page header's count line, such as "624 tags · 3 apps looking for new tags". The page
 * renders it, and the app cards island swaps it out of band after a mode change.
 */
$headerSub = static function (TagPageSummary $summary): string {
    $tags = CountFormatter::withNoun($summary->tagCount, 'tag', 'tags');
    $syncing = $summary->syncingCount();
    if ($summary->connections === []) {
        return $tags . ' · no app turned on';
    }
    if ($syncing === 0) {
        return $tags . ' · no app looking for new tags';
    }

    return $tags . ' · ' . CountFormatter::withNoun($syncing, 'app looking for new tags', 'apps looking for new tags');
};
