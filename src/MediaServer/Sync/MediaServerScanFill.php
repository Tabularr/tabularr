<?php

declare(strict_types=1);

namespace App\MediaServer\Sync;

use App\Core\Utils\PathNormalizer;
use App\MediaServer\MediaServerService;
use App\MediaServer\Support\MediaServerSyncStats;

/**
 * What one scan owes each media server for the libraries it fills, taken before its first
 * media-server phase. See {@see MediaServerLibraryFills}.
 *
 * Every list is per connection, because each server keeps its own record of each library. A
 * library a server settled before this scan is one where its miss waits, and any other library
 * it serves is its first fill. A server owes the live files of the libraries it left unsettled
 * that this scan did not change, and reads beside the scan's own scope the roots of a library it
 * never settled and the title folders of the owed files of a library it left open. A library
 * whose first scan was cut off, and which this scan's walk does not finish, waits: it owes
 * nothing, reads nothing beside the scan's own changes, and its record stays as it was.
 *
 * A server whose pass failed a page keeps the record of the library that page belongs to as it
 * was, so the next scan reads that library again, while the record of every other library the
 * pass read closes as usual. See {@see afterReads()}.
 *
 * A server's first fill of a library closes only when its pass read a server library that lies
 * over that library's folders, which {@see readNothingOf()} tells the settle. A server that lists
 * no library there, as a wrong path mapping does, read nothing of it, so the fill stays open, and
 * {@see MediaServerLibraryFills::close()} counts the scans that read nothing.
 */
