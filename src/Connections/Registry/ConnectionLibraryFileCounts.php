<?php

declare(strict_types=1);

namespace App\Connections\Registry;

use App\Core\Models\Result;

/**
 * Reads how many files and titles each library of a media server holds, with its folders as
 * the server names them, for the guided setup's first scan estimate.
 *
 * A library costs one or two count requests and lists no item. A media manager has no such
 * count: its one answer is the whole catalog, 165.9 MB for production's 37,000 Radarr movies.
 */
interface ConnectionLibraryFileCounts extends ConnectionPort
{
    /**
     * Every library of the server that holds movies, series or music and that `$wanted` takes.
     * A library it refuses costs no count request. One whose count failed is left out, and a
     * failed library list is the failure.
     *
     * @param \Closure(list<string>): bool $wanted asked with a library's folders as the server names them
     * @return Result<list<LibraryFileCount>>
     */
    public function count(Connection $connection, \Closure $wanted): Result;
}
