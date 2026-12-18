<?php

declare(strict_types=1);

namespace App\MediaServer\Support;

use App\Core\Utils\PathNormalizer;

/**
 * The media servers each library path names, as a decision object over the app's library
 * paths.
 *
 * A connection serves only the paths that name it. A path that names none is served by no
 * connection, so an empty list is None and never every server.
 *
 * The path's stored settings own the list in {@see \App\Config\Model\LibraryPath::$mediaServers},
 * `library_path_media_servers` is its projection, and
 * {@see \App\Library\Libraries\LibraryPathCache::getAll()} is where both surface.
 *
 * It is a pure object built from the rows rather than two methods on the cache, so a test
 * that stubs the rows decides what every reader sees. A row without the key is a path that
 * names no server.
 */
final class MediaServerPathPolicy
{
    /** @param list<array{path: string, allowed: list<int>}> $entries */
    private function __construct(private readonly array $entries) {}

    /**
     * @param array<int, array{path: string, media_type: string, title_depth: int, id?: int, media_server_connection_ids?: list<int>}> $rows
     *        as returned by {@see \App\Library\Libraries\LibraryPathCache::getAll()}
     */
    public static function fromLibraryPathRows(array $rows): self
    {
        $entries = [];
        foreach ($rows as $row) {
            $path = PathNormalizer::normalize($row['path']);
            if ($path === '') {
                continue;
            }
            $entries[] = [
                'path'    => $path,
                'allowed' => $row['media_server_connection_ids'] ?? [],
            ];
        }

        return new self($entries);
    }

    /**
     * The library paths that name this connection, which is the input to the overlap
     * gate.
     *
     * @return list<string>
     */
    public function pathsFor(int $connectionId): array
    {
        $paths = [];
        foreach ($this->entries as $entry) {
            if (in_array($connectionId, $entry['allowed'], true)) {
                $paths[] = $entry['path'];
            }
        }

        return $paths;
    }

    /**
     * The connections the library paths over these folders name, or null when a folder lies
     * over no library path or over one that names none. A path lies over a folder that is it,
     * inside it, or around it.
     *
     * @param list<string> $folders
     * @return list<int>|null
     */
    public function connectionsOver(array $folders): ?array
    {
        $named = [];
        foreach ($folders as $folder) {
            $over = array_filter(
                $this->entries,
                static fn(array $entry): bool => PathNormalizer::pathsOverlap($entry['path'], $folder),
            );
            if ($over === [] || in_array([], array_column($over, 'allowed'), true)) {
                return null;
            }
            array_push($named, ...array_merge(...array_column($over, 'allowed')));
        }

        return array_values(array_unique($named));
    }

    /**
     * Narrows a scan's scope to what this connection may decorate.
     *
     * It is needed beside {@see pathsFor()} because the targeted-by-id sync never opens a
     * library listing and so never reaches the overlap gate, resolving titles straight from
     * the scope. Without this the list holds for a walk and leaks for a targeted fetch,
     * which is the harder case to notice because the fast path is the common one.
     *
     * The overlap is bidirectional, mirroring the overlap gates: a scope path is kept when
     * it sits under a library path that names this connection or, on a broad scope,
     * contains one.
     *
     * @param list<string> $scopePaths
     * @return list<string>
     */
    public function filterScope(int $connectionId, array $scopePaths): array
    {
        $allowed = $this->pathsFor($connectionId);
        if ($allowed === []) {
            return [];
        }

        $kept = [];
        foreach ($scopePaths as $scopePath) {
            foreach ($allowed as $path) {
                if (PathNormalizer::pathsOverlap($scopePath, $path)) {
                    $kept[] = $scopePath;
                    break;
                }
            }
        }

        return $kept;
    }
}
