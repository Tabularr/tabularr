<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Processors;

use App\Config\Cli\RunOptions;
use App\Config\LibraryPathSpelling;
use App\Config\Model\MediaKind;
use App\Config\Registry\LibraryRegistry;
use App\Core\Database\BuiltQuery;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\Library\Files\LibraryListingReader;
use App\Library\Files\LiveFileSnapshotRepository;
use App\Library\Libraries\LibraryFirstScans;
use App\Library\Paths\MediaTypeClassifier;
use App\Library\Paths\TitlePathResolver;
use App\Library\Rename\SidecarFiles;
use App\Library\Scanner\FileSearch;
use App\MediaInfo\Filter\FilterPrefilter;
use App\MediaInfo\Filter\FilterSqlCompiler;
use App\Tasks\Batch\Contracts\BatchProgressListener;
use App\Tasks\Batch\Contracts\CarriesSidecarsInterface;
use App\Tasks\Batch\Contracts\NarrowsFoundFilesInterface;
use App\Tasks\Batch\Contracts\OrdersFoundFilesInterface;
use App\Tasks\Batch\Contracts\ProcessorInterface;
use App\Tasks\Batch\Contracts\ProvidesOwnFilesInterface;
use App\Tasks\Batch\Contracts\RelocatesSourcesInterface;
use App\Tasks\Batch\Contracts\SettlesLibraryFilesInterface;
use App\Tasks\Batch\Locking\FileMutationClaim;
use App\Tasks\Batch\Models\BatchMode;
use App\Tasks\Batch\Models\FileSource;
use App\Tasks\Batch\Models\ProcessState;
use App\Tasks\Batch\Models\SearchMode;
use App\Tasks\Batch\Progress\NullBatchProgressListener;
use App\Tasks\Facts\LiveFileQuery;

/**
 * Resolves which files a batch run processes and how they are grouped into batches. The
 * two run back-to-back at the start of a run: file discovery, by filesystem scan, database
 * query or explicit targets, and batch assembly into single, directory, title, season or
 * all.
 *
 * Stateless. The only mutable state it touches is the injected FileSearch, whose results
 * are drained and released here, and ProcessState, where the total item count is recorded.
 */
class BatchFileDiscoverer
{
    /** The placeholder prefix of the filter's bindings, apart from the `v` a task query takes. */
    private const string FILTER_PLACEHOLDERS = 'mif';

    public function __construct(
        private readonly RunOptions                 $runOptions,
        private readonly FileSearch                 $fileSearch,
        private readonly LiveFileSnapshotRepository $liveFileSnapshotRepository,
        private readonly TitlePathResolver          $titlePathResolver,
        private readonly MediaTypeClassifier        $mediaTypeClassifier,
        private readonly LoggerInterface            $logger,
        private readonly ProcessState               $processState,
        private readonly LibraryRegistry            $libraryRegistry,
        private readonly FilterSqlCompiler          $filterSqlCompiler,
        private readonly LiveFileQuery              $liveFileQuery,
        private readonly LibraryFirstScans          $libraryFirstScans,
        /** Reads a run's paths from the library database on a connection of its own, or null for a discoverer that only discovers. */
        private readonly ?LibraryListingReader      $listingReader = null,
    ) {}

