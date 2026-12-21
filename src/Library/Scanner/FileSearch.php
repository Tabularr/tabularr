<?php

declare(strict_types=1);

namespace App\Library\Scanner;

use App\Config\Cli\NamedFilePages;
use App\Config\Cli\RunOptions;
use App\Config\LibraryPathMatcher;
use App\Config\LibraryPathSpelling;
use App\Config\Model\Library;
use App\Config\Registry\LibraryRegistry;
use App\Core\Files\FilesystemLink;
use App\Core\Files\FolderListing;
use App\Core\Files\TempDirectoryNames;
use App\Core\Files\TrashDirectoryNames;
use App\Core\Logging\LogChannel;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\DurationFormatter;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\SystemMonotonicClock;
use App\Core\Utils\UnicodeLower;
use App\Library\Exclusions\FileFilter;
use App\Library\Exclusions\ScanExclusionPolicyFactory;
use App\Library\Exclusions\SystemFolderNames;
use App\Library\Paths\LinkedFolderTargets;
use App\Nfo\Scan\NfoReadingPaths;
use App\Nfo\Scan\NfoStorage;
use FilesystemIterator;

class FileSearch
{
    /**
     * How many files the walk sees between progress ticks.
     *
     * The walk is one uninterrupted call that can run for many minutes on a large library,
     * and it is the first thing a scan does, so a working scan opens with the longest
     * frozen stretch it will ever have. Ticking proves it is alive, and 500 keeps the
     * callback unmeasurable against a `stat()` per file.
     */
    private const int WALK_PROGRESS_EVERY = 500;

    /**
     * The shortest pause between two entries of a walk that counts as waiting for the share, in
     * seconds. A share that answers slowly keeps each pause to a few seconds, measured with 3 s
     * added to every packet on 2026-11-27, and a cut holds one pause for as long as it lasts.
     */
    public const float WAIT_SECONDS = 10.0;

    /** @var string[] */
    private array $files = [];
    private int $totalFiles = 0;
    private int $scopeFileCount = 0;

    /** @var array<string, string> */
    private array $unseenFiles = [];

    /** @var array<string, string> The unseen explicit files that nothing is at, as they were given. */
    private array $missingFiles = [];

    /**
     * Directories the walk could not open, in the order it met them.
     *
     * They are collected rather than thrown. A NAS holds shares owned by different users,
     * so one directory this service account cannot read is its normal state rather than an
     * emergency. It is also not nothing: a walk that swallowed it would report a clean scan
     * over a library it only partly saw. The walk continues and the caller is handed the
     * list to say so.
     *
     * @var string[]
     */
    private array $unreadableDirectories = [];

    /**
     * Whether the caller reports the unreadable directories itself. The library scan does,
     * once it knows which of them lie on a share that stopped answering, so the walk logs
     * each one only at debug.
     */
    private bool $callerReportsUnreadable = false;

    /**
     * Sibling directory entries the walk read as one directory it had already seen, keyed by
     * the spelling it skipped and valued by the spelling it indexed.
     *
     * A mount that folds case answers a readdir with one of the two names and every later
     * question with whichever file it finds, so a library holding `56 Days` and `56 days` is
     * listed twice, walked twice and indexed twice: one directory's files enter the library
     * under two titles, and the other directory's files are unreachable under any name. It is
     * the largest single loss the unmanicured lab matrix measured.
     *
     * The test is the filesystem's own answer rather than the operating system's. Two sibling
     * entries whose names fold equal and whose listings are byte-identical and non-empty are
     * one directory the mount is showing twice, because a case-sensitive filesystem holding two
     * real directories of those names would have to hold two identical non-empty listings for
     * this to be wrong, and that is a copy rather than a collision. Nothing here asks
     * `HostPlatform`: a case-sensitive mount on Windows and a case-folding mount on Linux both
     * answer correctly, and the operating system is not the question.
     *
     * Empty is excluded because two empty directories legitimately share an empty listing, and
     * indexing neither would be worse than indexing both: there is nothing in either to lose.
     *
     * @var array<string, string>
     */
    private array $collidedDirectories = [];

    /**
     * The directory prefixes the walk is stepping over, because they collided above.
     *
     * The walk still descends into a collided directory, as it does into an output temp
     * directory, and the files it yields are dropped here.
     *
     * @var list<string>
     */
    private array $collidedPrefixes = [];

    /**
     * The output temp directories this walk pruned.
     *
     * They are noted and never acted on. This class finds files, and what to do about an
     * abandoned one belongs to {@see \App\Core\Files\OrphanedOutputTempSweeper}. Recording
     * them costs a string per directory and saves the sweeper a walk of the library.
     *
     * @var list<string>
     */
    private array $outputTempDirectories = [];

    /**
     * Shares the scan found silent before the walk, normalized. See {@see skipSilentFolders()}.
     *
     * @var list<string>
     */
    private array $silentFolders = [];

    /**
     * The linked folders this walk entered, each stored path mapped to its target.
     *
     * @var array<string, string>
     */
    private array $followedLinks = [];

    /**
     * The entered link of each target this walk followed, keyed by the target's on-disk key.
     *
     * @var array<string, string>
     */
    private array $followedTargets = [];

    /**
     * Symbolic links this walk met whose target is gone, in the stored spelling.
     *
     * @var list<string>
     */
    private array $danglingLinks = [];

    /**
     * The folders whose NFO files this walk notes, or null when it notes none. A noted file is one
     * the walk lists, whatever Files to Skip says of it, because the reader of it is not a task.
     */
    private ?NfoReadingPaths $nfoPaths = null;

    /** @var array<string, array{size: int, mtime: int, link: bool}> The NFO files this walk noted. */
    private array $nfoFiles = [];

    /**
     * Whether the library already stores a live file below a folder, asked when the walk meets one
     * folder under two paths so it keeps the path the library holds. Null keeps the first path.
     *
     * @var (\Closure(string): bool)|null
     */
    private ?\Closure $holdsIndexedFiles = null;

    /** Where a linked folder's target is indexed, built when the walk meets its first link. */
    private ?LinkedFolderTargets $linkTargets = null;

    /**
     * Where a batch run's walk hands each file it accepts, in place of keeping it, or null for a
     * walk that keeps its files. See {@see searchInto()}. A named file read by pages that the
     * run's filter refuses is handed on as not accepted, so the run counts it in its scope.
     *
     * @var (\Closure(string, bool): void)|null
     */
    private ?\Closure $sink = null;

    /**
     * The on-disk keys of the folders the run names, while a walk hands its files on, so a named
     * folder inside another named folder is walked once, as its own root. See {@see searchInto()}.
     *
     * @var array<string, true>
     */
    private array $rootKeys = [];

    /**
     * The folders the last walk that handed its files on failed to open, which it may have handed
     * on as files. See {@see takeUnopenedFolders()}.
     *
     * @var list<string>
     */
    private array $unopenedFolders = [];

    /**
     * The seconds the walk waited for each library path to answer, kept across the walks of one
     * scan's slices until {@see takeWaits()} reads them.
     *
     * @var array<string, float>
     */
    private array $waits = [];

    /** The library path the walk is in, which a pause is counted against. */
    private string $walkingIn = '';

    /**
     * The library paths this scan's walks gave up on, because the walk waited long in them and
     * {@see WalkSilenceCheck} then found their server silent for its limit. Every later
     * walk of the scan passes them by, and {@see takeGivenUpRoots()} hands them to the scan,
     * which keeps their rows.
     *
     * @var list<string>
     */
    private array $givenUpRoots = [];

