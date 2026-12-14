<?php

declare(strict_types=1);

namespace App\Library\Scanner;

use App\Config\Cli\RunOptions;
use App\Config\LibraryPathMatcher;
use App\Config\LibraryPathSpelling;
use App\Config\Model\Library;
use App\Config\Registry\LibraryRegistry;
use App\Config\SettingsRegistry;
use App\Core\Files\BindMounts;
use App\Core\Files\ConfiguredMounts;
use App\Core\Files\FolderListing;
use App\Core\Files\PathAnswerWait;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogChannel;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\DurationFormatter;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\PathReachability;
use App\Core\Utils\SettingsPath;
use App\Core\Utils\SystemMonotonicClock;
use App\Library\Files\MediaFileScopeRepository;
use App\Library\ValueObjects\LostRootReason;
use App\Library\ValueObjects\ScanScope;
use App\Library\ValueObjects\UnreachableDirectory;

/**
 * Resolves the scope a scan runs against and separates the directories that are on disk from
 * the ones that are not.
 *
 * It is the pre-flight {@see LibraryScanner::scan()} runs before anything is walked. Without
 * it, a scan pointed at a directory that does not exist is indistinguishable from a scan that
 * found nothing: `FileSearch` logs an invalid directory and carries on, the walk produces no
 * files, and the run finishes as a success reporting zero scanned, while the reconcile phase
 * has already loaded every live row under that missing directory and queued them for
 * soft-delete. {@see ScanScope} says why the path alone cannot settle that, and what this asks
 * instead.
 *
 * The scan's roots are the configured directories, the `target_paths` a task was launched with
 * or `--dir` on the CLI. When nothing is configured and the run is library-wide, they are the
 * configured library paths, which is the expansion
 * {@see \App\Library\Scanner\FileSearch::resolveConfiguredScope()} performs for the walk.
 * Resolving it the same way here keeps the pre-flight talking about the directories the scan
 * visits.
 *
 * Files are not checked. A `--file` entry that has vanished from disk is a supported input,
 * and passing it is how a single row gets soft-deleted. See
 * {@see \App\Library\Files\LiveFileSnapshotRepository::getLiveFileSnapshotForScope()}.
 * A missing file is data rather than a fault.
 *
 * A directory that is not on disk is two situations. It lands in one of two places depending
 * on whether the configured library path that owns it is on disk, which
 * {@see vanishedBeneathLiveLibrary()} answers: kept in the scope as a deletion to reconcile, or
 * dropped as storage this machine cannot reach. {@see ScanScope} carries the argument for why
 * that is the question, and why answering it is not a license a library-wide scan lacked.
 *
 * It opens each library path in the scan's own process, after {@see LibraryRootWait} has asked
 * it through a child process. A share that goes silent in between holds the scan in the kernel
 * here, so the library path being opened is written to {@see ScanWalkRecord}, where the
 * background runner reads which share the scan waits for, and a wait of at least
 * {@see FileSearch::WAIT_SECONDS} goes to the closing line in {@see ScanScope::$openWaits}.
 */
final class ScanScopeResolver
{
    /** Why a folder no configured path holds is not scanned while a path of config.json names no folder. */
    private const string REFUSED_PATH_REASON = 'No library path of config.json holds it, and one there names no folder. Correct that path.';

    public function __construct(
        private readonly RunOptions          $runOptions,
        private readonly LibraryRegistry     $libraryRegistry,
        private readonly LoggerInterface     $logger,
        private readonly MediaFileScopeRepository $mediaFileScopeRepository,
        private readonly ShareMountPoints    $shareMounts,
        private readonly float               $silentFolderLimitSeconds = SettingsRegistry::SCAN_SILENT_FOLDER_LIMIT_SECONDS,
        private readonly BindMounts          $bindMounts = new BindMounts(),
        private readonly ?ScanWalkRecord     $walkRecord = null,
        private readonly MonotonicClock      $clock = new SystemMonotonicClock(),
    ) {}