    /**
     * Run the appropriate search for this task, record the total item count on
     * ProcessState, and return the discovered file paths. The FileSearch buffer is released
     * before returning, because the file list can be large and FileSearch is a long-lived
     * service in FrankenPHP worker mode.
     *
     * A processor that provides its own files is asked instead, and nothing is searched. It
     * receives the run's `$claim`. Every other run walks or reads the library database as
     * {@see source()} says, and a database read is narrowed by the run's MediaInfo filter
     * wherever the filter compiles to SQL. A processor that takes a video's sidecars along when
     * it renames or moves the video gets no sidecar as a file of its own, and none of `$leftOut`
     * either, the files of a stopped run's sidecars that another run moves now or that wait for a
     * later run, so it never renames one under the old name of its video. A folder there stands for
     * every file below it. The run counts the files that are left.
     *
     * With `$listsGoneFiles`, which a run the worker starts sends, a named file that is gone from
     * disk is an item of the run after the files the processor took, so the item check lists it as
     * a row "File not found", skipped. Without it, as on the command line, the file stays one the
     * run did not see, which the command line counts as failed and names.
     *
     * @param list<string> $leftOut from {@see StoppedSidecarMoves::leftOut()}
     * @return string[]
     */
    public function discover(
        ProcessorInterface     $processor,
        string                 $effectiveSearchMode,
        ?BatchProgressListener $listener = null,
        ?FileMutationClaim     $claim = null,
        array                  $leftOut = [],
        bool                   $listsGoneFiles = false,
    ): array {
        if ($processor instanceof ProvidesOwnFilesInterface) {
            // A report from the library's history scopes its rows by the run's folders too.
            if ($processor instanceof SettlesLibraryFilesInterface) {
                $this->spellFoldersAsStored();
            }
            $files = $processor->provideFiles($listener ?? new NullBatchProgressListener(), $claim);
            $this->processState->setTotalItems(count($files));
            $this->processState->setScopeFileCount(count($files));

            return $files;
        }

        $this->logger->verbose("Searching for media files...");
        $queryScopeFileCount = 0;
        $allocator = new SqlPlaceholderAllocator(self::FILTER_PLACEHOLDERS);
        $prefilter = $this->compileFilter($allocator);

        $relocated = [];
        $missing = [];
        $this->spellFoldersAsStored();
        if ($this->source($processor, $effectiveSearchMode, $prefilter) === SearchMode::FILESYSTEM) {
            $this->fileSearch->search();
            $pagesFailure = $this->runOptions->getNamedFilePages()?->failure();
            // The run stops with the failure, which it reads from the pages.
            if ($pagesFailure !== null) {
                $this->fileSearch->clear();

                return [];
            }
            $unseen = $this->fileSearch->getUnseenFiles();
            $relocated = self::relocatedOf($processor, $unseen);
            // A named file that is gone is an item of the run, so the item check lists it as a row
            // "File not found", skipped, rather than the run saying nothing of it.
            $missing = $listsGoneFiles ? array_values(array_diff($this->fileSearch->getMissingFiles(), $relocated)) : [];
            $this->processState->setUnseenFiles(array_values(array_diff($unseen, $relocated, $missing)));
        } else {
            $directories = $this->runOptions->getDirectories();
            $queryScopeFileCount = $this->liveFileSnapshotRepository->getLiveFileCount($directories);
            $query = $this->libraryQuery($processor, $effectiveSearchMode, $prefilter, $allocator);
            $pathsResult = $this->liveFileSnapshotRepository->getLiveFilePathsFromQuery($query);
            if ($pathsResult->isFailure()) {
                $this->logger->error("The library database could not list the run's files: " . $pathsResult->getMessage(), LogCategory::forClass(self::class));
            }
            $dbPaths = $pathsResult->isSuccess() ? $pathsResult->getValue() : [];
            /** @var string[] $dbPaths */
            $this->fileSearch->searchFromPaths(self::underDirectories($dbPaths, $directories));
        }
        $this->logger->verbose("Done searching for media files...");

        $this->processState->setTotalItems($this->fileSearch->getTotalFiles() + count($relocated));
        $this->processState->setScopeFileCount(max($queryScopeFileCount, $this->fileSearch->getScopeFileCount() + count($relocated)));

        $files = [...$this->fileSearch->getFiles(), ...$relocated];
        if ($processor instanceof CarriesSidecarsInterface) {
            $files = FoundFileSteps::without(SidecarFiles::withoutSidecars(array_values($files)), $leftOut);
            $this->processState->setTotalItems(count($files));
        }
        if ($processor instanceof NarrowsFoundFilesInterface) {
            $files = $processor->narrowFoundFiles(array_values($files));
            $this->processState->setTotalItems(count($files));
            $this->processState->setScopeFileCount(count($files));
        }
        if ($processor instanceof OrdersFoundFilesInterface) {
            $files = $processor->orderFoundFiles(array_values($files));
        }
        // The gone files come after the processor took and ordered the files on disk, because a
        // processor reads the files it takes.
        if ($missing !== []) {
            $files = [...array_values($files), ...$missing];
            $this->processState->setTotalItems($this->processState->getTotalItems() + count($missing));
            $this->processState->setScopeFileCount($this->processState->getScopeFileCount() + count($missing));
        }

        // Release the path list immediately: it can hold tens of thousands of paths, and
        // FileSearch is a long-lived service in FrankenPHP worker mode.
        $this->fileSearch->clear();

        return $files;
    }