    /**
     * Folders that failed to open while their library path was silent, which the walk opens again
     * once the path answers, each once.
     *
     * @var list<string>
     */
    private array $retryFolders = [];

    /** @var array<string, true> The folders already opened again. */
    private array $retried = [];

    /**
     * Every folder this walk failed to open, including those it later passed by or opened again,
     * which is never a file whatever its failed stat made it look like. See
     * {@see withoutUnopenedFolders()}.
     *
     * @var list<string>
     */
    private array $failedOpens = [];

    /** @var (\Closure(string): void)|null Receives the waiting line while a library path is checked. */
    private ?\Closure $onWaitMessage = null;

    /** When the walk last moved on, by the monotonic clock, or null before it starts. */
    private ?float $lastStep = null;

    private readonly MonotonicClock $clock;

    /**
     * What makes two directory paths the same folder, or null when the filesystem cannot say.
     *
     * @var \Closure(string): ?string
     */
    private readonly \Closure $directoryIdentity;

    /**
     * @param (\Closure(string): ?string)|null $directoryIdentity Defaults to the device and
     *        inode `stat()` reports. A test supplies one, because a test cannot make a share
     *        present a symlink loop as real folders.
     * @param ?ScanWalkRecord $walkRecord Where the walk writes the library path it is in, for the
     *        background runner, or null to write nothing. The container passes the data root's.
     * @param ?MonotonicClock $clock Times the pauses of the walk, the system clock when null.
     * @param ?WalkSilenceCheck $silenceCheck Asks whether a library path answers once a folder in
     *        the walk waited long in it, or null to ask nothing.
     */
    public function __construct(
        private readonly LoggerInterface                    $logger,
        private readonly RunOptions                         $runOptions,
        private readonly LibraryRegistry                    $libraryRegistry,
        private readonly ScanExclusionPolicyFactory $exclusionPolicyFactory,
        ?\Closure                                  $directoryIdentity = null,
        private readonly ?ScanWalkRecord            $walkRecord = null,
        ?MonotonicClock                            $clock = null,
        private readonly ?WalkSilenceCheck          $silenceCheck = null,
    ) {
        $this->directoryIdentity = $directoryIdentity ?? self::statIdentity(...);
        $this->clock = $clock ?? new SystemMonotonicClock();
    }

    /**
     * @param (callable(int): void)|null $onProgress Called every
     *        {@see WALK_PROGRESS_EVERY} files with the running count of files seen.
     *        It is a plain callable rather than a
     *        {@see \App\Core\Progress\WorkProgressListener}, because a walk has no total to
     *        report against and no percent to compute, and the caller owns the wording of
     *        the line it is ticking; the reconcile phase prefixes its slice number. Handing
     *        the listener down would let a file walk overwrite the scan's whole progress
     *        message.
     * @param bool $callerReportsUnreadable The caller reads {@see getUnreadableDirectories()}
     *        and warns about them, so the walk does not.
     * @param (\Closure(string): bool)|null $holdsIndexedFiles See {@see $holdsIndexedFiles}.
     */
    public function search(?callable $onProgress = null, bool $callerReportsUnreadable = false, ?\Closure $holdsIndexedFiles = null): void
    {
        $this->callerReportsUnreadable = $callerReportsUnreadable;
        $this->holdsIndexedFiles = $holdsIndexedFiles;
        // A run that names its files by pages names no other file or folder.
        $pages = $this->runOptions->getNamedFilePages();
        if ($pages !== null) {
            $this->logger->debug('Searching the files the run names by pages.', origin: __METHOD__);
            $this->walk([], [], $onProgress, $pages);

            return;
        }
        [$requestedDirectories, $requestedFiles] = $this->resolveConfiguredScope();
        $this->logger->debug(
            'Searching folders: ' . implode(', ', array_map(LogText::path(...), $requestedDirectories)) . '; explicit files: ' . count($requestedFiles),
            origin: __METHOD__,
        );

        if ($requestedFiles === [] && $requestedDirectories === []) {
            $this->files = [];
            $this->scopeFileCount = 0;
            $this->totalFiles = 0;
            $this->logger->warning('No explicit target files or folders were provided. Use --run-all=true to run across all libraries.');
            return;
        }

        $this->walk($requestedDirectories, $requestedFiles, $onProgress);
    }

    /**
     * Walks the run's scope as {@see search()} does, with the same rules, in the same order, and
     * keeping the same spelling of every path, and hands each file it accepts to `$onFile` as it
     * meets it rather than keeping it, so the walk holds no list of the run's files. The paths come
     * in the walk's order, so the caller sorts them, as search() sorts its list.
     *
     * The walk keeps the named files to leave out a file it meets again inside a named folder. A
     * named folder inside another named folder is walked once, as its own root, and the walk of
     * the outer folder passes it by, so its files come once whatever rule the outer walk would
     * apply to the folder. The folders it failed to open are kept for
     * {@see takeUnopenedFolders()}, because a folder whose stat failed can look like a file.
     *
     * @param \Closure(string, bool): void $onFile Takes each path and whether the run's filter accepts it.
     */
    public function searchInto(\Closure $onFile): void
    {
        $this->sink = $onFile;
        $this->rootKeys = [];
        foreach ($this->resolveConfiguredScope()[0] as $directory) {
            $this->rootKeys[rtrim(PathNormalizer::onDiskKey(PathNormalizer::normalize($directory)), '/')] = true;
        }
        try {
            $this->search();
        } finally {
            $this->sink = null;
            $this->rootKeys = [];
        }
    }

    /**
     * The folders the last {@see searchInto()} walk failed to open, which it may have handed on as
     * files, so the caller takes them back. It forgets them.
     *
     * @return list<string>
     */
    public function takeUnopenedFolders(): array
    {
        $folders = $this->unopenedFolders;
        $this->unopenedFolders = [];

        return $folders;
    }

    /**
     * Walk one explicit scope instead of the configured one.
     *
     * The reconcile phase uses this to walk a library in bounded batches
     * ({@see \App\Library\Scanner\ScanSlicePlanner}) so the path list it holds is
     * proportional to a slice rather than to the whole library. Same iterator, same
     * {@see FileFilter}; only the roots differ.
     *
     * The duplicate guard is per call, which is why slices must not overlap and why the
     * planner drops nested roots. {@see search()} keeps its single-pass behavior, so every
     * other caller is unaffected.
     *
     * @param array<int, string> $directories
     * @param array<int, string> $files
     * @param (callable(int): void)|null $onProgress See {@see search()}.
     * @param bool $callerReportsUnreadable See {@see search()}.
     */
    public function searchScope(array $directories, array $files, ?callable $onProgress = null, bool $callerReportsUnreadable = false, ?\Closure $holdsIndexedFiles = null): void
    {
        $this->callerReportsUnreadable = $callerReportsUnreadable;
        $this->holdsIndexedFiles = $holdsIndexedFiles;
        $this->logger->debug(
            'Searching folders: ' . implode(', ', array_map(LogText::path(...), $directories)) . '; explicit files: ' . count($files),
            origin: __METHOD__,
        );
        $this->walk(
            array_values(array_filter($directories, static fn($path): bool => trim((string) $path) !== '')),
            array_values(array_filter($files, static fn($path): bool => trim((string) $path) !== '')),
            $onProgress,
        );
    }

