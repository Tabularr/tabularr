<?php

declare(strict_types=1);

namespace App\MediaServer\Notify;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionPort;

/**
 * How one kind of media server is told that directories changed. {@see MediaServerNotifier}
 * picks the client by connection type, and sends and paces the requests the client returns.
 *
 * `arrived` marks a folder the app moved or renamed to `path`, and `gone` a changed path that is
 * no longer there. `left` names the folders that files left, each with every folder they went to,
 * so a client can tell a move from a deletion. `removed` names the folders below `path` that go
 * with their files, each with the folders that still hold a copy of one of the files, or null
 * when those could not be read.
 *
 * @phpstan-type MediaServerFolderLeft = array{from: string, to: list<string>}
 * @phpstan-type MediaServerFolderRemoved = array{from: string, copies: list<string>|null}
 * @phpstan-type MediaServerUpdate = array{path: string, type: MediaServerUpdateType, arrived?: true, gone?: true, left?: list<MediaServerFolderLeft>, removed?: list<MediaServerFolderRemoved>}
 */
interface MediaServerNotifyClient extends ConnectionPort
{
    /** Whether the client reads `removed`, which costs the app a lookup of each removed file. */
    public function asksDifferentlyBesideACopy(): bool;

    /**
     * Whether the server is sent one library scan of a title's folder for every folder inside it
     * that changed, which Plex walks alone however deep the change lies.
     */
    public function asksForTitleFolders(): bool;

    /**
     * The request of {@see requests()} that waits for the end of a run, made again from its key
     * after the run's process ended, or null for a key the client does not know.
     *
     * @return (\Closure(): void)|null
     */
    public function atRunEnd(Connection $connection, string $baseUrl, string $key): ?\Closure;

    /**
     * The requests that tell one connection's server about the changed directories. A read the
     * client needs first, such as a cached section listing, happens here and is not paced. A
     * request for a library's own folder goes through {@see LibraryFolderGuard}, which reads
     * `$sender`.
     *
     * @param list<MediaServerUpdate> $updates server-side paths, coalesced per directory
     */
    public function requests(Connection $connection, string $baseUrl, array $updates, MediaServerSender $sender): MediaServerRequests;
}