    /**
     * Finds the run's files as {@see discover()} does, by the same walk or library read with the
     * same rules and spellings, and keeps each in `$list` rather than in an array, so a run of any
     * size holds none of them. The walk hands each accepted file on as it meets it, and the library
     * read is read one row at a time on a connection of its own. `$list` gives them back sorted,
     * each once, as discover() sorts them. It records the run's scope count on ProcessState and
     * leaves the total to the caller, which counts the list.
     *
     * It is for a run whose processor takes the files the search finds: one that provides none of
     * its own. The run takes the processor's steps over them as it lists them.
     *
     * @return Result<array{relocated: list<string>, missing: list<string>}> The named files that
     *         are not at their path but that the processor says are elsewhere now, which the run
     *         lists after the files it found as discover() does, and the named files that are
     *         gone, which a run the worker starts lists after those as discover() does with
     *         `$listsGoneFiles`, or none.
     */
    public function listInto(ProcessorInterface $processor, string $effectiveSearchMode, RunList $list, bool $listsGoneFiles = false): Result
    {
        $this->logger->verbose("Searching for media files...");
        $allocator = new SqlPlaceholderAllocator(self::FILTER_PLACEHOLDERS);
        $prefilter = $this->compileFilter($allocator);
        /** @var Result<null>|null $failure */
        $failure = null;
        $keep = static function (string $path, bool $accepted = true) use ($list, &$failure): void {
            if ($failure !== null) {
                return;
            }
            $kept = $list->found($path, $accepted);
            if ($kept->isFailure()) {
                $failure = $kept;
            }
        };

        $relocated = [];
        $missing = [];
        $this->spellFoldersAsStored();
        if ($this->source($processor, $effectiveSearchMode, $prefilter) === SearchMode::FILESYSTEM) {
            $this->fileSearch->searchInto($keep);
            $pagesFailure = $this->runOptions->getNamedFilePages()?->failure();
            if ($pagesFailure !== null) {
                $this->fileSearch->clear();

                return self::notKept($pagesFailure);
            }
            $forgot = $failure ?? $list->forget($this->fileSearch->takeUnopenedFolders());
            if ($forgot->isFailure()) {
                $this->fileSearch->clear();

                return self::notKept($forgot);
            }
            $unseen = $this->fileSearch->getUnseenFiles();
            $relocated = self::relocatedOf($processor, $unseen);
            $missing = $listsGoneFiles ? array_values(array_diff($this->fileSearch->getMissingFiles(), $relocated)) : [];
            $this->processState->setUnseenFiles(array_values(array_diff($unseen, $relocated, $missing)));
            $scope = $this->fileSearch->getScopeFileCount() + count($relocated);
            // A run that names its files by pages kept no map of them, so the working table, which
            // holds each once, counts them.
            if ($this->runOptions->getNamedFilePages() !== null) {
                $counted = $list->scopeCount();
                if ($counted->isFailure()) {
                    $this->fileSearch->clear();

                    return self::notKept($counted);
                }
                $scope = $counted->getValue() + count($relocated);
            }
        } else {
            $directories = $this->runOptions->getDirectories();
            $queryScopeFileCount = $this->liveFileSnapshotRepository->getLiveFileCount($directories);
            $query = $this->libraryQuery($processor, $effectiveSearchMode, $prefilter, $allocator);
            $roots = [];
            foreach ($directories as $directory) {
                $roots[] = rtrim(PathNormalizer::onDiskKey($directory), '/') . '/';
            }
            $accept = $this->fileSearch->libraryPathsInto($keep);
            $read = $this->listingReader === null
                ? Result::databaseFailure('No reader of the library database was given.')
                : $this->listingReader->eachPath($query, static function (string $path) use ($roots, $accept): void {
                    if ($roots !== [] && !array_any($roots, static fn(string $root): bool => str_starts_with(PathNormalizer::onDiskKey($path), $root))) {
                        return;
                    }
                    $accept($path);
                });
            if ($failure !== null) {
                $this->fileSearch->clear();

                return self::notKept($failure);
            }
            if ($read->isFailure()) {
                $this->logger->error("The library database could not list the run's files: " . $read->getMessage(), LogCategory::forClass(self::class));
            }
            $counted = $list->scopeCount();
            if ($counted->isFailure()) {
                $this->fileSearch->clear();

                return self::notKept($counted);
            }
            $scope = max($queryScopeFileCount, $counted->getValue());
        }
        $this->logger->verbose("Done searching for media files...");
        $this->processState->setScopeFileCount($scope + count($missing));
        $this->fileSearch->clear();

        return Result::successWithArray(['relocated' => $relocated, 'missing' => $missing], 'Files found.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The failure of a working table that could not keep the run's files.
     *
     * @param Result<mixed> $failed
     * @return Result<array{relocated: list<string>, missing: list<string>}>
     */
    private static function notKept(Result $failed): Result
    {
        return Result::databaseFailure('Could not keep the run\'s files: ' . $failed->getMessage())->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The named files that are not at their path but that the processor says are elsewhere now,
     * such as the original of a split whose stopped install sent it to the trash. Each one stays an
     * item under the path its library row holds, so Accept finishes the install on that row, and
     * the item is checked where the file is now.
     *
     * @param list<string> $unseen
     * @return list<string>
     */
    private static function relocatedOf(ProcessorInterface $processor, array $unseen): array
    {
        if (!$processor instanceof RelocatesSourcesInterface) {
            return [];
        }

        return array_values(array_filter($unseen, static fn(string $path): bool => $processor->relocatedSource($path) !== null));
    }

    /**
     * Where the run's files come from: `filesystem` for a walk, or the mode that reads the
     * library database. Named files are always walked. Named folders and run_all are walked
     * in `filesystem` mode. When File List Source leaves the choice to the task, they are read
     * from the library instead if the run's MediaInfo filter compiles and every named folder
     * is inside a library and has finished its first scan. A `database` or `query` run that File
     * List Source leaves to the task walks its folders, or every library, for the same reason when
     * it names a folder outside every library, such as a work folder no scan lists, or reaches a
     * library whose first scan has not finished, whose files the database does not hold yet. The
     * run then records that it walks, so the task checks each file itself and a second call
     * answers the same.
     */
    public function source(ProcessorInterface $processor, string $effectiveSearchMode, ?FilterPrefilter $prefilter = null): string
    {
        if ($processor instanceof ProvidesOwnFilesInterface) {
            return $effectiveSearchMode;
        }
        $runOptions = $this->runOptions;
        if ($runOptions->walksWhereTheLibraryLacksFiles()) {
            return SearchMode::FILESYSTEM;
        }
        // A filesystem run with no target reaches the walk, which says there is nothing to walk.
        // A query-mode task with no query of its own lists the live files.
        if (!SearchMode::walksTargets($runOptions, $effectiveSearchMode)) {
            if ($effectiveSearchMode !== SearchMode::FILESYSTEM && $this->hasTargets() && FileSource::effective($runOptions) === FileSource::AUTOMATIC
                && $this->libraryLacksTheRunsFiles()) {
                return SearchMode::FILESYSTEM;
            }

            return $effectiveSearchMode === SearchMode::QUERY && !SearchMode::hasOwnQuery($effectiveSearchMode, $processor)
                ? SearchMode::DATABASE
                : $effectiveSearchMode;
        }
        if ($runOptions->namesFiles() || FileSource::effective($runOptions) !== FileSource::AUTOMATIC) {
            return SearchMode::FILESYSTEM;
        }
        $prefilter ??= $this->filterSqlCompiler->compile($runOptions->getFilters(), new SqlPlaceholderAllocator(self::FILTER_PLACEHOLDERS));
        if ($prefilter === null) {
            return SearchMode::FILESYSTEM;
        }

        return $this->libraryLacksTheRunsFiles() ? SearchMode::FILESYSTEM : SearchMode::DATABASE;
    }

    /** Whether the run names a folder or runs over every library, so a walk has something to walk. */
    private function hasTargets(): bool
    {
        return $this->runOptions->getDirectories() !== [] || $this->runOptions->isRunAll();
    }

    /**
     * Whether the library database may not hold every file the run's folders hold, because a
     * folder is outside every library or a library the run reaches has not finished its first
     * scan, and if so record that the run walks.
     */
    private function libraryLacksTheRunsFiles(): bool
    {
        $lacks = !$this->everyFolderInALibrary() || $this->aFirstScanIsPending();
        if ($lacks) {
            $this->runOptions->setWalksWhereTheLibraryLacksFiles(true);
        }

        return $lacks;
    }

    /**
     * Whether a library the run reaches has not finished its first scan, so the library database
     * does not hold all its files yet. A run that names no folder reaches every library, and a
     * failed read answers yes, so the run walks rather than miss a file.
     */
    private function aFirstScanIsPending(): bool
    {
        $pending = $this->libraryFirstScans->pendingFor(array_values($this->runOptions->getDirectories()));
        if ($pending->isFailure()) {
            $this->logger->warning('The run walks its folders, because Tabularr could not read which libraries have finished their first scan: ' . $pending->getMessage(), LogCategory::forClass(self::class));

            return true;
        }

        return $pending->getValue() !== [];
    }

    /** Whether a library holds every folder the run names, which a run that names none passes. */
    private function everyFolderInALibrary(): bool
    {
        foreach ($this->runOptions->getDirectories() as $directory) {
            if ($this->libraryRegistry->findLibraryPathForPath($directory) === null) {
                return false;
            }
        }

        return true;
    }

    /**
     * Give each named folder a library holds the spelling its rows carry, before the run walks
     * the folder or reads the library, so a walk gives each file the path of its row and the
     * queries that scope by the run's folders read the files a walk of them would. On Windows,
     * on macOS, and on a Linux disk that finds names in any case, a folder named in another case
     * is the same folder on disk, and another range of the path index. See
     * {@see LibraryPathSpelling::storedFolder()}.
     */
    private function spellFoldersAsStored(): void
    {
        $named = $this->runOptions->getDirectories();
        // One listing per directory, however many of the run's folders sit in it.
        $listings = [];
        $libraries = $this->libraryRegistry->getLibraries();
        $stored = array_map(function (string $directory) use ($libraries, &$listings): string {
            $owner = $this->libraryRegistry->findLibraryPathForPath($directory);

            return $owner === null
                ? LibraryPathSpelling::storedFolderInOtherCase($libraries, $directory, $listings)
                : LibraryPathSpelling::storedFolder($owner, $directory, null, $listings);
        }, $named);
        if ($stored !== $named) {
            $this->runOptions->replaceDirectories($stored);
        }
    }

    /**
     * The query that lists the run's files from the library database: the task's own query
     * or the live files in the run's scope, each narrowed by the compiled filter.
     */
    private function libraryQuery(ProcessorInterface $processor, string $effectiveSearchMode, ?FilterPrefilter $prefilter, SqlPlaceholderAllocator $allocator): BuiltQuery
    {
        $query = SearchMode::hasOwnQuery($effectiveSearchMode, $processor) ? $processor->getSearchQuery() : null;
        if ($query === null) {
            return $this->liveFileQuery->select($prefilter === null ? SqlFragment::raw('1') : $prefilter->condition, $allocator);
        }
        if ($prefilter === null) {
            return $query;
        }
        // A task query that names a placeholder like the filter's gets the filter compiled
        // again under a prefix none of its names start with, which narrows it.
        $narrowed = $prefilter->narrow($query)
            ?? $this->filterSqlCompiler->compile($this->runOptions->getFilters(), new SqlPlaceholderAllocator(self::prefixUnusedBy($query)))?->narrow($query);

        return $narrowed ?? $query;
    }

    /** A placeholder prefix that no name the query writes or binds starts with. */
    private static function prefixUnusedBy(BuiltQuery $query): string
    {
        $prefix = self::FILTER_PLACEHOLDERS;
        $names = $query->sql . ' ' . implode(' ', array_keys($query->bindings));
        while (str_contains($names, ':' . $prefix)) {
            $prefix .= 'x';
        }

        return $prefix;
    }

    /**
     * The run's MediaInfo filter compiled to SQL, or null when no condition compiles. The
     * conditions left to the per-file check are named in the log.
     */
    private function compileFilter(SqlPlaceholderAllocator $allocator): ?FilterPrefilter
    {
        $prefilter = $this->filterSqlCompiler->compile($this->runOptions->getFilters(), $allocator);
        if ($prefilter !== null && $prefilter->perFile !== []) {
            $this->logger->verbose('Checked file by file rather than in the library database: ' . implode(', ', array_map(LogText::path(...), $prefilter->perFile)), LogCategory::forClass(self::class));
        }

        return $prefilter;
    }

    /**
     * The paths at or under one of `$directories`, or every path when none is named. A task
     * query scopes itself through QueryPathFilter, and this check holds for a query that
     * does not, so a folder run never reaches a file outside its folders.
     *
     * @param string[] $paths
     * @param string[] $directories
     * @return string[]
     */
    private static function underDirectories(array $paths, array $directories): array
    {
        if ($directories === []) {
            return $paths;
        }
        $roots = [];
        foreach ($directories as $directory) {
            $roots[] = rtrim(PathNormalizer::onDiskKey($directory), '/') . '/';
        }

        return array_values(array_filter($paths, static function (string $path) use ($roots): bool {
            $key = PathNormalizer::onDiskKey($path);
            foreach ($roots as $root) {
                if (str_starts_with($key, $root)) {
                    return true;
                }
            }

            return false;
        }));
    }

    /**
     * Assemble the file list into batches according to the effective batch mode.
     *
     * It yields rather than returning an array, because the one production caller
     * ({@see BatchProcessor::run()}) only foreaches the result. Materializing the list costs
     * a second full copy of the run on top of $files, which BatchProcessor holds until run
     * teardown: about 95 MB in SINGLE mode on a 138,000-file library, where every batch is a
     * four-key array wrapping one path. SINGLE is the engine's default mode.
     *
     * The grouped modes still build their grouping map first, which is inherent to
     * grouping, but no longer stack a second array of batches on top of it.
     *
     * @param string[] $files
     * @param string $mode
     * @return iterable<int, array{paths: array<int, string>, mode: string, label: string, meta: array<string, string|null>}>
     */
    public function buildBatches(array $files, string $mode): iterable
    {
        if ($files === []) {
            return;
        }

        if ($mode === BatchMode::ALL) {
            yield [
                'paths' => array_values($files),
                'mode'  => BatchMode::ALL,
                'label' => 'all',
                'meta'  => [],
            ];
            return;
        }

        if ($mode === BatchMode::SINGLE) {
            foreach ($files as $file) {
                yield [
                    'paths' => [$file],
                    'mode'  => BatchMode::SINGLE,
                    'label' => basename($file),
                    'meta'  => [],
                ];
            }
            return;
        }

        if ($mode === BatchMode::DIRECTORY) {
            foreach ($this->groupPathsByDirectory($files) as $directoryPath => $directoryFiles) {
                yield [
                    'paths' => array_values($directoryFiles),
                    'mode'  => BatchMode::DIRECTORY,
                    'label' => $directoryPath,
                    'meta'  => ['directoryPath' => $directoryPath],
                ];
            }
            return;
        }

        $groupedByTitle = $this->groupPathsByTitle($files);

        if ($mode === BatchMode::TITLE) {
            foreach ($groupedByTitle as $titlePath => $titleFiles) {
                yield [
                    'paths' => array_values($titleFiles),
                    'mode'  => BatchMode::TITLE,
                    'label' => $titlePath,
                    'meta'  => ['titlePath' => $titlePath],
                ];
            }
            return;
        }

        foreach ($this->groupPathsBySeason($groupedByTitle) as $titlePath => $seasonGroups) {
            foreach ($seasonGroups as $seasonKey => $seasonFiles) {
                yield [
                    'paths' => array_values($seasonFiles),
                    'mode'  => BatchMode::SEASON,
                    'label' => $titlePath . ' - ' . (string) $seasonKey,
                    'meta'  => [
                        'titlePath' => $titlePath,
                        'seasonKey' => is_string($seasonKey) ? $seasonKey : null,
                    ],
                ];
            }
        }
    }

    /**
     * Group the discovered files under the configured directory that owns each one, falling
     * back to the file's own parent when no configured directory does.
     *
     * Both sides are made comparable first. The paths arriving here came out of the walk,
     * which spells every one of them through {@see \App\Config\LibraryPathSpelling}: one
     * separator convention, and the configured casing down to the library root. The
     * configured directory is the raw `--dir` or target-path string the user, the API or a
     * preset supplied. A byte comparison against that has two ways to answer no while both
     * sides name one folder: a prefix joined with `DIRECTORY_SEPARATOR` reads `C:/lib\`
     * against a path spelled `C:/lib/…` on Windows, and a case difference misses on every
     * platform.
     *
     * A miss falls through to `dirname()`, so DIRECTORY mode then produces one batch per
     * deepest folder instead of one per configured directory, each labeled with that
     * folder. Correct files, wrong grouping, wrong labels, and a progress group per folder.
     *
     * @param string[] $paths
     * @return array<string, array<int, string>>
     */
    private function groupPathsByDirectory(array $paths): array
    {
        $folders = $this->namedFolders();
        $grouped = [];
        foreach ($paths as $path) {
            $grouped[self::folderBatchOf($folders, $path)][] = $path;
        }

        return $grouped;
    }

    /**
     * The run's named folders, each spelled once, for {@see folderBatchOf()}. They are spelled once
     * rather than once per file, because finding a file's folder compares it with each of them and
     * the walk hands over tens of thousands of paths.
     *
     * @return list<string>
     */
    public function namedFolders(): array
    {
        $folders = [];
        foreach ($this->runOptions->getDirectories() as $directory) {
            $normalized = PathNormalizer::normalize($directory);
            if ($normalized !== '') {
                $folders[] = $normalized;
            }
        }

        return $folders;
    }

    /**
     * The folder whose batch a file goes in, in a run in batches of a named folder: the deepest of
     * `$folders` that holds it, or the folder the file is in when none does.
     *
     * Whether a folder holds a file is a filesystem-identity question rather than a byte-wise one,
     * which {@see \App\Config\LibraryPathMatcher} answers the same way to decide library ownership,
     * and it covers the file being the folder itself. A run scoped to both a library and a folder
     * inside it batches the inner folder's files by the inner folder.
     *
     * @param list<string> $folders
     */
    public static function folderBatchOf(array $folders, string $path): string
    {
        $matched = null;
        foreach ($folders as $folder) {
            if (PathNormalizer::isAncestorOrEqualOnDisk($folder, $path) && ($matched === null || strlen($folder) > strlen($matched))) {
                $matched = $folder;
            }
        }

        return $matched ?? dirname($path);
    }

    /**
     * @param string[] $itemPaths
     * @return array<string, array<int, string>>
     */
    private function groupPathsByTitle(array $itemPaths): array
    {
        // A movie folder can hold several files, such as two versions or a video beside its
        // VobSub pair, and each of them belongs to the title's batch.
        $grouped = [];
        foreach ($itemPaths as $itemPath) {
            $grouped[$this->titlePathResolver->getTitlePath($itemPath)][] = $itemPath;
        }
        return $grouped;
    }

    /**
     * @param array<string, array<int, string>> $groupedByTitle
     * @return array<string, array<int|string, array<int, string>>>
     */
    private function groupPathsBySeason(array $groupedByTitle): array
    {
        $result = [];

        foreach ($groupedByTitle as $title => $paths) {
            // Movies and non-series content stay as they are.
            if ($paths === [] || $this->mediaTypeClassifier->getMediaKind($paths[0]) !== MediaKind::Series) {
                $result[$title][] = $paths;
                continue;
            }

            $seasonGroups = [];
            foreach ($paths as $path) {
                $season = $this->titlePathResolver->extractSeasonFolder($path);
                $seasonKey = $season ?: 'Unknown Season';
                $seasonGroups[$seasonKey][] = $path;
            }
            $result[$title] = $seasonGroups;
        }

        return $result;
    }
}
