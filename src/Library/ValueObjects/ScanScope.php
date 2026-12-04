<?php

declare(strict_types=1);

namespace App\Library\ValueObjects;

/**
 * The directories and files one scan may walk, plus the configured directories it had to leave
 * out because they are not on disk.
 *
 * A reconcile pass asks which live rows under this scope the walk did not produce, and
 * soft-deletes the answer. When a scope entry is a directory that does not exist, the walk
 * produces nothing under it while the live snapshot still holds every row it ever had, so
 * every file in it reads as vanished. Two situations look identical from there:
 *
 *   1. The folder was deleted, and soft-deleting its rows is correct.
 *   2. The mount is offline, or the path belongs to another machine, as when a Linux
 *      `config.json` is opened on Windows, and soft-deleting its rows destroys the index of an
 *      intact library.
 *
 * Nothing at that path tells the two apart, because a missing root is missing either way, so
 * the scan does not guess from the path. It asks whether the configured library path that owns
 * the entry is on disk, which does separate them:
 *
 *   - The library path is present, lists something, and the entry sits strictly beneath it.
 *     The storage holding this library is mounted and readable and only a folder inside it is
 *     gone. That is a deletion, it is reconciled, and the entry stays in the scope as a
 *     {@see $vanishedDirectories} member.
 *   - The library path is missing or empty, or no configured library owns the entry. An empty
 *     library path is an unmounted mount point. Nothing vouches
 *     for the storage, so the entry is dropped from the scope into
 *     {@see $unavailableDirectories} and its rows never reach the missing-path index.
 *
 * The first case is the scoped scan catching up with what a library-wide scan does. Scanning
 * `//nas/Series` while `//nas/Series/CHINESE/Some Show` has been removed soft-deletes its
 * rows: the walk covers the library, produces nothing under that folder, and the per-path
 * `file_exists()` confirmation in
 * {@see \App\Library\Scanner\ScannedFilePipeline::finalizeMissingFiles()} agrees.
 * Scanning the folder directly is the narrower request, and the library-root anchor makes the
 * two agree while staying the more conservative, because a library-wide scan never checks it.
 *
 * An empty {@see $directories} means unscoped, the whole library, which is what a run-all scan
 * wants, and it does not mean everything was unavailable. The pair is unambiguous only
 * together: `directories === [] && files === []` with a non-empty
 * {@see $unavailableDirectories} is the total-failure case that
 * {@see \App\Library\Scanner\LibraryScanner::scan()} turns into a Result failure, and
 * {@see \App\Library\Scanner\ScanScopeResolver} returns an unscoped scope only when
 * nothing was dropped.
 */