    /**
     * The scope {@see search()} runs against: the explicitly configured files and
     * directories, or every configured library path when nothing is configured and the run
     * is library-wide. A library-wide run never walks a work folder.
     *
     * It is exposed so a caller that subdivides the scope reads it from here rather than
     * re-deriving the run-all expansion, because two copies of that rule would drift.
     *
     * @return array{0: list<string>, 1: list<string>} [directories, files]
     */
    public function resolveConfiguredScope(): array
    {
        $requestedFiles = array_values(array_filter(
            $this->runOptions->getFiles(),
            static fn($path): bool => trim((string) $path) !== '',
        ));
        $requestedDirectories = array_values(array_filter(
            $this->runOptions->getDirectories(),
            static fn($path): bool => trim((string) $path) !== '',
        ));

        if ($requestedFiles === [] && $requestedDirectories === [] && $this->runOptions->isRunAll()) {
            foreach ($this->libraryRegistry->getLibraries() as $library) {
                foreach ($library->paths as $libraryPath) {
                    $requestedDirectories[] = $libraryPath->path;
                }
            }
            $requestedDirectories = array_values(array_unique($requestedDirectories));
        }

        return [$requestedDirectories, $requestedFiles];
    }

    /**
     * Just the directories half of {@see resolveConfiguredScope()}.
     *
     * It exists so a caller that needs only the roots asks for them rather than indexing a
     * tuple. The reconcile phase records the scope a run visited, which on a run-all scan
     * is resolved here rather than handed in
     * ({@see \App\Library\Models\ScanStats::$walkedRoots}).
     *
     * @return list<string>
     */
    public function resolvedScopeDirectories(): array
    {
        return $this->resolveConfiguredScope()[0];
    }

    /**
     * @param list<string> $requestedDirectories
     * @param list<string> $requestedFiles
     * @param (callable(int): void)|null $onProgress See {@see search()}.
     */
    private function walk(array $requestedDirectories, array $requestedFiles, ?callable $onProgress = null, ?NamedFilePages $pages = null): void
    {
        $this->files = [];
        $seen = [];
        $this->scopeFileCount = 0;
        $this->totalFiles = 0;
        $this->unseenFiles = [];
        $this->missingFiles = [];
        $this->unopenedFolders = [];
        // Per walk, like the counters above. The reconcile phase calls searchScope() once
        // per slice and reads the results per slice, and a list that survived the reset
        // would re-report slice 1's unreadable directory against slice 9.
        $this->unreadableDirectories = [];
        $this->collidedDirectories = [];
        $this->collidedPrefixes = [];
        $this->outputTempDirectories = [];
        $this->nfoFiles = [];
        $this->resetLinks();

        // The libraries and work folders decide how every root below is spelled, because a
        // targeted scan of a work folder stores its rows too, and which dot names are hidden.
        // Read once, because the walk asks per root and this is a config read behind a
        // VersionedCache.
        $libraries = $this->libraryRegistry->getLibrariesAndWorkFolders();
        // Snapshot the include/exclude rules once for the whole run.
        $filter = FileFilter::fromRunOptions($this->runOptions, $this->exclusionPolicyFactory->current(), $this->logger, $libraries);

        // 1. Collect from explicit files.
        foreach ($requestedFiles as $path) {
            $this->collectNamedFile($path, $libraries, $filter, $seen, $onProgress, paged: false);
        }
        // The named files a run reads a page at a time. A walk that hands its files on keeps no
        // map of them, because such a run names no folder that could hold one again, and the
        // run's working table drops a file named twice. A folder among them is walked after them.
        $pagedFolders = [];
        foreach ($pages?->each() ?? [] as $page) {
            foreach ($page as $path) {
                if ($this->collectNamedFile($path, $libraries, $filter, $seen, $onProgress, paged: true)) {
                    $pagedFolders[] = $path;
                }
            }
        }
        $requestedDirectories = [...$requestedDirectories, ...$pagedFolders];

        // 2. Collect from directories.
        //
        // The root's spelling is inherited by every path this walk emits, and therefore by
        // every row the scan stores and every range it scopes by, so it is resolved through
        // LibraryPathSpelling rather than realpath(). A root realpath() had re-cased, from
        // '\\Vboxsvr\z_drive\…' to '\\VBOXSVR\Z_DRIVE\…', gives every discovered file a
        // path no configured library owns, and the walk is then refused one file at a time
        // while the scan reports success. A root the user cased differently, such as a path
        // pasted out of Explorer into the path-scan box, misses every stored row instead
        // and re-inserts the library underneath itself. Both ask whose spelling is
        // authoritative, and it is answered in one place.
        try {
            $this->walkDirectories($requestedDirectories, $libraries, $filter, $seen, $onProgress);
        } finally {
            $this->walkRecord?->leave();
            $this->lastStep = null;
        }

        if ($this->sink !== null) {
            // The files were handed on, so the caller takes back the folders among them and sorts.
            $this->unopenedFolders = array_values([...$this->unreadableDirectories, ...$this->failedOpens]);
        } else {
            $this->files = self::withoutUnopenedFolders($this->files, [...$this->unreadableDirectories, ...$this->failedOpens]);
            sort($this->files);
            $this->totalFiles = count($this->files);
        }
        $this->failedOpens = [];

        // A final tick so the caller's line ends on the real figure rather than the last
        // multiple of the interval. A 12,499-file walk otherwise finishes reporting 12,000
        // and stays there while the next step runs.
        if ($onProgress !== null && $this->scopeFileCount > 0) {
            $onProgress($this->scopeFileCount);
        }

        if ($this->totalFiles === 0) {
            $this->logger->debug('No files matched the criteria.');
        }
    }

    /**
     * Takes one named file into the walk: counted in the run's scope, and kept or handed on when
     * the run's filter accepts it, or listed as not seen, and as missing when nothing is at its
     * path. A name read by pages in a walk that hands its files on leaves `$seen` alone and is
     * handed on as not accepted when the filter refuses it.
     *
     * @param list<Library> $libraries
     * @param array<string, true> $seen
     * @param (callable(int): void)|null $onProgress
     * @return bool Whether the name is a folder, which a run that names its files by pages walks after them.
     */
    private function collectNamedFile(string $path, array $libraries, FileFilter $filter, array &$seen, ?callable $onProgress, bool $paged): bool
    {
        $keepsNoMap = $paged && $this->sink !== null;
        if ($this->insideSilentFolder($path)) {
            $this->unseenFiles[$path] = $path;

            return false;
        }
        $real = self::canonicalFile($libraries, $path);
        if ($real === false) {
            if ($paged && is_dir(WindowsLongPath::forPhp($path))) {
                return true;
            }
            $this->unseenFiles[$path] = $path;
            if (!file_exists(WindowsLongPath::forPhp($path)) && !is_link(WindowsLongPath::forPhp($path))) {
                $this->missingFiles[$path] = $path;
            }

            return false;
        }
        if (!$keepsNoMap) {
            if (isset($seen[$real])) {
                return false;
            }
            $seen[$real] = true;
        }
        $this->scopeFileCount++;
        $this->tickWalkProgress($onProgress);
        if ($this->nfoPaths?->notes($real) === true) {
            $this->noteNfo($real, WindowsLongPath::forPhp($real), is_link(WindowsLongPath::forPhp($real)));
        }
        if ($filter->accepts($real)) {
            $this->keep($real);
        } elseif ($keepsNoMap && $this->sink !== null) {
            ($this->sink)($real, false);
        }

        return false;
    }

