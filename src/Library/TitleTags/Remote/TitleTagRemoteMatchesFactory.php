<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Remote;

use App\Core\Database\SqliteStatementRunner;

/** Creates a resolver whose label spellings live for one operation. */
final class TitleTagRemoteMatchesFactory
{
    public static function create(SqliteStatementRunner $runner): TitleTagRemoteMatches
    {
        return new TitleTagRemoteMatches($runner);
    }
}
