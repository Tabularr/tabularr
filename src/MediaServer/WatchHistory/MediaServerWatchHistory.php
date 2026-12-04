<?php

declare(strict_types=1);

namespace App\MediaServer\WatchHistory;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionPort;
use App\Core\Models\Result;

/** Reads and writes what the accounts of one media server type have watched. */
interface MediaServerWatchHistory extends ConnectionPort
{
    /**
     * Every account of the server, with its access in memory, and the accounts that cannot be read.
     *
     * @return Result<WatchAccounts>
     */
    public function accounts(Connection $connection, string $baseUrl): Result;

    /**
     * The server's own id, which a reinstalled server does not keep.
     *
     * @return Result<string>
     */
    public function serverId(Connection $connection, string $baseUrl): Result;

    /**
     * The server's own clock, as a Unix time.
     *
     * @return Result<int>
     */
    public function serverTime(Connection $connection, string $baseUrl): Result;

    /**
     * The movie and series libraries the account sees.
     *
     * @return Result<list<WatchLibrary>>
     */
    public function libraries(Connection $connection, string $baseUrl, WatchAccount $account): Result;

    /**
     * Hands over every episode and movie of a library the account holds something about.
     *
     * @param callable(WatchItem): void $each
     * @return Result<null>
     */
    public function readMarked(Connection $connection, string $baseUrl, WatchAccount $account, WatchLibrary $library, callable $each): Result;

    /**
     * Whether the server has this series for the account, whatever it lists of it. A server that
     * has just read it anew may list no episode for a while.
     *
     * @return Result<bool>
     */
    public function holdsSeries(Connection $connection, string $baseUrl, WatchAccount $account, string $seriesId): Result;

    /**
     * Every episode of the series items given, watched or not, as the account holds it.
     *
     * @param list<string> $seriesIds the server's ids of the series
     * @return Result<list<WatchItem>>
     */
    public function readSeries(Connection $connection, string $baseUrl, WatchAccount $account, array $seriesIds): Result;

    /**
     * The items given that the server still holds, as the account holds them.
     *
     * @param list<string> $remoteIds
     * @return Result<list<WatchItem>>
     */
    public function readItems(Connection $connection, string $baseUrl, WatchAccount $account, array $remoteIds): Result;

    /**
     * Whether a change of the item's state reaches no item outside these libraries. A server that
     * cannot say answers false.
     *
     * @param list<string> $libraryIds
     * @return Result<bool>
     */
    public function staysWithin(Connection $connection, string $baseUrl, WatchAccount $account, WatchItem $item, array $libraryIds): Result;

    /**
     * Makes the account's state of an item the one given.
     *
     * @return Result<null>
     */
    public function write(Connection $connection, string $baseUrl, WatchAccount $account, WatchItem $now, WatchState $want): Result;

    /** Whether the server takes the time an item was last played. */
    public function keepsDates(): bool;
}