    /**
     * Walks each requested directory, the second half of {@see walk()}.
     *
     * Each directory first names the library path that holds it, in {@see ScanWalkRecord} for
     * the background runner and here for {@see noteStep()}, because a walk that meets a share
     * whose server stopped waits inside a kernel call and can say nothing until it answers.
     *
     * @param list<string> $requestedDirectories
     * @param list<Library> $libraries
     * @param array<string, true> $seen
     * @param (callable(int): void)|null $onProgress
     */
    private function walkDirectories(array $requestedDirectories, array $libraries, FileFilter $filter, array &$seen, ?callable $onProgress): void
    {
        // A folder that failed to open while its library path was silent is walked again, as a
        // root of its own, once the path answered. See notePause().
        $queue = $requestedDirectories;
        while ($queue !== []) {
            $dir = array_shift($queue);
            // A slice of a library can be a folder inside a silent share, and its spelling is
            // resolved on disk, so it is passed by before anything asks it.
            if ($this->insideSilentFolder($dir)) {
                continue;
            }
            $this->walkingIn = LibraryPathMatcher::match($libraries, $dir)->path ?? $dir;
            $this->walkRecord?->enter($this->walkingIn);
            $this->lastStep = $this->clock->now();
            $realDir = LibraryPathSpelling::canonicalize($libraries, $dir);
            // A symbolic link whose target is gone keeps the rows below it, as it does when the
            // walk meets it inside a folder. A junction whose target is gone fails to open below.
            // Windows realpath() answers a dangling link's target, so the folder test decides.
            if (is_link(WindowsLongPath::forPhp($dir)) && ($realDir === false || !is_dir(WindowsLongPath::forPhp($dir)))) {
                $this->danglingLinks[] = LibraryPathSpelling::respell($libraries, $dir);
                $this->logger->notice('Not walking ' . LogText::path($dir) . ', because the folder it links to is gone.', LogChannel::LIBRARY_SCAN);
                continue;
            }
            // A notice, because the scope resolver has already reported every root it could
            // not open, and a folder gone below a root is one a delete or a move removed. The
            // scan's closing sentence says what it did about that folder's files.
            if (!$realDir || !(is_dir($realDir) || LongPathDirectoryIterator::isJunction($realDir))) {
                $this->logger->notice('Not walking ' . LogText::path($dir) . ', because it is not a folder on disk.', LogChannel::LIBRARY_SCAN);
                continue;
            }
            // A slice hands a linked folder to the walk as a root, and the walk decides it as it
            // decides one it meets inside a folder. It is decided in the link's own spelling,
            // because canonicalize() answers the target's path when a library holds the target.
            // A configured root that is a link is walked.
            if (LongPathDirectoryIterator::isLinkedFolder(WindowsLongPath::forPhp($dir))) {
                $linkPath = LibraryPathSpelling::respell($libraries, $dir);
                $linkPath = PathNormalizer::equalsOnDisk($linkPath, $realDir) ? $realDir : $linkPath;
                if (!$this->linkTargets($libraries)->isConfiguredRoot($linkPath) && !$this->entersLinkedFolder($linkPath, $libraries)) {
                    continue;
                }
            }

            // A folder of a Windows share is walked in the spelling PHP opens past MAX_PATH,
            // and every path the walk hands on goes back to the stored spelling through
            // $stored, which leaves any other path as it is.
            $stored = WindowsLongPath::fromPhp(...);

            // CATCH_GET_CHILD covers the descent and not this constructor. An unreadable
            // root throws before the iterator exists and would take the walk with it.
            //
            // The failure is caught rather than predicted. `is_executable()` on a directory
            // answers false on Windows whatever its permissions, so using it as a guard
            // here skips every root on a Windows host and walks nothing. The constructor's
            // own verdict is the only portable one.
            try {
                $directoryIterator = LongPathDirectoryIterator::open(
                    $realDir,
                    FilesystemIterator::SKIP_DOTS | FilesystemIterator::UNIX_PATHS,
                );
            } catch (\UnexpectedValueException $exception) {
                $this->unreadableDirectories[] = $realDir;
                // A linked folder gets a notice, because the scan warns about it once per state.
                if (FilesystemLink::isLink($realDir)) {
                    $this->logger->notice('Not walking ' . LogText::path($realDir) . ', because the folder it links to is gone or cannot be read.', LogChannel::LIBRARY_SCAN);
                } elseif ($this->callerReportsUnreadable) {
                    $this->logger->debug('Cannot read folder, skipping its contents: ' . LogText::path($realDir) . ': ' . $exception->getMessage(), LogChannel::LIBRARY_SCAN);
                } else {
                    $this->logger->warning("Cannot read folder, skipping its contents: " . LogText::path($realDir));
                }
                // A slice's root is often a title folder, whose open waits for a silent server
                // as a folder met inside the walk does.
                $this->notePause($this->takePause(), [$realDir]);
                continue;
            }

            // CATCH_GET_CHILD, because without it one unreadable subdirectory ends the
            // whole walk. RecursiveIteratorIterator opens each child directory as it
            // descends, and an unreadable one throws UnexpectedValueException out of the
            // foreach, so a library whose shares have different owners, the normal state of
            // a NAS, loses the scan of every share the service account can read and not
            // just the one it cannot. The flag keeps the walk going, and the iterator records
            // each descent that failed, which reportUnopened() turns into a warning rather
            // than a silent skip.
            // A share that stayed silent before the walk is passed by its path alone. Its
            // stat() and its first listing wait in the kernel for as long as it is silent.
            // A library path given up on during this walk is passed by from then on too.
            $silent = fn(string $walkPath): bool => ($this->silentFolders !== [] || $this->givenUpRoots !== [])
                && $this->insideSilentFolder($stored($walkPath));
            $iterator = new PrunableTreeIterator($directoryIterator, $silent);

            // Per root, because the collision is between siblings and a second root cannot
            // hold a sibling of the first root's entries.
            /** @var array<string, array<string, string>> $foldedSiblings parent => folded name => spelling */
            $foldedSiblings = [];
            /** @var array<string, string> $walkedFolders identity => walk path */
            $walkedFolders = [];
            $walkRoot = $directoryIterator->getPath();
            $rootIdentity = ($this->directoryIdentity)($walkRoot);
            if ($rootIdentity !== null) {
                $walkedFolders[$rootIdentity] = $walkRoot;
            }

            foreach ($iterator as $splFile) {
                /** @var \SplFileInfo $splFile */
                $this->notePause($this->takePause(), $this->reportUnopened($iterator, $stored));
                $walkPath = $splFile->getPathname();
                // The iterator asked whether this entry has children before its library path was
                // given up on, so its descent is refused here, which leaves it unopened.
                if ($silent($walkPath)) {
                    $iterator->pruneChildrenOf($walkPath);
                    continue;
                }
                $isLink = $splFile->isLink();
                // A junction answers isDir() false once it has been lstat()ed, so it is asked for
                // by name. See LongPathDirectoryIterator::isJunction().
                $isLinkedFolder = $isLink ? $splFile->isDir() : LongPathDirectoryIterator::isJunction($walkPath);
                if ($isLinkedFolder || $splFile->isDir()) {
                    // SELF_FIRST emits the directory before its children, so this runs
                    // before the descent that CATCH_GET_CHILD would quietly abandon.
                    $directory = $stored($walkPath);
                    // The app's own output temp directory, pruned here, at the cheapest
                    // place there is. Nothing inside it is ever a library candidate, and a
                    // half-written remux under a real-looking name must not reach the
                    // filter. The read below is what keeps the entries out.
                    if (TempDirectoryNames::isOutputTempDirectory($directory)) {
                        $this->outputTempDirectories[] = $directory;
                        continue;
                    }
                    // A library's trash, pruned the same way. It is not handed to the orphan
                    // sweep with the `.tmp/` directories, because everything in it is a copy
                    // the ledgers own, which only retention or Empty Trash may delete.
                    if (TrashDirectoryNames::isTrashDirectory($directory)) {
                        continue;
                    }
                    // A NAS recycle bin or snapshot, a trash, temp, or transcode folder a person chose,
                    // or a hidden folder inside a title, is never descended. A snapshot holds a copy of
                    // the share, so reading it costs as much as the library and finds nothing the
                    // scan may keep.
                    if (SystemFolderNames::isSystemFolder($splFile->getFilename())
                        || $filter->isAppFolder($directory)
                        || $filter->hidesDirectory($directory)) {
                        $iterator->pruneChildrenOf($walkPath);
                        continue;
                    }
                    // A named folder inside this one is walked as its own root, so a walk that hands
                    // its files on meets its files once.
                    if ($this->rootKeys !== [] && isset($this->rootKeys[rtrim(PathNormalizer::onDiskKey($directory), '/')])) {
                        $iterator->pruneChildrenOf($walkPath);
                        continue;
                    }
                    // A directory the mount is showing twice under two spellings. Asked before
                    // the descent, so the second spelling's files never enter the walk.
                    if ($this->isOneDirectorySeenTwice($walkPath, $foldedSiblings, $stored)) {
                        $this->collidedPrefixes[] = $directory . '/';
                        continue;
                    }
                    if ($isLinkedFolder && !$this->entersLinkedFolder($directory, $libraries)) {
                        $iterator->pruneChildrenOf($walkPath);
                        continue;
                    }

                    // A folder already walked, reached again through a link the share follows,
                    // is not descended again. Below a collided spelling every folder is one
                    // already walked, and those files are dropped below.
                    if (!$this->isUnderCollidedDirectory($directory)
                        && $this->isAFolderAlreadyWalked($walkPath, $walkedFolders, $stored, $seen)) {
                        $iterator->pruneChildrenOf($walkPath);
                    }
                    continue;
                }

                $pathname = $stored($walkPath);
                // A symbolic link whose target is gone is handed on as a file, as before, and
                // the rows below it are kept, because it may have named a folder.
                if ($isLink && !$splFile->isFile()) {
                    $this->danglingLinks[] = $pathname;
                }
                if (isset($seen[$pathname])
                    || TempDirectoryNames::isInsideOutputTemp($pathname)
                    || TrashDirectoryNames::isInsideTrash($pathname)
                    || $this->isUnderCollidedDirectory($pathname)) {
                    continue;
                }

                // A walk that hands its files on keeps only the named files, which are all it can
                // meet twice, because a named folder inside a named one is walked once.
                if ($this->sink === null) {
                    $seen[$pathname] = true;
                }
                $this->scopeFileCount++;
                $this->tickWalkProgress($onProgress);
                if ($this->nfoPaths?->notes($pathname) === true && !$filter->hidesFile($pathname)) {
                    $this->noteNfo($pathname, $walkPath, $isLink);
                }
                if ($filter->accepts($pathname)) {
                    $this->keep($pathname);
                }
            }
            $this->notePause($this->takePause(), $this->reportUnopened($iterator, $stored));
            array_push($queue, ...$this->retryFolders);
            $this->retryFolders = [];
        }
    }

