<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\CountFormatter;
use App\Web\Query\TagViewLink;

/**
 * The badges of the tag editor's Titles line: for each connection, how many titles it holds the
 * tag on and how many changes wait to be sent to it. A change is an addition or a removal, so the
 * line counts changes rather than titles. A connection that holds the tag on no title and is owed
 * nothing has no badge.
 */
final class TagEditorTitlesLine
{
    /**
     * @param list<TagViewLink> $links
     * @return list<string>
     */
    public static function sources(array $links): array
    {
        $byConnection = [];
        foreach ($links as $link) {
            $byConnection[$link->connectionName]['holds'] = ($byConnection[$link->connectionName]['holds'] ?? 0) + $link->titleCount;
            $byConnection[$link->connectionName]['waits'] = ($byConnection[$link->connectionName]['waits'] ?? 0) + $link->waitingSends;
        }
        $sources = [];
        foreach ($byConnection as $connectionName => $count) {
            if ($count['holds'] === 0 && $count['waits'] === 0) {
                continue;
            }
            $sources[] = $connectionName . ' holds the tag on ' . CountFormatter::withNoun($count['holds'], 'title', 'titles')
                . ($count['waits'] > 0
                    ? ', and ' . CountFormatter::withNoun($count['waits'], 'change', 'changes') . ($count['waits'] === 1 ? ' waits' : ' wait') . ' to be sent'
                    : '');
        }

        return $sources;
    }
}
