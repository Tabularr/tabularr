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
     * The server's ids of the series whose folder is one of the folders given, as the server names
     * them, for a series folder that was renamed whole. Jellyfin and Emby take such a folder as a new
     * series item with new episode items, so the id a save holds names a series that is gone, while
     * Plex keeps its show item and answers none, because the id the save holds still names it.
     *
     * @param list<string> $folders the folders as the server names them
     * @return Result<list<string>>
     */
    public function seriesAt(Connection $connection, string $baseUrl, WatchAccount $account, array $folders): Result;

    /**
     * Every episode of the series items given, watched or not, as the account holds it.
     *
     * @param list<string> $seriesIds the server's ids of the series
     * @return Result<list<WatchItem>>
     */
    public function readSeries(Connection $connection, string $baseUrl, WatchAccount $account, array $seriesIds): Result;

    /**
     * Every episode of these series for each account given, as {@see readSeries()} reads them for
     * one, in the order the accounts are given, each by the server's id of the series. A server
     * that can asks several accounts at once, a few at a time, because a server with dozens of
     * accounts read one after another keeps a person waiting for dozens of round trips. An account
     * that cannot be read is a failure of its own, and the others are read all the same.
     *
     * @param list<WatchAccount> $accounts
     * @param list<string> $seriesIds the server's ids of the series
     * @return list<Result<array<array-key, list<WatchItem>>>>
     */
    public function readSeriesOfEach(Connection $connection, string $baseUrl, array $accounts, array $seriesIds): array;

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