    /**
     * The seconds since the walk last moved on, read from the monotonic clock once an entry,
     * which asks the disk nothing.
     */
    private function takePause(): float
    {
        $now = $this->clock->now();
        $pause = $this->lastStep === null ? 0.0 : $now - $this->lastStep;
        $this->lastStep = $now;

        return $pause;
    }

    /**
     * Counts a pause of at least {@see WAIT_SECONDS} as a wait for the library path the walk is
     * in, and logs it, because the walk could not say so while it waited.
     *
     * The library path's server is then asked whether it answers, with the pause counted toward
     * the limit, because a client of a silent server holds a call until it gives up and may then
     * answer it from its cache, and every folder after it waits again. A path still silent at
     * the limit is given up on: the check logs that the scan goes on without it, the walk passes
     * the rest of it by, and its folders are not reported as unreadable. A path that answers has
     * the folders that failed in the pause opened again, each once, and its silence ends there,
     * so the next pause is asked with its own seconds. The pause clock starts again after the
     * check, whose own wait is part of this pause.
     *
     * @param list<string> $unopened The folders that failed to open since the walk last moved on.
     */
    private function notePause(float $pause, array $unopened): void
    {
        $root = $this->walkingIn;
        if ($pause < self::WAIT_SECONDS || $root === '' || in_array(PathNormalizer::normalize($root), $this->givenUpRoots, true)) {
            return;
        }
        if ($this->silenceCheck !== null) {
            $answer = $this->silenceCheck->ask($root, $pause, $this->onWaitMessage ?? static function (string $message): void {});
            $this->lastStep = $this->clock->now();
            if ($answer['givenUp']) {
                $this->givenUpRoots[] = PathNormalizer::normalize($root);
                $this->unreadableDirectories = array_values(array_filter(
                    $this->unreadableDirectories,
                    static fn(string $directory): bool => !PathNormalizer::isAncestorOrEqualOnDisk($root, $directory),
                ));

                return;
            }
            foreach ($unopened as $folder) {
                if (isset($this->retried[$folder])) {
                    continue;
                }
                $this->retried[$folder] = true;
                $this->retryFolders[] = $folder;
                $this->unreadableDirectories = array_values(array_diff($this->unreadableDirectories, [$folder]));
            }
            $pause += $answer['silentSeconds'];
        }
        $this->waits[$root] = ($this->waits[$root] ?? 0.0) + $pause;
        $this->logger->notice(sprintf(
            'The walk waited %s for %s to answer, and went on once it did.',
            DurationFormatter::words((int) round($pause)),
            $root,
        ), LogChannel::LIBRARY_SCAN);
    }

    /**
     * The library paths this scan's walks gave up on so far because they stayed silent, which the
     * scan keeps the rows of, without forgetting them as {@see takeGivenUpRoots()} does.
     *
     * @return list<string>
     */
    public function givenUpRoots(): array
    {
        return array_values(array_unique($this->givenUpRoots));
    }

    /**
     * The library paths this scan's walks gave up on because they stayed silent, and forgets
     * them and the folders already opened again, so the next scan starts afresh.
     *
     * @return list<string>
     */
    public function takeGivenUpRoots(): array
    {
        $roots = array_values(array_unique($this->givenUpRoots));
        $this->givenUpRoots = [];
        $this->retried = [];

        return $roots;
    }

    /**
     * Has the walk put the waiting line on the scan's progress while it asks whether a library
     * path answers, or put nothing for null. {@see clear()} ends it.
     *
     * @param (\Closure(string): void)|null $onWaitMessage
     */
    public function onWaitMessage(?\Closure $onWaitMessage): void
    {
        $this->onWaitMessage = $onWaitMessage;
    }

    /**
     * The seconds the walks since the last call waited for each library path to answer, and
     * forgets them, so one scan reads the waits of all its slices once.
     *
     * @return array<string, float>
     */
    public function takeWaits(): array
    {
        $waits = $this->waits;
        $this->waits = [];

        return $waits;
    }

    /**
     * The files without the folders the walk could not open. A folder listed on a share that
     * then dropped fails its `stat()`, so `isDir()` answers false and it reaches the file branch
     * before its descent fails. Measured on Windows 11 on 2026-11-11, 121 such folders were
     * counted as unreadable files beside the 390 real ones.
     *
     * @param string[] $files
     * @param string[] $unopened
     * @return list<string>
     */
    public static function withoutUnopenedFolders(array $files, array $unopened): array
    {
        if ($unopened === []) {
            return array_values($files);
        }
        $folders = array_flip($unopened);

        return array_values(array_filter($files, static fn(string $file): bool => !isset($folders[$file])));
    }