final readonly class ScanScope
{
    /**
     * @param list<string> $directories            Directory scope the scan may walk. Empty means
     *                                             unscoped, the whole library. See the class docblock.
     * @param list<string> $files                  Explicit file scope. A file here may not exist, which
     *                                             is how a `--file` entry gets its row soft-deleted.
     * @param list<UnreachableDirectory> $unavailableDirectories Configured directories that are not
     *                                             directories on disk, each with why not.
     * @param list<string> $vanishedDirectories    Scope entries that are not on disk but whose library
     *                                             path is, which are deletions to reconcile.
     *
     *                                             These are also in {@see $directories}. Reconciling
     *                                             them is keeping them in scope: the slice planner, the
     *                                             live snapshot and the cleanup scope all read
     *                                             `$directories`, and a vanished entry reaches every one
     *                                             of them or its rows are never loaded and never
     *                                             compared. This list holds the same strings again, so
     *                                             the run can say what it did. The walk contributes no
     *                                             files under them, so a reconcile that empties a folder
     *                                             is otherwise indistinguishable from a scan that found
     *                                             nothing.
     * @param bool $coversEveryLibrary Whether the resolved directories cover every configured library path.
     * @param bool $directoriesBecameFiles Whether a configured directory entry is a file in
     *                                             {@see $files}, such as a loose film a watch
     *                                             scan names.
     * @param bool $namedOnlyBelowLibraryRoots Whether the run named its paths and every one lies
     *                                             strictly inside a configured library or work
     *                                             folder path, rather than being one or lying
     *                                             outside them all.
     * @param list<string> $silentShares         Shares mounted inside the scope that stayed silent.
     *                                             The walk does not open them, and their rows are kept.
     * @param bool $walkAsNamed                    Whether the scope is folders a running scan takes
     *                                             in rather than the run's configured scope.
     * @param list<string> $watchedFiles           Files a watcher's events named, whose edge hash the
     *                                             walk reads when they kept their row's size and time.
     * @param bool $directoriesRespelled           Whether a directory is walked under another path than
     *                                             the run named, the path a bind mount's folder is held at.
     * @param array<string, float> $openWaits      The library paths the resolver waited at least
     *                                             {@see \App\Library\Scanner\FileSearch::WAIT_SECONDS}
     *                                             to open, with the seconds it waited for each, which
     *                                             the closing line names with the walk's own waits.
     * @param array<string, LostRootReason> $awayShares The mount points inside the scope where a
     *                                             share belongs and nothing is mounted now, each
     *                                             with why. The walk does not open them, so a file
     *                                             written into a bare mount point is not indexed,
     *                                             and their rows are kept.
     * @param array<string, float> $startWaits     The library paths the scan waited at least
     *                                             {@see \App\Library\Scanner\FileSearch::WAIT_SECONDS}
     *                                             for before it resolved them, with the seconds it
     *                                             waited for each, which the closing line names.
     * @param bool $givenNoPaths                  Whether the run named no folder and no file, so it
     *                                             is a scan of every library, which it stays for the
     *                                             reads from media servers, media managers, and
     *                                             metadata providers when a library path could not
     *                                             be opened and {@see $coversEveryLibrary} is false.
     */
    public function __construct(
        public array $directories = [],
        public array $files = [],
        public array $unavailableDirectories = [],
        public array $vanishedDirectories = [],
        public bool $coversEveryLibrary = false,
        public bool $directoriesBecameFiles = false,
        public bool $namedOnlyBelowLibraryRoots = false,
        public array $silentShares = [],
        public bool $walkAsNamed = false,
        public array $watchedFiles = [],
        public bool $directoriesRespelled = false,
        public array $openWaits = [],
        public array $awayShares = [],
        public array $startWaits = [],
        public bool $givenNoPaths = false,
    ) {}

    /**
     * This scope with the library paths the scan waited for before it resolved them, each with
     * the seconds it waited, which the closing line names.
     *
     * @param array<string, float> $waits
     */
    public function withStartWaits(array $waits): self
    {
        return clone($this, ['startWaits' => $waits]);
    }

    /**
     * This scope with the files a watcher's events named.
     *
     * @param list<string> $files
     */
    public function withWatchedFiles(array $files): self
    {
        return clone($this, ['watchedFiles' => $files]);
    }

    /**
     * The folders inside the scope that the walk lists in their parent and never opens: the
     * shares that stayed silent and the mount points of the shares that are away.
     *
     * @return list<string>
     */
    public function unopenedFolders(): array
    {
        return array_values(array_unique([...$this->silentShares, ...array_map(strval(...), array_keys($this->awayShares))]));
    }

    /** Whether any scope entry is a deleted folder rather than an unreachable root. */
    public function hasVanishedDirectories(): bool
    {
        return $this->vanishedDirectories !== [];
    }

    /** Whether any configured directory had to be dropped from the scope. */
    public function hasUnavailableDirectories(): bool
    {
        return $this->unavailableDirectories !== [];
    }

    /**
     * Whether every configured directory was unavailable, leaving the scan nothing it may
     * safely walk. The presence of dropped directories distinguishes it from an ordinary
     * unscoped run. See the class docblock.
     *
     * A scope of nothing but vanished directories is not this. Those entries are in
     * {@see $directories}, so this is false and the run proceeds, because reconciling them is
     * the job it was given.
     */
    public function isFullyUnavailable(): bool
    {
        return $this->directories === [] && $this->files === [] && $this->hasUnavailableDirectories();
    }

    /**
     * Whether this scope is narrower than the configured one.
     *
     * The reconcile walk has two entry points. {@see \App\Library\Scanner\FileSearch::search()}
     * re-resolves the scope from Config, and `searchScope()` walks what it is handed. Only the
     * second honors a dropped directory, a directory entry resolved to a file, a directory walked
     * under the path the library holds, or folders a running scan takes in, so this tells the
     * pipeline which to use.
     */
    public function isNarrowed(): bool
    {
        return $this->hasUnavailableDirectories() || $this->directoriesBecameFiles || $this->walkAsNamed || $this->directoriesRespelled;
    }
}
