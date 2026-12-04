<?php

declare(strict_types=1);

namespace App\MediaManager;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionPort;
use App\Core\Models\Result;

/**
 * Asks a media manager connection to rescan every title it holds.
 *
 * {@see MediaManagerLibraryRescans} holds one service per type that can, and the connections
 * table offers the rescan for those types.
 */
interface MediaManagerLibraryRescan extends ConnectionPort
{
    /**
     * Sends the rescan and returns once the connection accepts it, without waiting for it to end.
     * A no-op means the connection gives no address to send to.
     *
     * @return Result<string> the noun the connection's titles are counted in, such as `series`
     */
    public function rescanLibrary(Connection $connection): Result;

    /**
     * The name of a command the connection is still running or holds queued that moves titles,
     * or an empty string when it runs none. A rescan of the whole library beside a move to
     * another filesystem records the files the move is still copying.
     *
     * @return Result<string>
     */
    public function runningMove(Connection $connection): Result;
}
