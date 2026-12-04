<?php

declare(strict_types=1);

namespace App\MediaServer\NfoReads;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionPort;
use App\Core\Models\Result;

/**
 * Has a media server read the NFO files Tabularr wrote for one title. See docs/NFO_FILES.md
 * "Media servers read the files".
 */
interface MediaServerNfoReader extends ConnectionPort
{
    /**
     * Asks the server once about the title. The answer comes before the server has read anything.
     * A failure is a server that did not answer, which is asked again later.
     *
     * @return Result<NfoReadAnswer>
     */
    public function read(Connection $connection, string $baseUrl, NfoReadTitle $title): Result;
}
