<?php

declare(strict_types=1);

namespace App\MediaServer\Notify;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionPort;
use App\Core\Models\Result;

/**
 * How one kind of media server is told that directories changed. {@see MediaServerNotifier}
 * picks the client by connection type, and sends and paces the requests the client returns.
 *
 * `arrived` marks a folder that a title the app moved or renamed went to, which the server does not
 * hold yet, and `gone` a changed path that is no longer there. `held` is the `media_titles.kind`
 * of the title the server held at its last reading whose folder is or holds `path`, set only for
 * a client that {@see readsHeldTitles()}, and only where the path is neither arrived nor gone.
 * `title` is the title's folder that `path` is or lies in, as the server names it, absent where
 * `path` lies above every title's folder, as the folder of a movie kept loose in a library's own
 * folder does.
 * `left` names the folders that files left, each with every folder they went to, so a client can
 * tell a move from a deletion. `removed` names the folders below `path` that go with their files,
 * each with the folders that still hold a copy of one of the files, or null when those could not
 * be read. `refresh` names the server's own IDs of the items of a title the app moved or renamed
 * whose folder kept its modified time, each with the folders the title left as the server names
 * them, so a client whose server reads the subtitle files beside the moved videos again only
 * through a metadata refresh sends one of each item once the server lists it at its new folder.
 *
 * @phpstan-type MediaServerFolderLeft = array{from: string, to: list<string>}
 * @phpstan-type MediaServerFolderRemoved = array{from: string, copies: list<string>|null}
 * @phpstan-type MediaServerItemRefresh = array{id: string, from: list<string>}
 * @phpstan-type MediaServerUpdate = array{path: string, type: MediaServerUpdateType, arrived?: true, gone?: true, held?: string, title?: string, left?: list<MediaServerFolderLeft>, removed?: list<MediaServerFolderRemoved>, refresh?: list<MediaServerItemRefresh>}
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
     * Whether the server can go on listing a file at a folder a whole title left, beside the file's
     * new path, which Plex does with a video that has an identical copy elsewhere.
     */
    public function keepsLeftFolders(): bool;

    /**
     * Whether the connection's server lists a file that waits in a hidden folder Tabularr made before
     * such folders held an `.ignore` file, so a library scan of the title's folder, once the folder
     * has its file, makes the server drop the copy. Emby on Windows lists such a file, and Emby on
     * Linux, Jellyfin, and Plex list none (lab guests 1612 and 1613, 2026-12-20). Null where the
     * server's answer does not say which system it runs on.
     */
    public function listsFilesOfUnmarkedWaitingFolders(Connection $connection, string $baseUrl): ?bool;

    /**
     * One library scan of the folder a title left whole, for each library that still lists a file of
     * the title there and lists that file at the title's new folder too, so the server drops the old
     * path. Both folders lie under one of that library's own folders. The server is read once for each
     * item of the title. No request, with `serverAnswered` true, means there is nothing to drop, and
     * `serverAnswered` false that the server did not answer or has not read the new folder to its end,
     * so it is asked another time.
     *
     * @param list<string> $itemIds the server's own IDs of the title's items
     * @param string $from the folder the title left, as the server names it
     * @param string $to the folder the title is in now, as the server names it
     */
    public function dropLeftFolder(Connection $connection, string $baseUrl, array $itemIds, string $from, string $to): MediaServerRequests;

    /**
     * The request of {@see requests()} that waits for the end of a run, made again from its key
     * after the run's process ended, or null for a key the client does not know.
     *
     * @return (\Closure(): (Result<mixed>|null))|null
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