    /** Has the next walk note the NFO files of these folders, or none for null. {@see clear()} ends it. */
    public function noteNfoFiles(?NfoReadingPaths $paths): void
    {
        $this->nfoPaths = $paths;
    }

    /**
     * The NFO files the walk noted, by stored path.
     *
     * @return array<string, array{size: int, mtime: int, link: bool}>
     */
    public function getNfoFiles(): array
    {
        return $this->nfoFiles;
    }

    private function noteNfo(string $path, string $walkPath, bool $isLink): void
    {
        // The walk asked this path whether it is a folder, so PHP answers from that stat. It tells a
        // named pipe, a device, and a link to one, which are never opened.
        $stat = @stat($walkPath);
        if ($stat !== false && NfoStorage::isRegular($stat['mode'])) {
            $this->nfoFiles[$path] = ['size' => $stat['size'], 'mtime' => $stat['mtime'], 'link' => $isLink];
        }
    }

    /**
     * Whether this directory is one the mount has already shown under another spelling.
     *
     * The first spelling of a folded pair is indexed and remembered. A later sibling whose name
     * folds to the same key is compared against it, and only two trees that match entry for
     * entry, all the way down, make it the same directory seen again.
     *
     * The comparison is the whole subtree rather than the one listing it used to be, because a
     * listing one level deep is not enough to tell a mount that folds from two directories that
     * do not. `56 Days/Season 1/…` beside `56 days/Season 1/…` is exactly that shape: both list
     * a single `Season 1`, the two `Season 1` folders hold different files, and on a
     * case-sensitive mount they are two shows. Measured in the lab, the shallow question read
     * them as one and dropped ten of eleven files, and the deep one separates them at the first
     * component that differs.
     *
     * {@see UnicodeLower} rather than `strtolower()`, because the names this is for are the ones
     * a person typed, and a byte-wise fold would miss `LÖWE` against `löwe`.
     *
     * It costs nothing at all unless two sibling names fold together, which is rare enough that
     * a library usually pays it never. When they do, it costs one listing per directory of the
     * smaller of the two subtrees, and a true pair is the case where the walk is about to skip
     * that subtree entirely.
     *
     * @param array<string, array<string, string>> $foldedSiblings parent => folded name => spelling
     * @param \Closure(string): string $stored The stored spelling of a walk path.
     */
    private function isOneDirectorySeenTwice(string $directory, array &$foldedSiblings, \Closure $stored): bool
    {
        $parent = dirname($directory);
        $folded = UnicodeLower::lower(basename($directory));
        $first = $foldedSiblings[$parent][$folded] ?? null;

        if ($first === null) {
            $foldedSiblings[$parent][$folded] = $directory;

            return false;
        }

        if (!self::treesMatch($first, $directory)) {
            return false;
        }

        $this->collidedDirectories[$stored($directory)] = $stored($first);
        $this->unreadableDirectories[] = $stored($directory);
        $this->logger->warning(sprintf(
            'This filesystem lists one folder under two spellings, so "%s" is "%s" seen again'
            . ' and its contents were indexed once, under the first spelling.',
            $stored($directory),
            $stored($first),
        ));

        return true;
    }

    /**
     * Whether this directory is a folder the walk has already walked under this root, reached
     * again through a link the filesystem followed.
     *
     * An SMB share follows a symlink by default and presents it as a real folder, so a link to
     * a folder above it is a loop the walk would otherwise descend until the path passed what
     * Windows opens. Two witnesses decide it, because a filesystem may repeat an inode number:
     * the same device and inode, and the same listing.
     *
     * The walk keeps the path the library already stores files under, as with a folder
     * bind-mounted a second time inside a library. When only the second path holds them, what the
     * walk collected under the first is spelled under the second. A folder reached again from
     * inside itself keeps the first, because the walk has not finished it.
     *
     * @param array<string, string> $walkedFolders identity => walk path
     * @param \Closure(string): string $stored The stored spelling of a walk path.
     * @param array<string, true> $seen The walk's collected paths.
     */
    private function isAFolderAlreadyWalked(string $directory, array &$walkedFolders, \Closure $stored, array &$seen): bool
    {
        $identity = ($this->directoryIdentity)($directory);
        if ($identity === null) {
            return false;
        }
        $first = $walkedFolders[$identity] ?? null;
        if ($first === null) {
            $walkedFolders[$identity] = $directory;

            return false;
        }
        $listing = self::listingNames($directory);
        if ($listing === null || $listing !== self::listingNames($first)) {
            return false;
        }

        $kept = $stored($first);
        $other = $stored($directory);
        $holds = $this->holdsIndexedFiles;
        if ($holds !== null && !str_starts_with($other . '/', $kept . '/') && !$holds($kept) && $holds($other)) {
            $this->respellCollected($kept, $other, $seen);
            $walkedFolders[$identity] = $directory;
            [$kept, $other] = [$other, $kept];
        }
        $this->logger->notice(sprintf(
            '"%s" is the same folder as "%s" under another path, so its files are indexed once, under "%s".',
            $other,
            $kept,
            $kept,
        ));

        return true;
    }

    /**
     * Spells every path the walk collected below `$from` below `$to` instead, the same folder
     * under the path the library holds.
     *
     * @param array<string, true> $seen
     */
    private function respellCollected(string $from, string $to, array &$seen): void
    {
        $respell = static fn(string $path): string => str_starts_with($path, $from . '/') ? $to . substr($path, strlen($from)) : $path;
        $this->files = array_map($respell, $this->files);
        $respelled = [];
        foreach (array_keys($seen) as $path) {
            $respelled[$respell((string) $path)] = true;
        }
        $seen = $respelled;
        $nfo = [];
        foreach ($this->nfoFiles as $path => $facts) {
            $nfo[$respell((string) $path)] = $facts;
        }
        $this->nfoFiles = $nfo;
    }

    /**
     * Whether the walk enters the linked folder `$directory`, by docs/LIBRARY_SCAN_CONTRACT.md
     * "A linked folder is walked under one path".
     *
     * | Target | Answer |
     * |---|---|
     * | Gone, or not a folder | Entered, so the descent fails and is reported as unreadable |
     * | Not resolved, as over an SMB share | Entered and recorded, and {@see isAFolderAlreadyWalked()} is the only net |
     * | A folder that holds the link | Pruned as a loop, with a notice |
     * | Inside a library or work folder | Pruned with a notice, because its files are indexed under the library's path |
     * | A folder this walk already entered through another link | Pruned with a warning |
     * | Anywhere else | Entered and recorded |
     *
     * @param list<Library> $libraries
     */
    private function entersLinkedFolder(string $directory, array $libraries): bool
    {
        // The walk's lstat() leaves a junction reading as no folder, so the cache is dropped first.
        clearstatcache();
        $resolved = PathNormalizer::realpathAnyLength($directory);
        if ($resolved === false || !is_dir(WindowsLongPath::forPhp($directory))) {
            return true;
        }

        $target = PathNormalizer::normalize($resolved);
        if (LinkedFolderTargets::isUnresolved($directory, $target)) {
            $this->followedLinks[$directory] = $target;

            return true;
        }

        $parent = PathNormalizer::realpathAnyLength(dirname($directory));
        if ($parent !== false && PathNormalizer::isAncestorOrEqualOnDisk($target, PathNormalizer::normalize($parent))) {
            $this->logger->notice(sprintf(
                'Not entering "%s", because it links to "%s", a folder that holds it.',
                LogText::path($directory),
                LogText::path($target),
            ), LogChannel::LIBRARY_SCAN);

            return false;
        }

        $indexedAs = $this->linkTargets($libraries)->libraryPathOf($target);
        if ($indexedAs !== null) {
            $this->logger->notice(sprintf(
                'Not entering "%s", because it links to a folder inside a library, whose files are indexed under "%s".',
                LogText::path($directory),
                LogText::path($indexedAs),
            ), LogChannel::LIBRARY_SCAN);

            return false;
        }

        $key = PathNormalizer::onDiskKey($target);
        $first = $this->followedTargets[$key] ?? null;
        if ($first !== null) {
            $this->logger->warning(sprintf(
                'Not entering "%s", because it links to "%s", the folder "%s" links to, so its files are indexed once, under "%s".',
                LogText::path($directory),
                LogText::path($target),
                LogText::path($first),
                LogText::path($first),
            ), LogChannel::LIBRARY_SCAN);

            return false;
        }

        $this->followedTargets[$key] = $directory;
        $this->followedLinks[$directory] = $target;

        return true;
    }

