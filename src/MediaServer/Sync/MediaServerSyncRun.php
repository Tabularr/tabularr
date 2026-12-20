<?php

declare(strict_types=1);

namespace App\MediaServer\Sync;

use App\Config\Model\PathMapper;
use App\Connections\Registry\Connection;
use App\Core\Progress\WorkProgressListener;
use App\Core\Utils\DbClock;
use App\Core\Utils\ResultHandler;
use App\MediaServer\MediaServerService;
use App\MediaServer\MusicSectionMode;
use App\MediaServer\Support\MediaServerSyncStats;

/**
 * One pass over one media-server connection: who it talks to, what it may do, and the
 * counters it fills. The pipeline builds one per connection and hands it to the adapter.
 *
 * `$runNow` stamps every row the pass writes and marks every row it writes or finds unchanged
 * in `MediaServerSeenRows`, and the stale sweep deletes the rows in the walked scope that carry
 * it in neither and that no pass stamped after it. A pass that sweeps is a refresh, see {@see refreshes()}. `$servedPaths` are the library paths that name the
 * connection, and the writer decorates nothing outside them. `$updateScope` holds the titles
 * whose stored rows the pass may update. `$namesConnection` is true when the service has
 * several enabled connections, and the progress line then names this one. `$walkCover` is what
 * the connection's change feed, read up to the present by the scan this pass serves, lets the walk
 * leave out of its checks for new files, and null keeps those checks whole, see
 * {@see MediaServerWalkCover}. `$keptReads` is what the episode order reads kept of the connection's
 * series hold, which the pass checks against the file paths it sees, see {@see MediaServerKeptReadWatch}.
 * `$leftFolders` are the folders titles left whole, which the pass looks for among the files the
 * server lists and Tabularr does not track, see {@see MediaServerLeftFolderWatch}.
 */
final readonly class MediaServerSyncRun
{
    /**
     * @param list<string>|null $scopePaths the scanned paths a scoped pass is limited to, or
     *        null for the whole app-overlapping library set
     * @param bool $fenced Whether the pass serves a scan over selected paths, which reads only
     *        the titles in those paths and never walks, probes, or counts a library, so a walk of
     *        a library in such a pass reads a music artist by name or nothing at all. See
     *        docs/LIBRARY_SCAN_CONTRACT.md "A scan over selected paths stays inside them".
     * @param array<string, list<string>> $feedItemIds every id the connection's change feed gave a
     *        title, by title folder, which a music read asks the server for by album, as Plex's
     *        read of named albums does
     */
    private function __construct(
        public Connection             $connection,
        public int                    $connectionId,
        public MediaServerService     $service,
        public string                 $baseUrl,
        #[\SensitiveParameter]
        public string                 $token,
        public PathMapper             $pathMapper,
        public string                 $runNow,
        public MediaServerSyncStats   $stats,
        public WorkProgressListener   $progress,
        public ?array                 $scopePaths,
        public bool                   $sweep,
        public bool                   $respectWatermark,
        public MusicSectionMode       $musicSections,
        public MediaServerServedPaths $servedPaths,
        public bool                   $namesConnection,
        public MediaServerUpdateScope $updateScope,
        public ?MediaServerWalkCover  $walkCover = null,
        public bool                   $fenced = false,
        public array                  $feedItemIds = [],
        public MediaServerKeptReadWatch $keptReads = new MediaServerKeptReadWatch(),
        public MediaServerLeftFolderWatch $leftFolders = new MediaServerLeftFolderWatch(),
    ) {}

    /**
     * Whether this pass refreshes what an earlier pass filled, which only a sweeping pass
     * does: Scan & Update and the standalone sync. A plain scan's pass fills and keeps a
     * filled value another source gave, such as a title's cast.
     */
    public function refreshes(): bool
    {
        return $this->sweep;
    }

    /** The server a progress line names: the connection when it shares the service, else the service. */
    public function serverName(): string
    {
        $connectionName = trim($this->connection->name);

        return $this->namesConnection && $connectionName !== '' ? $connectionName : $this->service->label();
    }

    /**
     * The name a library goes by on the progress line, `Music on Plex Music` when the service
     * has several connections and `Music` otherwise.
     */
    public function progressName(string $libraryName): string
    {
        $connectionName = trim($this->connection->name);
        if (!$this->namesConnection || $connectionName === '') {
            return $libraryName;
        }

        return trim($libraryName) === '' ? $connectionName : $libraryName . ' on ' . $connectionName;
    }

    /**
     * Starts a pass over one connection, stamped with the current `DbClock` time and a path
     * mapper built from the connection's own mappings. The mapper spells a local path the way
     * its served library path is configured, which is how `media_files` stores it.
     *
     * @param list<string>|null $scopePaths
     * @param list<string> $servedPaths the library paths that name this connection
     * @param ResultHandler $refusalLog where the mapper logs a path the server sent with a NUL byte
     * @param array<string, list<string>> $feedItemIds every id the change feed gave a title, by title folder
     */
    public static function start(
        Connection             $connection,
        int                    $connectionId,
        MediaServerService     $service,
        string                 $baseUrl,
        #[\SensitiveParameter]
        string                 $token,
        MediaServerSyncStats   $stats,
        WorkProgressListener   $progress,
        ?array                 $scopePaths,
        bool                   $sweep,
        bool                   $respectWatermark,
        MusicSectionMode       $musicSections,
        array                  $servedPaths,
        ResultHandler          $refusalLog,
        bool                   $namesConnection = false,
        ?MediaServerWalkCover  $walkCover = null,
        bool                   $fenced = false,
        array                  $feedItemIds = [],
    ): self {
        return new self(
            $connection,
            $connectionId,
            $service,
            $baseUrl,
            $token,
            (new PathMapper($connection->pathMappings, array_values($servedPaths)))->withRefusalLog($refusalLog, __METHOD__),
            DbClock::now(),
            $stats,
            $progress,
            $scopePaths,
            $sweep,
            $respectWatermark,
            $musicSections,
            MediaServerServedPaths::of($servedPaths),
            $namesConnection,
            MediaServerUpdateScope::of($sweep, $scopePaths),
            $walkCover,
            $fenced,
            $feedItemIds,
        );
    }
}