final readonly class MediaServerScanFill
{
    /**
     * @param array<int, array<int, true>> $filledBefore library ids each connection settled before this scan
     * @param array<int, list<int>> $owedFileIds the files each connection owes beside the scan's changes
     * @param array<int, list<string>> $scopePaths what each connection reads for its owed files
     * @param bool $taken Whether the scan writes the record, which its settle does. A dry run
     *        does not.
     * @param bool $everyLibrary Whether every library counts as settled, for a scan that could
     *        not read the record or a caller with no scan.
     * @param array<int, list<int>> $closedAtSettle The libraries the settle closes for each
     *        connection besides those of the changed files: those the walk opened and those an
     *        earlier scan left unsettled that this scan read.
     * @param array<int, array{key: string, type: string, libraries: array<int, string>}> $served
     *        the libraries each connection serves, with its config key and type
     * @param array<int, true> $kept the connections whose read failed in a way no library holds,
     *        whose record of every library stays as it was
     * @param array<int, int> $fileLibraries the library of each owed file, by file id
     * @param array<int, list<string>> $libraryRoots the paths of each served library, by library id
     * @param array<int, array<int, true>> $keptLibraries the libraries of each connection whose
     *        read failed a page, whose record stays as it was while the others close
     * @param array<int, array<int, true>> $waiting The libraries each connection has not settled
     *        whose first scan this scan does not finish, which it neither reads nor closes. See
     *        {@see MediaServerLibraryFills::open()}.
     * @param array<int, true>|null $heldWhole The libraries whose every root lies inside the
     *        fence of a scan over selected paths, which are the only ones its settle may close,
     *        or null for a scan of every library, whose settle may close any of them. See
     *        {@see \App\Library\Scanner\ScanFence}.
     * @param array<string, list<string>>|null $readFolders The folders on this machine of the
     *        server libraries each connection's pass read, by config key, see
     *        {@see \App\MediaServer\Support\MediaServerSyncStats::noteReadFolders()}, or null
     *        before the reads, when every library counts as read.
     */
    public function __construct(
        public array $filledBefore,
        public array $owedFileIds = [],
        public array $scopePaths = [],
        public bool $taken = false,
        public bool $everyLibrary = false,
        public array $closedAtSettle = [],
        public array $served = [],
        public array $kept = [],
        public array $fileLibraries = [],
        public array $libraryRoots = [],
        public array $keptLibraries = [],
        public array $waiting = [],
        public ?array $heldWhole = null,
        public ?array $readFolders = null,
    ) {}

    /** A fill that counts every library as settled and owes nothing. */
    public static function everyLibraryFilled(): self
    {
        return new self([], everyLibrary: true);
    }

    public function filledBefore(int $libraryId, int $connectionId): bool
    {
        return $this->everyLibrary || isset($this->filledBefore[$connectionId][$libraryId]);
    }

    /**
     * The files the connection owes beside the scan's changes, less those of a library whose
     * read failed, which the next scan owes again.
     *
     * @return list<int>
     */
    public function owedFor(int $connectionId): array
    {
        if (isset($this->kept[$connectionId])) {
            return [];
        }
        $owed = $this->owedFileIds[$connectionId] ?? [];
        $failed = $this->keptLibraries[$connectionId] ?? [];
        if ($failed === []) {
            return $owed;
        }

        return array_values(array_filter($owed, fn(int $fileId): bool => !isset($failed[$this->fileLibraries[$fileId] ?? 0])));
    }

    public function owesAny(): bool
    {
        foreach (array_keys($this->owedFileIds) as $connectionId) {
            if ($this->owedFor($connectionId) !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the settle closes the record of the library with the connection, which it does
     * unless that read failed or the library reaches outside the fence of a scan over selected
     * paths, whose record stands for titles that scan did not read.
     */
    public function closes(int $libraryId, int $connectionId): bool
    {
        return !isset($this->kept[$connectionId]) && !isset($this->keptLibraries[$connectionId][$libraryId])
            && ($this->heldWhole === null || isset($this->heldWhole[$libraryId]));
    }

    /**
     * Whether the connection's pass read no server library over the library's folders on a fill
     * that is the connection's first of the library, which keeps the fill open. A fill before its
     * reads, a connection whose pass this process did not see, a library the connection settled
     * before, and a library whose paths are not known read as read.
     */
    public function readNothingOf(int $libraryId, int $connectionId): bool
    {
        if ($this->readFolders === null || $this->filledBefore($libraryId, $connectionId)) {
            return false;
        }
        $key = $this->served[$connectionId]['key'] ?? '';
        $roots = $this->libraryRoots[$libraryId] ?? [];
        if ($key === '' || $roots === [] || !array_key_exists($key, $this->readFolders)) {
            return false;
        }
        $folders = $this->readFolders[$key];
        if (in_array(MediaServerSyncStats::EVERY_FOLDER, $folders, true)) {
            return false;
        }

        return !array_any($roots, static fn(string $root): bool => array_any($folders, static fn(string $folder): bool => PathNormalizer::pathsOverlap($root, $folder)));
    }

    /**
     * The paths each connection of the service reads for its owed files, keyed by config key,
     * which a media-server phase adds to that connection's own scope.
     *
     * @return array<string, list<string>>
     */
    public function scopePathsFor(MediaServerService $service): array
    {
        $paths = [];
        foreach ($this->scopePaths as $connectionId => $connectionPaths) {
            $server = $this->served[$connectionId] ?? null;
            if ($server !== null && $connectionPaths !== [] && $server['type'] === $service->value) {
                $paths[$server['key']] = $connectionPaths;
            }
        }

        return $paths;
    }

    /**
     * The config keys of the connections of the service that serve a library.
     *
     * @return list<string>
     */
    public function keysOf(MediaServerService $service): array
    {
        $keys = [];
        foreach ($this->served as $server) {
            if ($server['type'] === $service->value) {
                $keys[] = $server['key'];
            }
        }

        return $keys;
    }

    /**
     * The fill after the scan's reads. A connection in `$failedKeys` keeps the record of each
     * library its failed pages lie in as it was, by `$failedFolders`, and closes the others as
     * usual, so the next scan reads only the library whose read failed and not the whole server.
     * A failed connection with no entry in `$failedFolders` or with a served library whose paths
     * are not known, a connection that had paths of its own to read and is missing from
     * `$readKeys`, and a connection whose type the scan did not read, keep the record of every
     * library as it was: they owe no miss and close no library, so the next scan reads what this
     * one could not.
     *
     * @param list<string> $readKeys config keys of the connections whose passes read every page
     * @param list<string> $failedKeys config keys of the connections a pass failed to read
     * @param list<MediaServerService> $readServices the media server types the scan read
     * @param array<string, list<string>> $failedFolders the folders on this machine of the
     *        libraries whose read failed a page, by config key, for each failed connection whose
     *        every failed page a walk placed in a library
     * @param array<string, list<string>>|null $readFolders the folders on this machine of the
     *        server libraries each connection's pass read, by config key, with an empty list for a
     *        pass that read none, which decide whether a first fill closes, see
     *        {@see readNothingOf()}, or null to count every library as read
     */
    public function afterReads(array $readKeys, array $failedKeys, array $readServices, array $failedFolders = [], ?array $readFolders = null): self
    {
        if ($this->everyLibrary) {
            return $this;
        }
        $read = array_fill_keys($readKeys, true);
        $failed = array_fill_keys($failedKeys, true);
        $types = array_fill_keys(array_map(static fn(MediaServerService $service): string => $service->value, $readServices), true);
        $kept = $this->kept;
        $keptLibraries = $this->keptLibraries;
        foreach ($this->served as $connectionId => $server) {
            $ownPaths = ($this->scopePaths[$connectionId] ?? []) !== [];
            if (!isset($types[$server['type']]) || ($ownPaths && !isset($read[$server['key']]) && !isset($failed[$server['key']]))) {
                $kept[$connectionId] = true;
                continue;
            }
            if (!isset($failed[$server['key']])) {
                continue;
            }
            $libraries = $this->librariesUnder(array_keys($server['libraries']), $failedFolders[$server['key']] ?? null);
            if ($libraries === null) {
                $kept[$connectionId] = true;
                continue;
            }
            foreach ($libraries as $libraryId) {
                $keptLibraries[$connectionId][$libraryId] = true;
            }
        }

        return new self(
            $this->filledBefore,
            $this->owedFileIds,
            $this->scopePaths,
            $this->taken,
            false,
            $this->closedAtSettle,
            $this->served,
            $kept,
            $this->fileLibraries,
            $this->libraryRoots,
            $keptLibraries,
            $this->waiting,
            $this->heldWhole,
            $readFolders,
        );
    }

    /**
     * The libraries of `$libraryIds` with a path that is one of `$folders`, lies inside one, or
     * holds one, or null when the folders are not known or the paths of one of the libraries are
     * not, because then no library can be told apart from the others.
     *
     * @param list<int> $libraryIds
     * @param list<string>|null $folders
     * @return list<int>|null
     */
    private function librariesUnder(array $libraryIds, ?array $folders): ?array
    {
        if ($folders === null) {
            return null;
        }
        $under = [];
        foreach ($libraryIds as $libraryId) {
            $roots = $this->libraryRoots[$libraryId] ?? [];
            if ($roots === []) {
                return null;
            }
            if (array_any($roots, static fn(string $root): bool => array_any($folders, static fn(string $folder): bool => PathNormalizer::pathsOverlap($root, $folder)))) {
                $under[] = $libraryId;
            }
        }

        return $under;
    }
}
