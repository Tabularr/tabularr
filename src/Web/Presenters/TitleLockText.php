<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Connections\Registry\ConnectionTypeCatalog;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ListWords;
use App\MediaServer\MetadataLocks\TitleLocks;

/** What the Sources tab says of the locks the app set on a title. */
final class TitleLockText
{
    /** @param string $date When the last of them was set, '' when it is not known. */
    public static function sentence(TitleLocks $locks, string $date): string
    {
        $one = $locks->episodes + $locks->seasons + ($locks->show ? 1 : 0) + ($locks->movie ? 1 : 0) === 1;
        $fields = [...($locks->titles > 0 ? [$one ? 'title' : 'titles'] : []), ...($locks->summaries > 0 ? [$one ? 'summary' : 'summaries'] : [])];
        $of = [
            ...($locks->episodes > 0 ? [CountFormatter::withNoun($locks->episodes, 'episode', 'episodes')] : []),
            ...($locks->seasons > 0 ? [CountFormatter::withNoun($locks->seasons, 'season', 'seasons')] : []),
            ...($locks->show ? ['the series'] : []),
            ...($locks->movie ? ['the movie'] : []),
        ];

        return 'Tabularr locked the ' . ListWords::joined($fields) . ' of ' . ListWords::joined($of) . ($date === '' ? '.' : ' on ' . $date . '.');
    }

    /** What the Unlock of a server's source asks before it unlocks, naming the server by its connection type. */
    public static function unlockConfirm(string $type): string
    {
        return 'Only the locks Tabularr set are taken away. The text stays until ' . ConnectionTypeCatalog::label($type) . '\'s next refresh.';
    }
}
