<?php

declare(strict_types=1);

namespace App\Nfo\OtherWriters;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionPort;
use App\Core\Models\Result;

/** Says whether a media manager or a media server writes NFO files of its own, and where. */
interface NfoOtherWriter extends ConnectionPort
{
    /** @return Result<list<NfoOtherWriting>> Empty for one that writes none. */
    public function writings(Connection $connection): Result;
}
