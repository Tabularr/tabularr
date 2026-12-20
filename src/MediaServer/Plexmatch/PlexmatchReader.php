<?php

declare(strict_types=1);

namespace App\MediaServer\Plexmatch;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionPort;
use App\Core\Models\Result;

/** Asks a media server that reads `.plexmatch` files about a series, and has it read one. */
interface PlexmatchReader extends ConnectionPort
{
    /** TMDB's order an order id of the server names: `aired`, an episode group's id, or '' for another provider's. */
    public function tmdbOrder(string $order): string;

    /** @return Result<array<array-key, PlexmatchLibrary>> the libraries of series, by key */
    public function libraries(Connection $connection, string $baseUrl): Result;

    /** @return Result<PlexmatchShow|null> null when the server no longer holds it */
    public function show(Connection $connection, string $baseUrl, string $remoteId): Result;

    /**
     * Asks the server for a library scan of the series folder, which reads the folder again, its
     * `.plexmatch` with it, and puts the episodes at the numbers the file gives. The answer comes
     * before the work is done. A series folder that is one of this library's own folders, or holds
     * one, is not asked for, because that library scan would read the whole library.
     *
     * @return Result<bool> whether the server was asked
     */
    public function scanFolder(Connection $connection, string $baseUrl, string $libraryKey, string $serverFolder): Result;

    /**
     * Where the server shows each file of a series now.
     *
     * @return Result<array<string, PlexmatchEpisode>> by the server's own path of the file
     */
    public function episodes(Connection $connection, string $baseUrl, string $remoteId): Result;
}
