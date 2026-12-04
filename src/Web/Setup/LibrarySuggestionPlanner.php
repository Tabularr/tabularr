<?php

declare(strict_types=1);

namespace App\Web\Setup;

use App\Config\Model\MediaKind;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypeCatalog;
use App\Connections\Registry\ConnectionTypes;
use App\Connections\Registry\HeldLibrary;
use App\Core\Utils\PathNormalizer;

/**
 * Groups the folders the connections report into the libraries the Libraries step suggests.
 *
 * The libraries Plex keeps lead, then those of Jellyfin or Emby when there is no Plex. Each of
 * their folders is one path, linked to every media server that holds it and to the media
 * manager whose root folder is the folder or holds it. A folder only another media server or
 * a media manager reports is a library of its own and starts unchecked with the reason. Without
 * a media server, each media manager root folder is a library of its own and starts checked.
 * A folder that overlaps a configured library path is left out, because a save refuses it.
 */
final class LibrarySuggestionPlanner
{
    /** @var list<SuggestedLibrary> */
    private array $libraries = [];

    /** @var array<string, SuggestedPath> every planned path by its key, see {@see pathKey()} */
    private array $paths = [];

    /** @var list<string> the names taken so far, configured and planned */
    private array $names;

    /** @var array<string, string> the root folder that linked each planned path to its media manager, by path key */
    private array $linkedRoots = [];

    /**
     * @param \Closure(Connection, string): ResolvedFolder $resolve
     * @param list<string> $configuredPaths every path a configured library holds
     * @param list<string> $configuredNames every configured library's name
     */
    private function __construct(
        private readonly \Closure $resolve,
        private readonly array    $configuredPaths,
        array                     $configuredNames,
    ) {
        $this->names = $configuredNames;
    }

    /**
     * The suggested libraries, checked ones first in the order the services report them.
     *
     * @param list<array{connection: Connection, libraries: list<HeldLibrary>}> $reads the
     *        libraries each connection that answered keeps
     * @param \Closure(Connection, string): ResolvedFolder $resolve the path this machine gives
     *        a folder a connection names
     * @param list<string> $configuredPaths
     * @param list<string> $configuredNames
     * @return list<SuggestedLibrary>
     */
    public static function plan(array $reads, \Closure $resolve, array $configuredPaths, array $configuredNames): array
    {
        $planner = new self($resolve, $configuredPaths, $configuredNames);

        $servers = array_values(array_filter($reads, static fn(array $read): bool => ConnectionRole::forType($read['connection']->type) === ConnectionRole::MediaServer));
        $managers = array_values(array_filter($reads, static fn(array $read): bool => ConnectionRole::forType($read['connection']->type) === ConnectionRole::MediaManager));
        $leaders = self::leaders($servers);
        $others = array_values(array_filter($servers, static fn(array $read): bool => !in_array($read, $leaders, true)));

        $leaderLabel = self::leadingLabel($reads);
        $unchecked = $leaderLabel === '' ? '' : 'No ' . $leaderLabel . ' library holds this folder, so it starts unchecked.';

        foreach ($leaders as $read) {
            foreach ($read['libraries'] as $held) {
                $planner->addServerLibrary($read['connection'], $held, true, '');
            }
        }
        foreach ($others as $read) {
            foreach ($read['libraries'] as $held) {
                $planner->addServerLibrary($read['connection'], $held, false, $unchecked);
            }
        }
        foreach ($managers as $read) {
            foreach ($read['libraries'] as $held) {
                $planner->addManagerRoot($read['connection'], $held, $unchecked === '', $unchecked);
            }
        }

        $checked = array_values(array_filter($planner->libraries, static fn(SuggestedLibrary $library): bool => $library->checked));
        $rest = array_values(array_filter($planner->libraries, static fn(SuggestedLibrary $library): bool => !$library->checked));

        return [...$checked, ...$rest];
    }

    /**
     * The name of the media server type whose libraries lead, or '' when no media server
     * answered.
     *
     * @param list<array{connection: Connection, libraries: list<HeldLibrary>}> $reads
     */
    public static function leadingLabel(array $reads): string
    {
        $servers = array_values(array_filter($reads, static fn(array $read): bool => ConnectionRole::forType($read['connection']->type) === ConnectionRole::MediaServer));
        $leaders = self::leaders($servers);

        return $leaders === [] ? '' : ConnectionTypeCatalog::label($leaders[0]['connection']->type);
    }

    /**
     * The media servers of the type that comes first in the connection dialog's order, which
     * is Plex, then Jellyfin, then Emby.
     *
     * @param list<array{connection: Connection, libraries: list<HeldLibrary>}> $servers
     * @return list<array{connection: Connection, libraries: list<HeldLibrary>}>
     */
    private static function leaders(array $servers): array
    {
        foreach (ConnectionTypes::typesOf(ConnectionRole::MediaServer) as $type) {
            $ofType = array_values(array_filter($servers, static fn(array $read): bool => strtolower($read['connection']->type) === $type));
            if ($ofType !== []) {
                return $ofType;
            }
        }

        return [];
    }