    /** @param list<Library> $libraries */
    private function linkTargets(array $libraries): LinkedFolderTargets
    {
        return $this->linkTargets ??= new LinkedFolderTargets($libraries);
    }

    private function resetLinks(): void
    {
        $this->followedLinks = [];
        $this->followedTargets = [];
        $this->danglingLinks = [];
        $this->linkTargets = null;
    }

    /**
     * A directory's entry names, sorted, or null when it cannot be read.
     *
     * @return list<string>|null
     */
    private static function listingNames(string $directory): ?array
    {
        $entries = @FolderListing::scan($directory);
        if ($entries === false) {
            return null;
        }
        $names = array_values(array_diff($entries, ['.', '..']));
        sort($names);

        return $names;
    }

    /**
     * The stored spelling of an explicit file target, or false when it names no file.
     *
     * A symbolic link keeps its own name below its folder's spelling, as the directory walk
     * lists it, so a task handed a link acts on the link rather than on what it points to.
     *
     * @param iterable<\App\Config\Model\Library> $libraries
     */
    private static function canonicalFile(iterable $libraries, string $path): string|false
    {
        if (!is_file(WindowsLongPath::forPhp($path))) {
            return false;
        }
        if (is_link(WindowsLongPath::forPhp($path))) {
            $folder = LibraryPathSpelling::canonicalize($libraries, dirname($path));

            return $folder === false ? false : rtrim($folder, '/') . '/' . basename($path);
        }
        $real = LibraryPathSpelling::canonicalize($libraries, $path);

        return $real !== false && is_file(WindowsLongPath::forPhp($real)) ? $real : false;
    }

    /**
     * A directory's device and inode, or null when the filesystem reports no inode. The stat
     * cache is cleared first, because after an `lstat()` PHP answers a junction's `stat()` with
     * the link's own inode.
     */
    private static function statIdentity(string $directory): ?string
    {
        clearstatcache();
        $stat = @stat($directory);
        if ($stat === false || $stat['ino'] === 0) {
            return null;
        }

        return $stat['dev'] . ':' . $stat['ino'];
    }

    /**
     * Whether two directories present the same tree, entry for entry and byte for byte.
     *
     * It walks the two together and stops at the first component that differs, so the answer
     * for two unrelated directories costs one listing each. Two empty directories are not a
     * match: an empty listing says nothing about what the mount is doing, and the pair could as
     * easily be two folders someone made and has not filled.
     *
     * A file's size is compared as well as its name. Two mounts that fold differ in name at the
     * first file most of the time, and the size is what separates a tree that only looks alike
     * from the same tree read twice, at no extra listing.
     *
     * The descent is iterative rather than recursive, because the pair it is asked about can be
     * a whole library root and a recursion there is a stack the depth of the tree.
     */
    private static function treesMatch(string $first, string $second): bool
    {
        $pending = [''];
        $matchedSomething = false;

        while ($pending !== []) {
            $relative = array_pop($pending);
            $firstEntries = self::listingWithSizes($first . $relative);
            $secondEntries = self::listingWithSizes($second . $relative);

            if ($firstEntries === null || $secondEntries === null || $firstEntries !== $secondEntries) {
                return false;
            }

            foreach ($firstEntries as $name => $size) {
                $matchedSomething = true;
                if ($size === null) {
                    $pending[] = $relative . '/' . $name;
                }
            }
        }

        return $matchedSomething;
    }

    /**
     * A directory's entries by name, each with its size, or null when it cannot be read.
     *
     * A directory entry carries null rather than a size, which is what tells the caller to
     * descend into it and keeps a directory from ever comparing equal to a file of the same
     * name. A size that cannot be read is false, which no size equals. The array is sorted by key, because two readdir calls on one directory need not
     * return the same order and the comparison is about the set rather than the order.
     *
     * @return array<string, int|false|null>|null
     */
    private static function listingWithSizes(string $directory): ?array
    {
        $entries = @FolderListing::scan($directory);
        if ($entries === false) {
            return null;
        }

        $sized = [];
        foreach ($entries as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }

            $path = $directory . '/' . $name;
            $sized[$name] = is_dir($path) ? null : @filesize($path);
        }

        ksort($sized);

