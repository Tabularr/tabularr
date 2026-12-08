<?php

declare(strict_types=1);

namespace App\MediaServer\EpisodeOrders;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionPort;
use App\Core\Models\Result;

/** Reads and sets the episode order a show follows on one media server type. */
interface MediaServerShowOrders extends ConnectionPort
{
    /**
     * Whether the server takes each episode's season and number from its file, as Jellyfin and
     * Emby do, rather than from the order, as Plex does. Such a server lists no order itself, an
     * order changes which provider's episode a file's number names, and the episodes keep their
     * watch marks. See {@see ServerShow::$numbersByFile}.
     */
    public function numbersEpisodesByFile(): bool;

    /**
     * The server's own id, which another server at the same address does not share.
     *
     * @return Result<string>
     */
    public function serverId(Connection $connection, string $baseUrl): Result;

    /**
     * The shows of these items that the server still holds, and every other item of their GUIDs in
     * any library of the server.
     *
     * @param list<string> $remoteIds
     * @return Result<list<ServerShow>>
     */
    public function shows(Connection $connection, string $baseUrl, array $remoteIds): Result;

    /**
     * The fingerprint of each of these items the server still holds, by its id, in as few requests
     * as the server allows. It is the one {@see ServerShow::$fingerprint} holds when
     * {@see shows()} reads the item, so a fingerprint that changed means the server's answer about
     * the show changed, and an item missing from the answer is one the server no longer holds.
     *
     * @param list<string> $remoteIds
     * @return Result<array<array-key, string>> by the server's id of the item, which PHP keeps as an integer when it is one
     */
    public function fingerprints(Connection $connection, string $baseUrl, array $remoteIds): Result;

    /**
     * Every episode of a show as the server shows it now.
     *
     * @return Result<list<ServerEpisode>>
     */
    public function episodes(Connection $connection, string $baseUrl, ServerShow $show): Result;

    /**
     * The episodes of a show in an order it offers, from the server's metadata service.
     *
     * @return Result<list<ServerEpisode>>
     */
    public function inOrder(Connection $connection, string $baseUrl, ServerShow $show, string $orderId): Result;

    /**
     * Makes the server's order of a show the one given, which must be one the show offers or '' for
     * its library's. The server fetches the show's metadata by itself.
     *
     * @return Result<null>
     */
    public function setOrder(Connection $connection, string $baseUrl, ServerShow $show, string $orderId): Result;

    /**
     * The updates of item metadata the server lists as under way now, each marked by whether it is
     * an update of the show given, as the server makes by itself after a show's order changes. A
     * wait for the change asks this rather than reading the show's episodes again and again, and
     * an update of another item never holds it. A server that cannot say answers with a failure.
     *
     * @return Result<list<ServerActivity>>
     */
    public function updating(Connection $connection, string $baseUrl, ServerShow $show): Result;

    /**
     * Has the server fetch a show's metadata again.
     *
     * @return Result<null>
     */
    public function refresh(Connection $connection, string $baseUrl, ServerShow $show): Result;
}
