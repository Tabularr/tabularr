<?php

declare(strict_types=1);

namespace App\MediaServer\Notify;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionPort;

/**
 * How one kind of media server is told that directories changed. {@see MediaServerNotifier}
 * picks the client by connection type, and sends and paces the requests the client returns.
 *
 * `arrived` marks a folder that a title the app moved or renamed went to, which the server does not
 * hold yet, and `gone` a changed path that is no longer there. `held` is the `media_titles.kind`
 * of the title the server held at its last reading whose folder is or holds `path`, set only for
 * a client that {@see readsHeldTitles()}, and only where the path is neither arrived nor gone.
 * `left` names the folders that files left, each with every folder they went to, so a client can
 * tell a move from a deletion. `removed` names the folders below `path` that go with their files,
 * each with the folders that still hold a copy of one of the files, or null when those could not
 * be read. `refresh` names the server's own IDs of the items of a title the app moved or renamed
 * whose folder kept its modified time, each with the folders the title left as the server names
 * them, so a client whose server reads the subtitle files beside the moved videos again only
 * through a metadata refresh sends one of each item once the server lists it at its new folder.
 * `goneFiles` names the files a library scan found gone below `path`, as the server names them, so a
 * client whose server keeps a gone file after a library scan of its title's folder can name the folder
 * that held it.
 *
 * @phpstan-type MediaServerFolderLeft = array{from: string, to: list<string>}
 * @phpstan-type MediaServerFolderRemoved = array{from: string, copies: list<string>|null}
 * @phpstan-type MediaServerItemRefresh = array{id: string, from: list<string>}
 * @phpstan-type MediaServerUpdate = array{path: string, type: MediaServerUpdateType, arrived?: true, gone?: true, held?: string, left?: list<MediaServerFolderLeft>, removed?: list<MediaServerFolderRemoved>, refresh?: list<MediaServerItemRefresh>, goneFiles?: list<string>}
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
     * Whether the client is told on each update which kind of title its server held there, as
     * `held`, because the server reads a folder it does not hold through its whole library.
     */
    public function readsHeldTitles(): bool;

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
