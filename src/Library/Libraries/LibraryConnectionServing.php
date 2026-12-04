<?php

declare(strict_types=1);

namespace App\Library\Libraries;

use App\MediaManager\MediaManagerLibraryFills;
use App\MediaServer\Sync\MediaServerLibraryFills;

/**
 * Which libraries each media server and media manager serves, before and after a settings save
 * or a restore, so a connection that starts serving a library starts it unfilled.
 *
 * A connection serves a library when it is enabled and a live path of the library names it, as
 * a media server, or is bound to it, as a media manager. A save that adds a connection, turns one
 * back on or checks one for a new path makes it serve a library it did not. Its fill record of that
 * library is forgotten, so the next plain scan gives it a first fill whatever an earlier record
 * said, because it may have missed what changed while it did not serve the library. A scan also
 * forgets the record of every pair no longer served, which covers a config.json edited by hand.
 *
 * A path that newly names a media server which already serves its library, as a path added to
 * that library does, forgets the server's record of the library too. The server holds the titles
 * under that path from before Tabularr tracked them, and only a first fill reads them all,
 * because a plain scan searches for a new title by name and does not walk its library.
 */
class LibraryConnectionServing
{
    public function __construct(
        private readonly MediaServerLibraryFills  $mediaServerFills,
        private readonly MediaManagerLibraryFills $mediaManagerFills,
    ) {}

    /**
     * The libraries each connection serves now, or null when either record cannot be read.
     *
     * @return list<ServedConnection>|null
     */
    public function snapshot(): ?array
    {
        $servers = $this->mediaServerFills->served();
        $managers = $this->mediaManagerFills->served();
        if ($servers === null || $managers === null) {
            return null;
        }
        $serverPaths = $this->mediaServerFills->servedPaths();
        $served = [];
        foreach ([[$servers, true], [$managers, false]] as [$connections, $server]) {
            foreach ($connections as $id => $connection) {
                $libraries = [];
                $paths = $server && $serverPaths !== null ? [] : null;
                foreach ($connection['libraries'] as $libraryId => $key) {
                    $libraries[ServedConnection::libraryKey($key, $libraryId)] = $libraryId;
                    if ($paths !== null) {
                        $paths[ServedConnection::libraryKey($key, $libraryId)] = $serverPaths[$id][$libraryId] ?? [];
                    }
                }
                $served[] = new ServedConnection($connection['key'], $id, $connection['type'], $libraries, $server, $paths);
            }
        }

        return $served;
    }

    /**
     * Forgets the fill record of each library a connection serves now and did not serve in
     * `$before`, and returns the connections that served no library before and serve some now,
     * each with the libraries it serves.
     *
     * The two are matched by config key. A pair whose connection or library has another row id
     * than before is forgotten too, because the record under its ids is of another pair. So is
     * the pair of a media server and a library one of whose paths names the server now and did
     * not before, where both sides give their paths.
     *
     * @param list<ServedConnection>|null $before
     * @return list<array{connection_id: int, type: string, library_ids: list<int>}>
     */
    public function startServing(?array $before): array
    {
        $after = $before === null ? null : $this->snapshot();
        if ($before === null || $after === null) {
            return [];
        }
        $serverPairs = [];
        $managerPairs = [];
        $started = [];
        foreach ($after as $connection) {
            $previous = self::same($connection, $before);
            $served = $previous->libraries ?? [];
            $sameRow = $previous?->id === $connection->id;
            $unfilled = [];
            foreach ($connection->libraries as $key => $libraryId) {
                if (!$sameRow || ($served[$key] ?? null) !== $libraryId || self::namedByANewPath($connection, $previous, $key)) {
                    $unfilled[] = $libraryId;
                }
            }
            if ($unfilled !== [] && $connection->server) {
                $serverPairs[$connection->id] = $unfilled;
            } elseif ($unfilled !== []) {
                $managerPairs[$connection->id] = $unfilled;
            }
            if ($served === [] && $connection->libraries !== []) {
                $started[] = ['connection_id' => $connection->id, 'type' => $connection->type, 'library_ids' => array_values($connection->libraries)];
            }
        }
        $this->mediaServerFills->forget($serverPairs);
        $this->mediaManagerFills->forget($managerPairs);

        return $started;
    }

    /**
     * Whether a path of the library names the connection now and did not before. A side that
     * does not give its paths, as a media manager and a record parked without them do not,
     * answers no, so the pair is compared by library alone.
     */
    private static function namedByANewPath(ServedConnection $now, ?ServedConnection $before, string $libraryKey): bool
    {
        if ($now->paths === null || $before === null || $before->paths === null) {
            return false;
        }

        return array_diff($now->paths[$libraryKey] ?? [], $before->paths[$libraryKey] ?? []) !== [];
    }

    /**
     * The same connection in `$before`, or null when it was not there.
     *
     * @param list<ServedConnection> $before
     */
    private static function same(ServedConnection $connection, array $before): ?ServedConnection
    {
        foreach ($before as $earlier) {
            if ($earlier->key === $connection->key && $earlier->type === $connection->type && $earlier->server === $connection->server) {
                return $earlier;
            }
        }

        return null;
    }
}