    /**
     * The path a scan of `$canonical` reads: the other path of a folder a bind mount shows a second
     * time inside a library, when the library stores its files there and none under `$canonical`,
     * as the walk keeps it. Otherwise `$canonical`.
     *
     * @param list<Library> $libraries
     */
    private function pathTheLibraryHolds(array $libraries, string $canonical): string
    {
        $other = $this->bindMounts->otherPathOf($canonical);
        if ($other === null || LibraryPathMatcher::match($libraries, $other) === null
            || $this->ledgerHasFilesUnder($canonical) !== false || $this->ledgerHasFilesUnder($other) !== true) {
            return $canonical;
        }
        $held = LibraryPathSpelling::canonicalize($libraries, $other);
        if ($held === false) {
            return $canonical;
        }
        $this->logger->notice(sprintf(
            '"%s" is the same folder as "%s" under another path, so the scan reads "%s", the path the library holds.',
            $canonical,
            $held,
            $held,
        ), LogCategory::forClass(self::class));

        return $held;
    }

    /**
     * Whether `$path` is one of `$folders` or inside one, by spelling alone.
     *
     * @param list<string> $folders
     */
    private static function insideAny(string $path, array $folders): bool
    {
        foreach ($folders as $folder) {
            if (PathNormalizer::isAncestorOrEqualOnDisk($folder, $path)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<string> $silentFolders Roots {@see LibraryRootWait} gave up on. Every entry
     *        inside one is refused before anything opens it, because the first call that does
     *        waits in the kernel for as long as its share is silent.
     * @param list<string> $markedFolders Those of them refused at once because their share was
     *        already marked as not answering, whose entries say so rather than name the wait.
     */
    public function resolve(array $silentFolders = [], array $markedFolders = []): ScanScope
    {
        return $this->resolveScope(
            array_values($this->runOptions->getDirectories()),
            array_values($this->runOptions->getFiles()),
            $this->runOptions->isRunAll(),
            $silentFolders,
            false,
            $markedFolders,
        );
    }

    /**
     * The scope for folders a running scan takes in, checked as {@see resolve()} checks the
     * run's own folders, and walked as named rather than as the run's configured scope.
     *
     * @param list<string> $folders
     * @param list<string> $silentFolders As {@see resolve()} takes them.
     * @param list<string> $markedFolders As {@see resolve()} takes them.
     */
    public function resolveFolders(array $folders, array $silentFolders = [], array $markedFolders = []): ScanScope
    {
        return $this->resolveScope($folders, [], false, $silentFolders, true, $markedFolders);
    }

    /**
     * @param list<string> $configuredDirectories
     * @param list<string> $configuredFiles
     * @param list<string> $silentFolders
     * @param list<string> $markedFolders
     */
    private function resolveScope(
        array $configuredDirectories,
        array $configuredFiles,
        bool  $runAll,
        array $silentFolders,
        bool  $walkAsNamed,
        array $markedFolders = [],
    ): ScanScope {
        // The scope is spelled before anything else. Everything downstream compares it
        // against stored paths, in the live-file snapshot, the start-of-scan dedupe, the
        // cleanup scope and the slice ranges, and those comparisons are byte-wise, because
        // PathNormalizer::prefixRange() is case-sensitive by construction. A scope entry cased
        // the way the user typed it rather than the way config spells the library therefore
        // matches none of the rows it is about to reconcile: the snapshot comes back empty,
        // every already-indexed file classifies as new, and the library is inserted a second
        // time underneath itself.
        //
        // The walk root goes through the same authority, {@see \App\Library\Scanner\FileSearch},
        // so the two cannot disagree. Work folders are in it, because a targeted scan of one
        // reconciles rows stored in its spelling. The library-wide expansion below is not.
        $libraries = $this->libraryRegistry->getLibrariesAndWorkFolders();

        $unavailable = [];
        $files = [];
        $refusesAPath = $this->libraryRegistry->refusesAPath();
        // A file a watcher names can be one another program wrote into the bare mount point of a
        // share that is away, so it is refused as the folder holding it would be.
        $unmountedForFiles = $this->shareMounts->unmountedHolding($this->cleanList($configuredFiles), false, $silentFolders);
        foreach ($this->cleanList($configuredFiles) as $file) {
            if ($refusesAPath && LibraryPathMatcher::match($libraries, $file) === null) {
                $unavailable[] = new UnreachableDirectory($file, self::REFUSED_PATH_REASON);
                continue;
            }
            if (self::insideAny($file, $silentFolders)) {
                $unavailable[] = new UnreachableDirectory($file, $this->silentReason($file, $markedFolders));
                continue;
            }
            $automount = $this->shareMounts->idleAutomountCovering($file);
            if ($automount !== null) {
                $unavailable[] = new UnreachableDirectory($file, self::automountFailedReason($automount));
                continue;
            }
            $fileMountPoint = ConfiguredMounts::deepestCovering(array_keys($unmountedForFiles), $file);
            if ($fileMountPoint !== null) {
                $unavailable[] = new UnreachableDirectory($file, self::notMountedReason($fileMountPoint, $unmountedForFiles[$fileMountPoint], self::pathsOf($libraries)));
                continue;
            }
            $files[] = $this->spellFile($libraries, $file);
        }
        $directories = $this->cleanList($configuredDirectories);

        // Mirrors FileSearch::resolveConfiguredScope(), where a library-wide run with nothing
        // configured walks every configured library path. Without it the pre-flight sees no
        // roots and waves through the run with the most rows to lose.
        $namedOnlyBelowLibraryRoots = self::allBelowLibraryRoots(
            [...$this->cleanList($configuredFiles), ...$directories],
            $libraries,
        );
        $fromLibraries = false;
        if ($directories === [] && $files === [] && $unavailable === [] && $runAll) {
            $directories = $this->cleanList($this->libraryPaths());
            $fromLibraries = true;
        }

        $available = [];
        $vanished = [];
        // Whether a directory entry is scanned as a file, which the configured scope does not say.
        $directoriesBecameFiles = false;
        // Whether a directory is walked under the path the library holds rather than the one named.
        $directoriesRespelled = false;
        $unmounted = $this->shareMounts->unmountedHolding($directories, false, $silentFolders);
        $unmountedPoints = array_keys($unmounted);
        $opening = null;
        $openWaits = [];
        foreach ($directories as $directory) {
            $this->noteOpened($opening, $openWaits);
            $opening = $this->beginOpening($libraries, $directory);
            // The database keeps the paths of a library whose own path names no folder. Walked, each
            // of their files is one no library owns.
            if ($refusesAPath && LibraryPathMatcher::match($libraries, $directory) === null) {
                $unavailable[] = new UnreachableDirectory($directory, self::REFUSED_PATH_REASON);
                continue;
            }
            if (self::insideAny($directory, $silentFolders)) {
                $unavailable[] = new UnreachableDirectory($directory, $this->silentReason($directory, $markedFolders));
                continue;
            }
            // The root wait asked every folder, which mounted any automounted share holding it.
            // A point still idle is a share that failed to mount, and each further question
            // would ask systemd for another mount. Five failed starts in 10 s stop the
            // automount, and the share then stays away after its server returns. Measured on
            // Debian 13 on 2026-11-11: the checks below asked six times in one second.
            $automount = $this->shareMounts->idleAutomountCovering($directory);
            if ($automount !== null) {
                $unavailable[] = new UnreachableDirectory($directory, self::automountFailedReason($automount));
                continue;
            }
            $canonical = LibraryPathSpelling::canonicalize($libraries, $directory);
            if ($canonical !== false) {
                $held = $this->pathTheLibraryHolds($libraries, $canonical);
                $directoriesRespelled = $directoriesRespelled || $held !== $canonical;
                $canonical = $held;
            }
            // A share leaves its mount point behind when it unmounts, and another program can
            // write into that folder meanwhile. The folder then vouches for every deletion
            // beneath it, so /etc/fstab and the record of mounts earlier scans saw are asked
            // first. An fstab point that still holds its indexed files is walked. See
            // ShareMountPoints.
            $mountPoint = ConfiguredMounts::deepestCovering($unmountedPoints, $canonical !== false ? $canonical : $directory);
            if ($mountPoint !== null) {
                $unavailable[] = new UnreachableDirectory($directory, self::notMountedReason($mountPoint, $unmounted[$mountPoint], self::pathsOf($libraries)));
                continue;
            }
            // A target that is a file on disk is scanned as that one file, because a loose film
            // is its own title path and the folder holding it is the library root, which a
            // watch scan would otherwise walk whole for one film. It is decided here, after the
            // folders have answered, because asking a silent share holds the call in the kernel.
            if ($canonical !== false && is_file(WindowsLongPath::forPhp($canonical))) {
                $files[] = $this->spellFile($libraries, $directory);
                $directoriesBecameFiles = true;
                continue;
            }
            // A mount point a Mac leaves behind while a share unmounts is a folder, but nothing
            // is mounted there, so it is refused as missing below rather than walked.
            if ($canonical !== false && is_dir($canonical) && !PathReachability::isEmptyMacMountPoint($canonical)) {
                // Being on disk is not the same as holding the library. A mount point whose
                // mount is gone is an ordinary empty directory: `is_dir()` says yes, the walk
                // offers no files, and every row indexed beneath it reconciles as missing. A
                // library root emptied that way took a 12-file library to 12 missing and 0
                // live with nothing logged above info, which is the ending the absent root one
                // line down is refused for.
                //
                // Both conditions are needed. Empty alone is a legitimate state, a library the
                // user has not filled yet, so it becomes evidence only when this database says
                // the directory used to hold something. That pairing is also what keeps it
                // affordable, because the ledger is asked only about a root that came back
                // empty, so a root holding files pays one readdir that stops at the first
                // entry.
                if ($this->isEmptyDirectory($canonical)) {
                    $ledger = $this->ledgerHasFilesUnder($canonical);
                    if ($ledger === null) {
                        $unavailable[] = new UnreachableDirectory(
                            $directory,
                            'The folder is there but empty, and the database could not be asked'
                            . ' whether files are indexed under it. Nothing indexed there was'
                            . ' treated as deleted. Check the log for the read failure.',
                        );
                        continue;
                    }
                    if ($ledger && $this->emptiedBeneathLiveLibrary($libraries, $canonical)) {
                        $this->logger->notice(
                            $canonical . ' is empty, and the library path holding it is not.'
                            . ' Treating it as an emptied folder and reconciling the files indexed under it.',
                            LogCategory::forClass(self::class),
                        );
                        $available[] = $canonical;
                        continue;
                    }
                    if ($ledger) {
                        $unavailable[] = new UnreachableDirectory($directory, $this->shareMounts->isOnMountedShare($canonical)
                            // A Linux SMB mount whose server stopped answering opens and lists
                            // nothing with no error, so the share is mounted and silent.
                            ? 'The folder is on a network share that is mounted, but the share lists nothing, and this library'
                                . ' has files indexed under it. That is what a share looks like when its server stops answering,'
                                . ' so nothing indexed there was treated as deleted. Scan again once the share answers. If you'
                                . ' really did empty it, remove the path in ' . SettingsPath::Libraries->value . ' or purge its scanned data there.'
                            : 'The folder is there but empty, and this library has files indexed under it.'
                                . ' That is what a drive or network share looks like when it is not mounted,'
                                . ' so nothing indexed there was treated as deleted. If you really did empty'
                                . ' it, remove the path in ' . SettingsPath::Libraries->value . ' or purge its scanned data there.');
                        continue;
                    }
                }

                $available[] = $canonical;
                continue;
            }

            // Not on disk, which is two situations that the owning library path tells apart.
            // See ScanScope for the argument.
            $deleted = $this->vanishedBeneathLiveLibrary($libraries, $directory);
            if ($deleted !== null && $this->wasIndexedFile($deleted)) {
                // A loose film is its own title path, so a watch scan names the film. Gone, it
                // is a scope file, which soft-deletes its one row, rather than a folder.
                $files[] = $deleted;
                $directoriesBecameFiles = true;
                continue;
            }
            if ($deleted !== null) {
                $available[] = $deleted;
                $vanished[] = $deleted;
                $this->logger->verbose(
                    $deleted . ' is not on disk, but its library path is.'
                    . ' Treating it as a deleted folder and reconciling the files indexed under it.',
                    LogCategory::forClass(self::class),
                );
                continue;
            }
            // Reported in the spelling the user gave rather than a resolved one, because a
            // person reads this list while checking their config against their mounts.
            //
            // The reason is worked out here, at the moment the directory is refused, and
            // travels with it. PathReachability is the single authority for that question, the
            // one the settings page uses while a path is typed and the boot validator uses to
            // warn, so a scan cannot explain a dead mount differently from the form that let
            // the user save it. It is probed with whatever was tried: a canonical spelling
            // when there was one, and the raw path when canonicalization failed.
            $unavailable[] = new UnreachableDirectory(
                $directory,
                $this->emptyLibraryPathAbove($libraries, $directory)
                    ?? ($this->shareMounts->isShareMountPoint($directory) ? PathReachability::unansweredMessage() : null)
                    ?? PathReachability::explain($canonical !== false ? $canonical : $directory),
            );
        }

        $this->noteOpened($opening, $openWaits);
        if ($opening !== null) {
            $this->walkRecord?->leave();
        }

        foreach ($unavailable as $directory) {
            $this->logger->debug('Configured scan folder is not on disk: ' . $directory->describe(), LogCategory::forClass(self::class));
        }

        // An untouched library-wide run stays unscoped. Handing back the expanded library
        // paths would change what the scan reconciles, because an unscoped snapshot covers
        // every live row including rows outside every configured library path, and those rows
        // would stop being reconciled the moment this resolver named the scope. The expansion
        // is worth its cost only when it removes something.
        $coversEveryLibrary = $this->coversEveryLibrary($available);
        $silentShares = $this->silentSharesInside($silentFolders);
        // A share mounted inside a folder the scan walks leaves its mount point behind when it
        // unmounts, and the walk would enter that folder and index what another program wrote
        // there. The walk leaves each such point unopened, and its rows are kept. See
        // ShareMountPoints::unmountedInside().
        $awayShares = $this->shareMounts->unmountedInside(array_values(array_diff($available, $vanished)), $silentFolders);
        if ($fromLibraries && $unavailable === []) {
            return new ScanScope([], $files, [], coversEveryLibrary: $coversEveryLibrary, silentShares: $silentShares, openWaits: $openWaits, awayShares: $awayShares, givenNoPaths: true);
        }

        return new ScanScope(
            $available,
            $files,
            $unavailable,
            $vanished,
            $coversEveryLibrary,
            $directoriesBecameFiles,
            $namedOnlyBelowLibraryRoots,
            $silentShares,
            $walkAsNamed,
            directoriesRespelled: $directoriesRespelled,
            openWaits: $openWaits,
            awayShares: $awayShares,
            givenNoPaths: $fromLibraries,
        );
    }

    /**
     * Names the library path that holds `$directory` as the one the scan is opening, and returns
     * it with the time the opening began.
     *
     * @param list<Library> $libraries
     * @return array{path: string, at: float}
     */
    private function beginOpening(array $libraries, string $directory): array
    {
        $path = LibraryPathMatcher::match($libraries, $directory)->path ?? $directory;
        $this->walkRecord?->enter($path);

        return ['path' => $path, 'at' => $this->clock->now()];
    }

    /**
     * Counts an opening that took at least {@see FileSearch::WAIT_SECONDS} as a wait for its
     * library path, and logs it, because the scan could say nothing while the share was silent.
     *
     * @param array{path: string, at: float}|null $opening
     * @param array<string, float> $openWaits
     */
    private function noteOpened(?array $opening, array &$openWaits): void
    {
        if ($opening === null) {
            return;
        }
        $pause = $this->clock->now() - $opening['at'];
        if ($pause < FileSearch::WAIT_SECONDS) {
            return;
        }
        $openWaits[$opening['path']] = ($openWaits[$opening['path']] ?? 0.0) + $pause;
        $this->logger->notice(sprintf(
            'The scan waited %s for %s to answer before it walked it, and went on once it did.',
            DurationFormatter::words((int) round($pause)),
            LogText::path($opening['path']),
        ), LogChannel::LIBRARY_SCAN);
    }

    /**
     * Whether `$paths` is not empty and each lies strictly inside a configured library or work
     * folder path. A path that is one of them, or lies outside them all, makes it false.
     *
     * @param list<string> $paths
     * @param iterable<\App\Config\Model\Library> $libraries
     */
    private static function allBelowLibraryRoots(array $paths, iterable $libraries): bool
    {
        foreach ($paths as $path) {
            $owner = LibraryPathMatcher::match($libraries, $path);
            if ($owner === null || PathNormalizer::equalsOnDisk($owner->path, $path)) {
                return false;
            }
        }

        return $paths !== [];
    }


    /**
     * The shares mounted strictly inside the folders this run opens, which a scan asks through
     * {@see LibraryRootWait} with its roots. The walk opens them in its own process, so one that
     * stopped answering would hold the walk until the client gave up on it. Measured on macOS 27
     * on 2026-11-11, a dropped SMB share inside a library held a scan for 422 to 560 s, until
     * macOS unmounted it.
     *
     * @param list<string> $roots From {@see roots()}.
     * @return list<string>
     */
    public function sharesMountedInside(array $roots): array
    {
        return $this->shareMounts->sharesMountedInside($roots);
    }

    /**
     * Why a folder the root wait gave up on was refused: its share was already marked as not
     * answering, or it stayed silent for the whole wait.
     *
     * @param list<string> $markedFolders
     */
    private function silentReason(string $path, array $markedFolders): string
    {
        return self::insideAny($path, $markedFolders)
            ? LibraryRootWait::MARKED_REASON
            : PathAnswerWait::givenUpReason($path, $this->silentFolderLimitSeconds);
    }

    /**
     * The silent folders that are shares inside a root this run opens, rather than a root itself.
     *
     * @param list<string> $silentFolders
     * @return list<string>
     */
    private function silentSharesInside(array $silentFolders): array
    {
        $roots = array_map(PathNormalizer::normalize(...), $this->roots());

        return array_values(array_filter($silentFolders, static function (string $folder) use ($roots): bool {
            $folder = PathNormalizer::normalize($folder);
            foreach ($roots as $root) {
                if ($root !== $folder && PathNormalizer::isAncestorOrEqualOnDisk($root, $folder)) {
                    return true;
                }
            }

            return false;
        }));
    }

    /**
     * Every library path must be inside a resolved directory. Work folders do not count as libraries.
     *
     * @param list<string> $directories
     */
    private function coversEveryLibrary(array $directories): bool
    {
        $libraryPaths = $this->libraryPaths();
        if ($libraryPaths === []) {
            return false;
        }

        foreach ($libraryPaths as $path) {
            $covered = false;
            foreach ($directories as $directory) {
                if (PathNormalizer::isAncestorOrEqualOnDisk($directory, $path)) {
                    $covered = true;
                    break;
                }
            }
            if (!$covered) {
                return false;
            }
        }

        return true;
    }

    /**
     * The folders {@see resolve()} is about to open, as the run names them, without touching
     * the filesystem.
     *
     * They are the scope directories, the folders that hold the scope files, or the library
     * paths for a library-wide run, which is the expansion {@see resolve()} makes. A scan asks
     * them through {@see LibraryRootWait} first, because the first call that opens one waits
     * in the kernel for as long as its share is silent.
     *
     * @return list<string>
     */
    public function roots(): array
    {
        $files = $this->cleanList($this->runOptions->getFiles());
        $directories = $this->cleanList($this->runOptions->getDirectories());
        if ($directories === [] && $files === [] && $this->runOptions->isRunAll()) {
            return $this->cleanList($this->libraryPaths());
        }

        $folders = array_map(
            static fn(string $file): string => PathNormalizer::normalize(dirname($file)),
            $files,
        );

        return $this->cleanList([...$directories, ...$folders]);
    }

    /**
     * Whether $directory holds no entries.
     *
     * It reads one entry and stops, because the question is whether anything is here and a
     * root holding a hundred thousand files does not pay to list them. A handle that will not
     * open answers false, because an unopenable directory is the other pre-flight verdict and
     * calling it empty would relabel a permissions fault as a missing mount.
     *
     * `.` and `..` are skipped and nothing else is, so a root holding only the hidden `.tmp/`
     * scratch reads as non-empty and is waved through. That is the conservative direction,
     * because the cost of a false positive here is a scan that stops reconciling real
     * deletions.
     */
    private function isEmptyDirectory(string $directory): bool
    {
        $handle = @opendir($directory);
        if ($handle === false) {
            return false;
        }

        try {
            while (($entry = FolderListing::read($handle)) !== false) {
                if ($entry !== '.' && $entry !== '..') {
                    return false;
                }
            }
        } finally {
            closedir($handle);
        }

        return true;
    }

    /**
     * Whether this database holds live rows under $directory, or null when the read failed.
     *
     * The caller is deciding whether an empty directory may be reconciled, and every row under
     * it is soft-deleted when it may. A read failure is not evidence that the library was
     * emptied on purpose, so it answers null and the directory is refused for this run. The
     * scan then loses an empty directory it had nothing to walk in, where the alternative loses
     * the rows.
     */
    private function ledgerHasFilesUnder(string $directory): ?bool
    {
        $result = $this->mediaFileScopeRepository->hasLiveFilesUnderPath($directory);
        if ($result->isFailure()) {
            $this->logger->error(
                'Could not check indexed files under ' . $directory . ': ' . $result->getMessage()
                . '. Skipping the folder rather than reconciling it.',
                LogCategory::forClass(self::class),
            );

            return null;
        }

        return $result->getValue();
    }

    /**
     * Whether a scope entry gone from disk is stored as a live file. A failed read answers
     * false, and the entry is then reconciled as a deleted folder, whose scope matches its own
     * path too, so the row is still found.
     */
    private function wasIndexedFile(string $path): bool
    {
        $result = $this->mediaFileScopeRepository->isStoredFile($path);
        if ($result->isFailure()) {
            $this->logger->warning(
                'Could not check whether ' . LogText::path($path) . ' is an indexed file: ' . $result->getMessage()
                . '. Reconciling it as a deleted folder.',
                LogCategory::forClass(self::class),
            );

            return false;
        }

        return $result->getValue();
    }

    /**
     * A scope directory that is gone from disk while the library path owning it is still
     * there, which is a deleted folder, spelled the way its rows are stored. It is null for
     * anything that might instead be storage this machine cannot reach.
     *
     * Three cases answer null:
     *
     *  - Something is there. The entry named a file or something else that is not a directory,
     *    which is a typo rather than a deletion. Nothing is gone, so nothing is reconciled, and
     *    the refusal below tells the user what they did wrong rather than scanning nothing.
     *  - No configured library owns it, from a `--dir` for another machine or a path typed
     *    wrong. There is no root to check, so there is no evidence.
     *  - The library path is not on disk or lists nothing, which is the dead mount this refusal
     *    was built for: a share that dropped, or the empty mount point it leaves behind.
     *    It also settles an entry that is itself a library path, because
     *    `LibraryPathMatcher::match()` matches an equal path as well as a descendant and an
     *    equal one reaches this method only by being absent, which this check then finds. A
     *    library root never vouches for itself.
     *
     * The answer is respelled rather than canonicalized, because canonicalize resolves through
     * the filesystem and answers false for a path that is not there. Spelling is not cosmetic:
     * everything downstream compares this string byte-wise against stored rows, as the note at
     * the top of {@see resolve()} says, so an entry left in the caller's casing matches none of
     * the rows it was added to reconcile, the snapshot comes back empty, and the deletion does
     * nothing.
     *
     * @param iterable<\App\Config\Model\Library> $libraries
     */
    private function vanishedBeneathLiveLibrary(iterable $libraries, string $directory): ?string
    {
        $respelled = LibraryPathSpelling::respell($libraries, $directory);
        if (file_exists($respelled)) {
            return null;
        }

        $owner = LibraryPathMatcher::match($libraries, $respelled);
        if ($owner === null) {
            return null;
        }

        // The library path vouches only while it holds entries. An unmounted mount point is an
        // empty directory, and a loose film gone with its share would otherwise read as deleted.
        return self::holdsEntries(PathNormalizer::normalize($owner->path)) ? $respelled : null;
    }

    /**
     * The reason for an entry gone from beneath a library path that is on disk but lists
     * nothing, or null for any other entry. That library path is a mount point with nothing
     * mounted on it, so the entry is not a misspelled name, which is what the general sentence
     * would say about a folder whose parent exists.
     *
     * @param iterable<\App\Config\Model\Library> $libraries
     */
    private function emptyLibraryPathAbove(iterable $libraries, string $entry): ?string
    {
        $owner = LibraryPathMatcher::match($libraries, LibraryPathSpelling::respell($libraries, $entry));
        if ($owner === null) {
            return null;
        }
        $root = PathNormalizer::normalize($owner->path);
        if (PathNormalizer::equalsOnDisk($root, $entry) || !is_dir($root) || self::holdsEntries($root)) {
            return null;
        }

        if ($this->shareMounts->isOnMountedShare($root)) {
            return 'Its library folder ' . $root . ' is on a network share that is mounted, but the share lists nothing,'
                . ' which is what a share looks like when its server stops answering, so nothing indexed there was treated'
                . ' as deleted. Scan again once the share answers. If you really did empty it, remove the path in'
                . ' ' . SettingsPath::Libraries->value . ' or purge its scanned data there.';
        }

        return 'Its library folder ' . $root . ' is there but empty, which is what a drive or network'
            . ' share looks like when it is not mounted, so nothing indexed there was treated as deleted.'
            . ' Scan again once it is mounted. If you really did empty it, remove the path in ' . SettingsPath::Libraries->value
            . ' or purge its scanned data there.';
    }

    /** The reason for an entry beneath an automount point whose share did not mount when asked. */
    private static function automountFailedReason(string $mountPoint): string
    {
        return 'The share mounted on demand at ' . $mountPoint . ' did not mount when the scan asked for it,'
            . ' so nothing indexed there was treated as deleted. Check that its server is up, then scan again.';
    }

    /**
     * The reason for an entry beneath a mount point with nothing mounted on it, naming what says a share belongs there.
     *
     * @param list<string> $libraryPaths every library path, so a recorded point that is one is retired in the settings
     */
    private static function notMountedReason(string $mountPoint, LostRootReason $reason, array $libraryPaths): string
    {
        if ($reason === LostRootReason::RecordedUnmounted) {
            return 'Nothing is mounted at ' . $mountPoint . ', where an earlier scan saw a drive or network share mounted,'
                . ' so nothing indexed there was treated as deleted. Scan again once it is mounted. '
                . LostRootReason::retireAdvice([$mountPoint], [$mountPoint => $reason], $libraryPaths);
        }
        if ($reason === LostRootReason::UnitUnmounted) {
            return 'Nothing is mounted at ' . $mountPoint . ', where a systemd mount unit mounts a drive or network share,'
                . ' so nothing indexed there was treated as deleted. Scan again once it is mounted.'
                . ' If the folder holds the files itself now, remove that unit.';
        }

        return 'Nothing is mounted at ' . $mountPoint . ', where /etc/fstab mounts a drive or network share,'
            . ' so nothing indexed there was treated as deleted. Scan again once it is mounted.'
            . ' If the folder holds the files itself now, remove that line from /etc/fstab.';
    }

    /** Whether a directory opens and lists at least one entry. One that will not open does not. */
    private static function holdsEntries(string $directory): bool
    {
        $handle = @opendir(WindowsLongPath::forPhp($directory));
        if ($handle === false) {
            return false;
        }

        try {
            while (($entry = FolderListing::read($handle)) !== false) {
                if ($entry !== '.' && $entry !== '..') {
                    return true;
                }
            }
        } finally {
            closedir($handle);
        }

        return false;
    }

    /**
     * Whether an empty scope directory is a folder the user emptied inside a library that is
     * still there, rather than storage this machine cannot reach.
     *
     * The empty-directory refusal exists for a mount point whose mount is gone, and that is a
     * library root. A folder strictly beneath a library root that is on disk and holds entries
     * sits on storage that is mounted, so its emptiness is the user's doing, as when a right
     * drag's Move here takes a title folder's only file. Refusing it would leave the rows
     * indexed there unreconcilable, and every table render would queue another refused scan.
     *
     * A library root never vouches for itself, as in {@see vanishedBeneathLiveLibrary()}. A
     * separate mount nested under a live root is the case this cannot tell apart, and there it
     * marks the rows missing, which the next scan with the mount back restores.
     *
     * @param iterable<\App\Config\Model\Library> $libraries
     */
    private function emptiedBeneathLiveLibrary(iterable $libraries, string $directory): bool
    {
        $owner = LibraryPathMatcher::match($libraries, $directory);
        if ($owner === null) {
            return false;
        }

        $root = PathNormalizer::normalize($owner->path);
        if (PathNormalizer::equalsOnDisk($root, $directory)) {
            return false;
        }

        return self::holdsEntries($root);
    }

    /**
     * A scope file, spelled the way its row is stored.
     *
     * It is resolved when it is on disk. When it is not, which is a supported input and the way
     * a single vanished row gets soft-deleted, the prefix rule still applies, because that
     * soft-delete is a lookup by exact stored path.
     *
     * @param iterable<\App\Config\Model\Library> $libraries
     */
    private function spellFile(iterable $libraries, string $file): string
    {
        $canonical = LibraryPathSpelling::canonicalize($libraries, $file);

        return $canonical !== false ? $canonical : LibraryPathSpelling::respell($libraries, $file);
    }

    /**
     * Every path of these libraries and work folders.
     *
     * @param list<Library> $libraries
     * @return list<string>
     */
    private static function pathsOf(array $libraries): array
    {
        $paths = [];
        foreach ($libraries as $library) {
            foreach ($library->paths as $libraryPath) {
                $paths[] = $libraryPath->path;
            }
        }

        return $paths;
    }

    /** @return list<string> */
    private function libraryPaths(): array
    {
        $paths = [];
        foreach ($this->libraryRegistry->getLibraries() as $library) {
            foreach ($library->paths as $libraryPath) {
                $paths[] = $libraryPath->path;
            }
        }

        return array_values(array_unique($paths));
    }

    /**
     * @param array<array-key, string> $paths
     * @return list<string>
     */
    private function cleanList(array $paths): array
    {
        $cleaned = [];
        foreach ($paths as $path) {
            if (!PathNormalizer::isBlank($path)) {
                $cleaned[] = $path;
            }
        }

        return array_values(array_unique($cleaned));
    }
}
