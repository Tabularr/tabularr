<?php

declare(strict_types=1);

namespace App\Core\Files;

use App\Config\Model\NamingFormat;

/**
 * Says which naming format the name of a library file follows, for a reader that finds the parts
 * of the name by it, such as Long Name Handling and the version tag.
 *
 * Only the library knows the series of a file and its type, so `App\Library` answers this and the
 * kernel binds it. The answer comes from what the library holds, and no media manager is asked.
 */
interface NamingFormatOfFile
{
    /**
     * The format of the file at `$path`, whose name may be one it is about to get, or null for a
     * file of no series the library holds, whose name alone then says whether it is an episode.
     */
    public function formatOf(string $path): ?NamingFormat;
}
