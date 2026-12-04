<?php

declare(strict_types=1);

namespace App\MediaManager;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionPort;
use App\Core\Models\Result;

/** Says whether a media manager writes `.plexmatch` files of its own. */
interface PlexmatchConsumer extends ConnectionPort
{
    /** @return Result<bool> */
    public function writesPlexmatch(Connection $connection): Result;
}