        return $sized;
    }

    /** Whether a file lies under a directory the walk decided it had already seen. */
    private function isUnderCollidedDirectory(string $pathname): bool
    {
        foreach ($this->collidedPrefixes as $prefix) {
            if (str_starts_with($pathname, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Records and reports each folder whose descent failed to open since the last call, and
     * returns them.
     *
     * A folder whose contents the walk drops anyway, the output temp, a trash or a spelling
     * seen twice, is not reported, because nothing in it would have been indexed.
     *
     * @param \Closure(string): string $stored The stored spelling of a walk path.
     * @return list<string>
     */
    private function reportUnopened(PrunableTreeIterator $iterator, \Closure $stored): array
    {
        $reported = [];
        foreach ($iterator->takeUnopenedDirectories() as $walkPath) {
            $directory = $stored($walkPath);
            if (TempDirectoryNames::isOutputTempDirectory($directory)
                || TempDirectoryNames::isInsideOutputTemp($directory)
                || TrashDirectoryNames::isTrashDirectory($directory)
                || TrashDirectoryNames::isInsideTrash($directory)
                || $this->isUnderCollidedDirectory($directory . '/')) {
                continue;
            }
            $this->unreadableDirectories[] = $directory;
            $this->failedOpens[] = $directory;
            $this->reportUnreadableDirectory($directory);
            $reported[] = $directory;
        }

        return $reported;
    }

    /**
     * Warns about a folder the walk could not open, unless the caller reports it. A linked
     * folder gets a notice, because the scan warns about it once per state of the link, in
     * {@see ScannedFilePipeline::reportUnopenedLinks()}.
     */
    private function reportUnreadableDirectory(string $directory): void
    {
        if (FilesystemLink::isLink($directory)) {
            $this->logger->notice('Not walking ' . LogText::path($directory) . ', because the folder it links to is gone or cannot be read.', LogChannel::LIBRARY_SCAN);
            return;
        }
        if ($this->callerReportsUnreadable) {
            $this->logger->debug('Cannot read folder, skipping its contents: ' . LogText::path($directory), LogChannel::LIBRARY_SCAN);
            return;
        }
        $this->logger->warning('Cannot read folder, skipping its contents: ' . LogText::path($directory));
    }

    /** @param (callable(int): void)|null $onProgress */
    private function tickWalkProgress(?callable $onProgress): void
    {
        if ($onProgress !== null && $this->scopeFileCount % self::WALK_PROGRESS_EVERY === 0) {
            $onProgress($this->scopeFileCount);
        }
    }

    /**
     * Lists the files among $paths that are on disk and pass the run's filter.
     *
     * The filter reads the path alone, and a listed path is spelled as its file's canonical
     * path, so a path the filter refuses is dropped before the disk is read for it. A narrow
     * Required Path over a whole library then costs a pattern test per row, not a disk read.
     * A refused path still counts in the scope, as a walk counts a file its filter refuses,
     * though without the disk read a vanished one would be told apart by.
     *
     * @param string[] $paths
     */
    public function searchFromPaths(array $paths): void
    {
        $this->files = [];
        $seen = [];
        $this->scopeFileCount = 0;
        $this->unseenFiles = [];
        $this->missingFiles = [];
        // This entry point walks no directories, so it never adds to the list, and it
        // still clears it. Otherwise a caller reads the previous walk's unreadable
        // directories back out of a long-lived worker instance.
        $this->unreadableDirectories = [];
        $this->collidedDirectories = [];
        $this->collidedPrefixes = [];
        $this->outputTempDirectories = [];
        $this->resetLinks();

        $libraries = $this->libraryRegistry->getLibrariesAndWorkFolders();
        $filter = FileFilter::fromRunOptions($this->runOptions, $this->exclusionPolicyFactory->current(), $this->logger, $libraries);

        foreach ($paths as $path) {
            if (!is_string($path) || trim($path) === '') {
                continue;
            }
            if (!$filter->accepts($path)) {
                if (!isset($seen[$path])) {
                    $seen[$path] = true;
                    $this->scopeFileCount++;
                }
                continue;
            }

            $real = self::canonicalFile($libraries, $path);
            if ($real === false || isset($seen[$real])) {
                continue;
            }

            $seen[$real] = true;
            $this->scopeFileCount++;
            if ($filter->accepts($real)) {
                $this->files[] = $real;
            }
        }

        sort($this->files);
        $this->totalFiles = count($this->files);

        if ($this->totalFiles === 0) {
            $this->logger->debug('No files matched the criteria.');
        }
    }

    /**
     * What {@see searchFromPaths()} does to each path of the library database, one path at a time,
     * for a run that reads its paths as the read gives them and keeps none of them. The closure it
     * gives takes each path and hands `$onPath` each path searchFromPaths() would count in the run's
     * scope, in the spelling it would keep, with whether it is one of the run's files. The same path
     * can come more than once, as a query that joins a file's tracks gives it, so the caller counts
     * and lists each path once.
     *
     * @param \Closure(string, bool): void $onPath
     * @return \Closure(string): void
     */
    public function libraryPathsInto(\Closure $onPath): \Closure
    {
        $this->files = [];
        $this->scopeFileCount = 0;
        $this->totalFiles = 0;
        $this->unseenFiles = [];
        $this->missingFiles = [];
        $this->unreadableDirectories = [];
        $this->collidedDirectories = [];
        $this->collidedPrefixes = [];
        $this->outputTempDirectories = [];
        $this->resetLinks();
        $libraries = $this->libraryRegistry->getLibrariesAndWorkFolders();
        $filter = FileFilter::fromRunOptions($this->runOptions, $this->exclusionPolicyFactory->current(), $this->logger, $libraries);

        return static function (string $path) use ($filter, $libraries, $onPath): void {
            if (trim($path) === '') {
                return;
            }
            if (!$filter->accepts($path)) {
                $onPath($path, false);

                return;
            }
            $real = self::canonicalFile($libraries, $path);
            if ($real !== false) {
                $onPath($real, $filter->accepts($real));
            }
        };
    }

    /**
     * The explicit files of the last walk that name no file this process can see, as they were
     * given. A folder above one that refuses this process reads the same as a file that is gone.
     *
     * @return list<string>
     */
    public function getUnseenFiles(): array
    {
        return array_values($this->unseenFiles);
    }

    /**
     * The unseen explicit files of the last walk that nothing is at, as they were given, which a
     * run on named files lists as not found. A file inside a silent share is unseen but not
     * missing, because nothing asked whether it is there.
     *
     * @return list<string>
     */
    public function getMissingFiles(): array
    {
        return array_values($this->missingFiles);
    }

    /** @return string[] */
    public function getFiles(): array
    {
        return $this->files;
    }

    public function getTotalFiles(): int
    {
        return $this->totalFiles;
    }

    /** Number of distinct regular files seen before discovery filters. */
    public function getScopeFileCount(): int
    {
        return $this->scopeFileCount;
    }

    /**
     * Directories the walk could not open, and therefore did not look inside.
     *
     * A non-empty list means the scan's counts describe less than the configured scope, so
     * a caller that reports a file count without mentioning it is reporting a clean result
     * over a library it only partly saw.
     *
     * @return string[]
     */
    public function getUnreadableDirectories(): array
    {
        return $this->unreadableDirectories;
    }

    /**
     * Directory spellings the walk read as one it had already seen, mapped to that first one.
     *
     * They are counted among the unreadable directories too, because the scope was not fully
     * seen either way, and they are listed here as well so the run can say why. The reason
     * matters: the unreadable list otherwise reads as ownership and permissions, and a person
     * checking the mode bits of a folder whose real problem is its name learns nothing.
     *
     * @return array<string, string>
     */
    public function getCollidedDirectories(): array
    {
        return $this->collidedDirectories;
    }

    /**
     * The output temp directories this walk met, for the caller that sweeps orphans.
     *
     * @return list<string>
     */
    public function getOutputTempDirectories(): array
    {
        return $this->outputTempDirectories;
    }

    /**
     * The linked folders this walk entered, each stored path mapped to its target, for the
     * caller that records them.
     *
     * @return array<string, string>
     */
    public function getFollowedLinks(): array
    {
        return $this->followedLinks;
    }

    /**
     * The symbolic links this walk met whose target is gone. A caller keeps the rows below each
     * one, because nothing on disk says whether it named a folder.
     *
     * @return list<string>
     */
    public function getDanglingLinks(): array
    {
        return $this->danglingLinks;
    }

    /** Keeps an accepted file, or hands it on in a walk that hands its files on, and counts it. */
    private function keep(string $path): void
    {
        if ($this->sink === null) {
            $this->files[] = $path;

            return;
        }
        $this->totalFiles++;
        ($this->sink)($path, true);
    }

    /** Whether `$path` is a silent folder or inside one, decided from the strings alone. */
    private function insideSilentFolder(string $path): bool
    {
        foreach ([...$this->silentFolders, ...$this->givenUpRoots] as $folder) {
            if (PathNormalizer::isAncestorOrEqualOnDisk($folder, $path)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Folders the walk lists in their parent and never opens, the shares a scan found silent
     * before it started. A walk root or an explicit file inside one is not asked either. They
     * hold until {@see clear()}.
     *
     * @param list<string> $folders
     */
    public function skipSilentFolders(array $folders): void
    {
        $this->silentFolders = array_map(PathNormalizer::normalize(...), $folders);
    }

    /**
     * Releases the in-memory file list once the caller has read getFiles().
     *
     * It frees the path strings, which matters in FrankenPHP worker mode, where the
     * service is long-lived.
     */
    public function clear(): void
    {
        $this->nfoPaths = null;
        $this->nfoFiles = [];
        $this->silentFolders = [];
        $this->onWaitMessage = null;
        $this->retryFolders = [];
        $this->files = [];
        $this->totalFiles = 0;
        $this->scopeFileCount = 0;
        $this->unseenFiles = [];
        $this->missingFiles = [];
        $this->unreadableDirectories = [];
        $this->collidedDirectories = [];
        $this->collidedPrefixes = [];
        $this->outputTempDirectories = [];
        $this->unopenedFolders = [];
        $this->resetLinks();
    }
}
