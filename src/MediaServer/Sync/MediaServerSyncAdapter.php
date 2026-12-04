<?php

declare(strict_types=1);

namespace App\MediaServer\Sync;

use App\Connections\Registry\ConnectionPort;
use App\Core\Models\Result;
use App\MediaServer\Repositories\MediaServerTargetRepository;
use App\MediaServer\ValueObjects\MediaServerLibraryState;

/**
 * The part of a media-server sync that depends on the server's API: which libraries it
 * reports, how a library is walked, and how a known title is fetched by id.
 * {@see MediaServerSyncPipeline} owns everything else, and calls these in the order the
 * docblocks give. docs/APP_COMPONENTS.md "Media-server sync pipeline" has the flow.
 * Callers reach an adapter through {@see MediaServerSync}, which picks it by connection type.
 * The pipeline refuses a connection whose type is not among the adapter's `types()`.
 *
 * `TOptions` carries the knobs a caller passes for this server alone. `TSession` is the
 * adapter's state for one connection pass, built by {@see openWalk()} and discarded after it.
 *
 * @template TOptions of object
 * @template TSession of object
 * @phpstan-import-type MediaServerInScopeTitle from MediaServerTargetRepository
 * @phpstan-import-type MediaServerRemoteItem from MediaServerTargetRepository
 * @phpstan-type MediaServerLocateTitle = array{title: string, kind: string, title_path: string, tmdb_id?: int|null, provider_ids?: array<string, string>}
 * @phpstan-type MediaServerFetchedItem = array{media_title_id: int, remote_library_id: string|null}
 */
interface MediaServerSyncAdapter extends ConnectionPort
{
    /**
     * The options this server's walk reads, taken from the knobs of the request that it has.
     *
     * @return TOptions
     */
    public function optionsFor(MediaServerSyncRequest $request): object;

    /**
     * Asks the server for its own id and records it on the connection, before anything is read.
     * A server that answers as another one than the stored data came from pauses the connection
     * through {@see \App\Connections\Registry\ConnectionRepository::recordServerId()}. A failed
     * request is logged and changes nothing.
     */
    public function confirmServer(MediaServerSyncRun $run): void;

    /**
     * Prepares a walk of one connection before its libraries are listed, and returns the
     * state the walk carries between libraries.
     *
     * @param TOptions $options
     * @return TSession
     */
    public function openWalk(MediaServerSyncRun $run, object $options): object;

    /**
     * Every library the server reports, of every kind and whatever the scope.
     *
     * @return Result<list<MediaServerLibrary>>
     */
    public function listLibraries(MediaServerSyncRun $run): Result;

    /**
     * The freshness state the server reports for a library that passed the overlap and
     * scope gates. It may cost a request, so `$respectWatermark` says whether the gate will
     * read it.
     *
     * @param TSession $session
     */
    public function reportedState(object $session, MediaServerSyncRun $run, MediaServerLibrary $library, bool $respectWatermark): ?MediaServerLibraryState;

    /**
     * The freshness state the server reports for a library, read with no walk open. A pending
     * read that waits on the library's next scan compares it. It may cost a request, and it is
     * null when that request failed.
     */
    public function libraryState(MediaServerSyncRun $run, MediaServerLibrary $library): ?MediaServerLibraryState;

    /**
     * The stamp of the server's last scan of the library, or empty when the server gives none.
     * It moves when the server scanned the library, so an owed read counts a scan toward the
     * server's answer only when it moves. A stamp may hold parts joined by `|`, each a sign of a
     * scan, and a move of any part both stamps give is a scan. Plex gives its full scan's time
     * alone, and Jellyfin and Emby give their scan task's end, the newest item, and the item count.
     * It may cost one request per run and one per library.
     */
    public function libraryScanStamp(MediaServerSyncRun $run, MediaServerLibraryState $state): string;

    /**
     * The time up to which the server has looked at every file of the library, as a Unix epoch
     * a file's mtime can be compared with, or null when the state reports no such time. A first
     * fill waits on a file newer than it. See docs/LIBRARY_SCAN_CONTRACT.md.
     */
    public function libraryScannedThrough(MediaServerLibraryState $state): ?int;

    /**
     * Walks one library of a supported kind.
     *
     * @param TSession $session
     */
    public function walkLibrary(object $session, MediaServerSyncRun $run, MediaServerLibrary $library, ?MediaServerLibraryState $stored, ?MediaServerLibraryState $reported): MediaServerLibraryWalk;

    /**
     * Runs after every library is walked and before the prune, sweep and merge.
     *
     * @param TSession $session
     */
    public function finishWalks(object $session, MediaServerSyncRun $run): void;

    /**
     * Locates titles by their mapped folder paths, with every item the server holds at a
     * title's folders. A title's `provider_ids`, keyed `tvdb` or `tmdb`, else its `tmdb_id`,
     * are searched for first where the server can search by them, and its name only when they
     * find nothing. Failed name searches count as failed pages.
     * @param array<int, MediaServerLocateTitle> $titles keyed by media_title_id
     * @return array<int, non-empty-list<MediaServerRemoteItem>> keyed by media_title_id
     */
    public function locateTitles(MediaServerSyncRun $run, array $titles): array;

    /**
     * Fetches every remote item of the given titles by its stored remote id rather than
     * walking their libraries, and returns one entry per item fetched with no failed request.
     *
     * Each entry names the library the item was fetched from, being the one the server
     * reported, else the stored one, else null. The title-scoped sweep reaches only rows of
     * those title and library pairs, and an entry with a null library joins the merge
     * without being swept. An item the server no longer has counts as fetched.
     *
     * @param array<int, MediaServerInScopeTitle> $resolved keyed by media_title_id
     * @param TOptions $options
     * @return list<MediaServerFetchedItem>
     */
    public function syncTargetedTitles(MediaServerSyncRun $run, array $resolved, object $options): array;
}