    /**
     * The library a media server keeps, holding each of its folders not planned yet. A folder
     * already planned gains this server instead.
     */
    private function addServerLibrary(Connection $server, HeldLibrary $held, bool $checked, string $note): void
    {
        $paths = [];
        foreach ($held->folders as $folder) {
            $resolved = ($this->resolve)($server, $folder);
            $key = self::pathKey($server, $resolved);
            if (isset($this->paths[$key])) {
                if (!in_array($server->id, $this->paths[$key]->servers, true)) {
                    $this->paths[$key]->servers[] = $server->id;
                }
                continue;
            }
            if ($this->isTaken($resolved)) {
                continue;
            }
            $path = new SuggestedPath(
                $resolved,
                $held->kind->value ?? MediaKind::UNKNOWN_PATH_TYPE,
                null,
                [$server->id],
                $resolved->state === FolderState::Missing ? $server->id : null,
            );
            $this->paths[$key] = $path;
            $paths[] = $path;
        }

        if ($paths !== []) {
            $this->libraries[] = new SuggestedLibrary($this->uniqueName($held->name), $paths, $checked, $note);
        }
    }

    /**
     * Links a media manager's root folder to every planned path it is or holds, of a matching
     * kind. A root that links to none and overlaps no planned path is a library of its own.
     */
    private function addManagerRoot(Connection $manager, HeldLibrary $held, bool $checked, string $note): void
    {
        $kind = ConnectionTypes::find($manager->type)?->libraryKind;
        $root = ($this->resolve)($manager, $held->folders[0] ?? '');
        $linked = false;
        $overlaps = false;
        foreach ($this->paths as $pathKey => $path) {
            $local = $path->folder->local;
            if ($root->state === FolderState::Missing || $path->folder->state === FolderState::Missing) {
                continue;
            }
            if (!PathNormalizer::pathsOverlap($root->local, $local)) {
                continue;
            }
            $overlaps = true;
            $pathKind = MediaKind::fromPathType($path->mediaType);
            if (!PathNormalizer::isAncestorOrEqualOnDisk($root->local, $local) || ($kind !== null && $pathKind !== null && $pathKind !== $kind)) {
                continue;
            }
            $linked = true;
            // The deepest root wins, so a root folder beats a manager whose root is the drive.
            $current = $this->linkedRoots[$pathKey] ?? null;
            if ($current === null || strlen($root->local) > strlen($current)) {
                $this->linkedRoots[$pathKey] = $root->local;
                $path->manager = $manager->id;
                $path->mediaType = $kind->value ?? $path->mediaType;
            }
        }

        if ($linked || $overlaps || $this->isTaken($root)) {
            return;
        }
        $key = self::pathKey($manager, $root);
        if (isset($this->paths[$key])) {
            return;
        }
        $path = new SuggestedPath(
            $root,
            $kind->value ?? MediaKind::UNKNOWN_PATH_TYPE,
            $manager->id,
            [],
            $root->state === FolderState::Missing ? $manager->id : null,
        );
        $this->paths[$key] = $path;
        $this->linkedRoots[$key] = $root->local;
        $this->libraries[] = new SuggestedLibrary($this->uniqueName(self::folderName($held->name)), [$path], $checked, $note);
    }

    /**
     * Whether a configured library path overlaps the folder, or a planned path overlaps it
     * without being it. A missing folder has no place on this machine to overlap.
     */
    private function isTaken(ResolvedFolder $folder): bool
    {
        if ($folder->state === FolderState::Missing) {
            return false;
        }
        foreach ($this->configuredPaths as $configured) {
            if (PathNormalizer::pathsOverlap($configured, $folder->local)) {
                return true;
            }
        }
        foreach ($this->paths as $path) {
            if ($path->folder->state !== FolderState::Missing && PathNormalizer::pathsOverlap($path->folder->local, $folder->local)) {
                return true;
            }
        }

        return false;
    }

    /**
     * One key per place: the folder on this machine, or for a missing folder the connection
     * and the folder as it names it, since two services may name two places alike.
     */
    private static function pathKey(Connection $connection, ResolvedFolder $folder): string
    {
        return $folder->state === FolderState::Missing
            ? $connection->id . "\0" . $folder->folder
            : PathNormalizer::onDiskKey($folder->local);
    }

    /** A root folder's name as a library name: `tv` reads TV and `kids-movies` reads Kids Movies. */
    private static function folderName(string $folder): string
    {
        $words = trim((string) preg_replace('/[\s._-]+/', ' ', $folder));
        if ($words === '') {
            return 'Library';
        }

        return strlen($words) <= 3 ? strtoupper($words) : ucwords($words);
    }

    /** `$name`, or `$name 2` and up when a configured or planned library has it. */
    private function uniqueName(string $name): string
    {
        $name = $name === '' ? 'Library' : $name;
        $taken = array_map(mb_strtolower(...), $this->names);
        $candidate = $name;
        for ($number = 2; in_array(mb_strtolower($candidate), $taken, true); $number++) {
            $candidate = $name . ' ' . $number;
        }
        $this->names[] = $candidate;

        return $candidate;
    }
}
