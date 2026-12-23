<?php

declare(strict_types=1);

namespace Tests\Integration\Tasks\Batch\Processors;

use App\Config\LibraryPathMatcher;
use App\Config\Model\Library;
use App\Config\Model\LibraryKind;
use App\Config\Model\LibraryPath;
use App\Config\Model\MediaKind;
use App\Config\Registry\LibraryRegistry;
use App\Core\Database\BuiltQuery;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\PathNormalizer;
use App\Library\Exclusions\ScanExclusionPolicy;
use App\Library\Exclusions\ScanExclusionPolicyFactory;
use App\Library\Files\LiveFileSnapshotRepository;
use App\Library\Libraries\LibraryFirstScans;
use App\Library\Paths\MediaTypeClassifier;
use App\Library\Paths\TitlePathResolver;
use App\Library\Scanner\FileSearch;
use App\MediaInfo\Filter\FilterSqlCompiler;
use App\MediaProcessing\Pipeline\Utils\QueryPathFilter;
use App\Tasks\Batch\Contracts\ProcessorInterface;
use App\Tasks\Batch\Models\BatchMode;
use App\Tasks\Batch\Models\ProcessState;
use App\Tasks\Batch\Models\SearchMode;
use App\Tasks\Batch\Processors\BatchFileDiscoverer;
use App\Tasks\Batch\Processors\RunList;
use App\Tasks\Facts\LiveFileQuery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\RunOptionsFactory;
use Tests\Support\Tasks\CreatesMigratedJobDatabase;

/** Pins discovery scopes against files on disk and migrated main and runtime tables. */
final class BatchFileDiscovererCoverageTest extends TestCase
{
    use CreatesMigratedJobDatabase;
    /**
     * What {@see firstScans()} answers.
     *
     * @var Result<list<array{id: int, name: string}>>
     */
    private Result $pendingFirstScans;

    private string $root;

    protected function setUp(): void
    {
        $this->createJobDatabase();
        $this->root = PathNormalizer::normalize($this->directory);
        $this->pendingFirstScans = Result::successWithArray([]);
        foreach ([
            'Library/Show é/Season 01/one.mkv',
            'Library/Show é/Season 02/二.mp4',
            'Library/Show é/loose.mkv',
            'Library/.tmp/held.mkv',
            'Library/excluded/skip.mkv',
            'Library/readme.txt',
            'Other Library/film.mkv',
            'Work Folder/staged.mkv',
            'Library/Show é/.hidden/secret.mkv',
        ] as $index => $relative) {
            $path = $this->root . '/' . $relative;
            if (!is_dir(dirname($path))) {
                mkdir(dirname($path), 0777, true);
            }
            file_put_contents($path, 'media');
            $statement = $this->db->prepare("INSERT INTO media_files (id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES (:id, :path, :name, :extension, 5, 0, '2026-01-01 00:00:00')");
            if ($statement === false) {
                $this->logger->error($this->db->lastErrorMsg(), 'BatchFileDiscovererCoverageTest');
                self::fail('The fixture insert cannot be prepared.');
            }
            $statement->bindValue(':id', $index + 10, SQLITE3_INTEGER);
            $statement->bindValue(':path', $path, SQLITE3_TEXT);
            $statement->bindValue(':name', basename($path), SQLITE3_TEXT);
            $statement->bindValue(':extension', pathinfo($path, PATHINFO_EXTENSION), SQLITE3_TEXT);
            $insert = $statement->execute();
            if ($insert === false) {
                self::fail('The fixture insert fails.');
            }
            $insert->finalize();
            $statement->close();
        }
        $this->db->exec("UPDATE media_files SET deleted_at = '2026-01-01 00:00:00' WHERE id = 12");
        $this->db->exec("INSERT INTO runtime.job_files (job_id, media_file_id, status) VALUES (1, 10, 'evaluated'), (1, 11, 'failed'), (2, 12, 'evaluated'), (2, 16, 'evaluated')");
        // The stored MediaInfo a filter reads: HEVC in one.mkv and film.mkv, AVC in 二.mp4 and staged.mkv.
        $this->db->exec('INSERT INTO mediainfo_general_tracks (media_file_id, source_mtime, source_size) VALUES (10, 0, 5), (11, 0, 5), (16, 0, 5), (17, 0, 5)');
        $this->db->exec("INSERT INTO mediainfo_video_tracks (media_file_id, format) VALUES (10, 'HEVC'), (11, 'AVC'), (16, 'HEVC'), (17, 'AVC')");
    }

    protected function tearDown(): void
    {
        $this->closeJobDatabase();
    }

    /** @return iterable<string, array{string, string, list<string>}> */
    public static function scopes(): iterable
    {
        yield 'folder narrows the query' => ['folder', SearchMode::QUERY, ['Library/Show é/Season 01/one.mkv']];
        yield 'folder walks in filesystem mode' => ['folder', SearchMode::FILESYSTEM, ['Library/Show é/Season 01/one.mkv', 'Library/Show é/Season 02/二.mp4', 'Library/Show é/loose.mkv']];
        yield 'folder holds a query that ignores it' => ['folder-ignored', SearchMode::QUERY, []];
        yield 'file list overrides database' => ['files', SearchMode::DATABASE, ['Library/Show é/Season 02/二.mp4', 'Other Library/film.mkv']];
        yield 'tmp files stay excluded when hidden files are visible' => ['files-hidden-visible', SearchMode::QUERY, ['Library/Show é/.hidden/secret.mkv', 'Library/Show é/Season 02/二.mp4', 'Other Library/film.mkv']];
        yield 'all libraries runs the query' => ['libraries', SearchMode::QUERY, ['Library/Show é/Season 01/one.mkv']];
        yield 'all libraries walk in filesystem mode' => ['libraries', SearchMode::FILESYSTEM, ['Library/Show é/Season 01/one.mkv', 'Library/Show é/Season 02/二.mp4', 'Library/Show é/loose.mkv', 'Other Library/film.mkv']];
        yield 'database excludes deleted rows' => ['database', SearchMode::DATABASE, ['Library/Show é/Season 01/one.mkv', 'Library/Show é/Season 02/二.mp4', 'Other Library/film.mkv', 'Work Folder/staged.mkv']];
        yield 'task result query' => ['results', SearchMode::QUERY, ['Library/Show é/Season 01/one.mkv']];
        yield 'no implicit library scope' => ['empty', SearchMode::FILESYSTEM, []];
        yield 'query failure has no fallback' => ['bad-query', SearchMode::QUERY, []];
        yield 'folder reads the database in database mode' => ['folder', SearchMode::DATABASE, ['Library/Show é/Season 01/one.mkv', 'Library/Show é/Season 02/二.mp4']];
        yield 'a filtered folder reads the database narrowed by the filter' => ['folder-filtered', SearchMode::FILESYSTEM, ['Library/Show é/Season 01/one.mkv']];
        yield 'a filtered run on every library reads the database' => ['libraries-filtered', SearchMode::FILESYSTEM, ['Library/Show é/Season 01/one.mkv', 'Other Library/film.mkv']];
        yield 'a filter narrows the task query' => ['folder-filtered-avc', SearchMode::QUERY, []];
        yield 'a filter narrows a task query whose placeholders share its names' => ['folder-filtered-avc-clash', SearchMode::QUERY, []];
        yield 'a filtered folder outside every library walks' => ['work-filtered', SearchMode::FILESYSTEM, ['Work Folder/staged.mkv']];
    }

    /** @param list<string> $expected */
    #[DataProvider('scopes')]
    public function testDiscoverySelectsOnlyTheRequestedScope(string $scope, string $mode, array $expected): void
    {
        $options = ['include_extensions' => ['mkv', 'mp4'], 'exclude_paths' => ['excluded'], 'skip_hidden' => $scope !== 'files-hidden-visible'];
        // Windows callers hand over backslashes. Elsewhere a backslash is a character of a name.
        $native = static fn(string $path): string => PHP_OS_FAMILY === 'Windows' ? str_replace('/', '\\', $path) : $path;
        if (str_starts_with($scope, 'folder')) {
            $options['directories'] = [$native($this->root . '/Library')];
        } elseif (str_starts_with($scope, 'files')) {
            $options['files'] = [
                $native($this->root . '/Library/Show é/Season 02/二.mp4'),
                $this->root . '/Other Library/film.mkv',
                $this->root . '/Other Library/film.mkv',
                $this->root . '/Library/.tmp/held.mkv',
                $this->root . '/Library/excluded/skip.mkv',
                $this->root . '/Library/Show é/.hidden/secret.mkv',
                $this->root . '/missing.mkv',
            ];
        } elseif (str_starts_with($scope, 'libraries')) {
            $options['run_all'] = true;
        } elseif ($scope === 'work-filtered') {
            $options['directories'] = [$this->root . '/Work Folder'];
        }
        if (str_ends_with($scope, '-filtered')) {
            $options['filters'] = ['mediainfo:Video.Format=HEVC'];
        } elseif (str_contains($scope, '-filtered-avc')) {
            $options['filters'] = ['mediainfo:Video.Format=AVC'];
        }
        $runOptions = RunOptionsFactory::with($options);
        $state = new ProcessState();
        [$discoverer, $search] = $this->discoverer($runOptions, $state);
        $processor = self::createStub(ProcessorInterface::class);
        $processor->method('getSearchQuery')->willReturn($scope === 'bad-query'
            ? new BuiltQuery('SELECT file_path FROM nonexistent_coverage_table', [])
            // Job 2's live row sits in Other Library, outside the folder a folder-ignored run names.
            : ($scope === 'folder-filtered-avc-clash'
                ? new BuiltQuery('SELECT mf.file_path FROM media_files mf JOIN runtime.job_files jf ON jf.media_file_id = mf.id WHERE jf.job_id = :mif1 AND jf.status = :mif2 AND mf.deleted_at IS NULL', [':mif1' => [1, SQLITE3_INTEGER], ':mif2' => ['evaluated', SQLITE3_TEXT]])
                : new BuiltQuery('SELECT mf.file_path FROM media_files mf JOIN runtime.job_files jf ON jf.media_file_id = mf.id WHERE jf.job_id = :job AND jf.status = :status AND mf.deleted_at IS NULL', [':job' => [$scope === 'folder-ignored' ? 2 : 1, SQLITE3_INTEGER], ':status' => ['evaluated', SQLITE3_TEXT]])));
        $expectedPaths = array_map(fn(string $path): string => $this->root . '/' . $path, $expected);
        sort($expectedPaths);
        $files = $discoverer->discover($processor, $mode);
        // A walk never descends the hidden folder inside a title, so its file is not counted.
        // A query counts the live rows in scope, which include it.
        $scopeCount = match (true) {
            $scope === 'folder' && $mode === SearchMode::FILESYSTEM => 5,
            str_starts_with($scope, 'folder') => 6,
            $scope === 'files', $scope === 'files-hidden-visible' => 5,
            $scope === 'libraries' && $mode === SearchMode::FILESYSTEM => 6,
            $scope === 'work-filtered' => 1,
            $scope === 'empty' => 0,
            default => 8,
        };
        self::assertSame([$expectedPaths, count($expected), $scopeCount, [], 0], [$files, $state->getTotalItems(), $state->getScopeFileCount(), $search->getFiles(), $search->getTotalFiles()]);
    }

    /** @return iterable<string, array{string}> */
    public static function nestedFolderModes(): iterable
    {
        yield 'a walk' => [SearchMode::FILESYSTEM];
        yield 'a library read' => [SearchMode::DATABASE];
        yield 'a task query' => [SearchMode::QUERY];
    }

    /**
     * A run on a folder and a folder inside it, as a folder picker could hand them on, finds
     * and counts each file once, the same as a run on the outer folder alone.
     */
    #[DataProvider('nestedFolderModes')]
    public function testARunOnAFolderAndAFolderInsideItFindsAndCountsEachFileOnce(string $mode): void
    {
        $run = function (array $directories) use ($mode): array {
            $runOptions = RunOptionsFactory::with(['include_extensions' => ['mkv', 'mp4'], 'exclude_paths' => ['excluded'], 'directories' => $directories]);
            $state = new ProcessState();
            [$discoverer] = $this->discoverer($runOptions, $state);
            $processor = self::createStub(ProcessorInterface::class);
            $processor->method('getSearchQuery')->willReturn(new BuiltQuery('SELECT mf.file_path FROM media_files mf WHERE mf.deleted_at IS NULL', []));
            $files = $discoverer->discover($processor, $mode);

            return [$files, $state->getTotalItems(), $state->getScopeFileCount()];
        };

        $outer = $run([$this->root . '/Library']);
        $nested = $run([$this->root . '/Library', $this->root . '/Library/Show é', $this->root . '/Library/Show é/Season 01']);

        self::assertNotSame([], $outer[0]);
        self::assertSame(count($nested[0]), count(array_unique($nested[0])));
        self::assertSame($outer, $nested);
    }

    /**
     * A discoverer over this fixture's two libraries and its work folder.
     *
     * @return array{BatchFileDiscoverer, FileSearch}
     */
    private function discoverer(\App\Config\Cli\RunOptions $runOptions, ProcessState $state): array
    {
        $libraries = [
            new Library('series', 'Series', '', [new LibraryPath($this->root . '/Library', 'series', 1, null, false)]),
            new Library('movies', 'Movies', '', [new LibraryPath($this->root . '/Other Library', 'movie', 1, null, false)]),
        ];
        $registry = self::createStub(LibraryRegistry::class);
        $registry->method('getLibraries')->willReturn($libraries);
        $registry->method('findLibraryPathForPath')->willReturnCallback(static fn(string $path): ?LibraryPath => LibraryPathMatcher::match($libraries, $path));
        $registry->method('getLibrariesAndWorkFolders')->willReturn([...$libraries,
            new Library('work', 'Work', '', [new LibraryPath($this->root . '/Work Folder', 'movie', 1, null, false)], LibraryKind::WorkFolder),
        ]);
        $policies = self::createStub(ScanExclusionPolicyFactory::class);
        $policies->method('current')->willReturn(ScanExclusionPolicy::none());
        $search = new FileSearch($this->logger, $runOptions, $registry, $policies);
        $discoverer = new BatchFileDiscoverer(
            $runOptions,
            $search,
            new LiveFileSnapshotRepository($this->library, $this->logger, new SqliteRunnerFactory()),
            self::createStub(TitlePathResolver::class),
            self::createStub(MediaTypeClassifier::class),
            $this->logger,
            $state,
            $registry,
            new FilterSqlCompiler(new \App\Core\Utils\LanguageMatcher(new \App\Core\Utils\LanguageUtils())),
            new LiveFileQuery($runOptions, new QueryPathFilter()),
            $this->firstScans(),
        );

        return [$discoverer, $search];
    }

    /**
     * File List Source, who started the run, the task's search mode and the run's filter, with
     * the source the run reads and whether it finds a file no scan has read.
     *
     * @return iterable<string, array{string, bool, string, list<string>, string, bool}>
     */
    public static function fileSources(): iterable
    {
        yield 'Automatic walks for a trigger' => ['automatic', false, SearchMode::QUERY, [], SearchMode::FILESYSTEM, true];
        yield 'Automatic walks a filtered run for a trigger' => ['automatic', false, SearchMode::FILESYSTEM, ['mediainfo:Video.Format=HEVC'], SearchMode::FILESYSTEM, true];
        yield 'Automatic runs the task query for a person' => ['automatic', true, SearchMode::QUERY, [], SearchMode::QUERY, false];
        yield 'Automatic reads a filtered run from the library for a person' => ['automatic', true, SearchMode::FILESYSTEM, ['mediainfo:Video.Format=HEVC'], SearchMode::DATABASE, false];
        yield 'Automatic walks an unfiltered filesystem task for a person' => ['automatic', true, SearchMode::FILESYSTEM, [], SearchMode::FILESYSTEM, true];
        yield 'Disk walks a query task for a person' => ['disk', true, SearchMode::QUERY, [], SearchMode::FILESYSTEM, true];
        yield 'Disk walks a filtered run for a person' => ['disk', true, SearchMode::FILESYSTEM, ['mediainfo:Video.Format=HEVC'], SearchMode::FILESYSTEM, true];
        yield 'Library Database lists a filesystem task for a trigger' => ['database', false, SearchMode::FILESYSTEM, [], SearchMode::DATABASE, false];
        yield 'Library Database runs the task query for a trigger' => ['database', false, SearchMode::QUERY, [], SearchMode::QUERY, false];
        yield 'Automatic reads a database task from the library for a person' => ['automatic', true, SearchMode::DATABASE, [], SearchMode::DATABASE, false];
        yield 'Automatic walks a database task for a trigger' => ['automatic', false, SearchMode::DATABASE, [], SearchMode::FILESYSTEM, true];
        yield 'Disk walks a database task for a person' => ['disk', true, SearchMode::DATABASE, [], SearchMode::FILESYSTEM, true];
    }

    /**
     * A database task that a person runs on Automatic over a folder outside every library, such
     * as a work folder that no scan lists, walks it, because the library database lists none of its
     * files. The same run over a library folder reads the library.
     */
    public function testADatabaseTaskWalksAFolderOutsideEveryLibrary(): void
    {
        $runOptions = RunOptionsFactory::with(['include_extensions' => ['mkv', 'mp4'], 'directories' => [$this->root . '/Work Folder']]);
        $runOptions->setStartedByPersonOrSchedule(true);
        [$discoverer] = $this->discoverer($runOptions, new ProcessState());
        $processor = self::createStub(ProcessorInterface::class);
        $processor->method('getDefaultSearchMode')->willReturn(SearchMode::DATABASE);
        $mode = SearchMode::resolve($runOptions, SearchMode::DATABASE);

        self::assertSame(SearchMode::FILESYSTEM, $discoverer->source($processor, $mode));
        self::assertContains($this->root . '/Work Folder/staged.mkv', $discoverer->discover($processor, $mode));

        $library = RunOptionsFactory::with(['include_extensions' => ['mkv', 'mp4'], 'directories' => [$this->root . '/Library']]);
        $library->setStartedByPersonOrSchedule(true);
        [$reads] = $this->discoverer($library, new ProcessState());
        self::assertSame(SearchMode::DATABASE, $reads->source($processor, SearchMode::resolve($library, SearchMode::DATABASE)));
    }

    /**
     * A database task that a person runs on Automatic over a library whose first scan has not
     * finished walks it, because the library database does not hold that library's files yet,
     * and a failed read of the first scans walks too, rather than miss a file.
     */
    public function testADatabaseTaskWalksALibraryWhoseFirstScanHasNotFinished(): void
    {
        $unscanned = $this->root . '/Library/Show é/Season 01/new.mkv';
        file_put_contents($unscanned, 'media');
        $processor = self::createStub(ProcessorInterface::class);
        $processor->method('getDefaultSearchMode')->willReturn(SearchMode::DATABASE);
        foreach ([Result::successWithArray([['id' => 1, 'name' => 'Series']]), Result::databaseFailure('The read failed.')] as $answer) {
            $this->pendingFirstScans = $answer;
            $runOptions = RunOptionsFactory::with(['include_extensions' => ['mkv', 'mp4'], 'directories' => [$this->root . '/Library']]);
            $runOptions->setStartedByPersonOrSchedule(true);
            [$discoverer] = $this->discoverer($runOptions, new ProcessState());
            $mode = SearchMode::resolve($runOptions, SearchMode::DATABASE);

            self::assertSame(SearchMode::FILESYSTEM, $discoverer->source($processor, $mode));
            self::assertContains($unscanned, $discoverer->discover($processor, $mode));
        }
    }

    /**
     * A query-mode task that a person or a schedule runs on Automatic over a folder outside every
     * library, or over a library whose first scan has not finished, walks the folder as a database
     * task does, because the library database does not hold the files there yet. A walk passes the
     * task every file, so the task checks each file itself rather than trust a query that did not run.
     */
    public function testAQueryTaskWalksWhereTheLibraryDoesNotHoldTheFiles(): void
    {
        $workFile = $this->root . '/Work Folder/new.mkv';
        $libraryFile = $this->root . '/Library/Show é/Season 01/new.mkv';
        file_put_contents($workFile, 'media');
        file_put_contents($libraryFile, 'media');
        $processor = self::createStub(ProcessorInterface::class);
        $processor->method('getDefaultSearchMode')->willReturn(SearchMode::QUERY);
        $processor->method('getSearchQuery')->willReturn(new BuiltQuery('SELECT mf.file_path FROM media_files mf WHERE mf.deleted_at IS NULL', []));
        foreach ([
            'a folder outside every library' => [$this->root . '/Work Folder', Result::successWithArray([]), $workFile],
            'a library whose first scan has not finished' => [$this->root . '/Library', Result::successWithArray([['id' => 1, 'name' => 'Series']]), $libraryFile],
            'a failed read of the first scans' => [$this->root . '/Library', Result::databaseFailure('The read failed.'), $libraryFile],
        ] as $case => [$folder, $pending, $unscanned]) {
            $this->pendingFirstScans = $pending;
            $runOptions = RunOptionsFactory::with(['include_extensions' => ['mkv', 'mp4'], 'directories' => [$folder]]);
            $runOptions->setStartedByPersonOrSchedule(true);
            [$discoverer] = $this->discoverer($runOptions, new ProcessState());
            $mode = SearchMode::resolve($runOptions, SearchMode::QUERY);

            self::assertSame(SearchMode::FILESYSTEM, $discoverer->source($processor, $mode), $case);
            self::assertContains($unscanned, $discoverer->discover($processor, $mode), $case);
            self::assertFalse(SearchMode::filesComeFromQuery($runOptions, $processor), $case . ': the task trusts a query that did not run.');
        }

        $this->pendingFirstScans = Result::successWithArray([]);
        $library = RunOptionsFactory::with(['include_extensions' => ['mkv', 'mp4'], 'directories' => [$this->root . '/Library']]);
        $library->setStartedByPersonOrSchedule(true);
        [$reads] = $this->discoverer($library, new ProcessState());
        self::assertSame(SearchMode::QUERY, $reads->source($processor, SearchMode::resolve($library, SearchMode::QUERY)));
        self::assertTrue(SearchMode::filesComeFromQuery($library, $processor));
    }

    /**
     * A filesystem task's filtered run that a person starts on Automatic reads the library only
     * once every library it reaches has finished its first scan, because before that the
     * database does not hold the library's files, and a walk finds them.
     */
    public function testAFilteredRunWalksALibraryWhoseFirstScanHasNotFinished(): void
    {
        $unscanned = $this->root . '/Library/Show é/Season 01/new.mkv';
        file_put_contents($unscanned, 'media');
        $this->pendingFirstScans = Result::successWithArray([['id' => 1, 'name' => 'Series']]);
        $runOptions = RunOptionsFactory::with(['include_extensions' => ['mkv', 'mp4'], 'directories' => [$this->root . '/Library'], 'filters' => ['mediainfo:Video.Format=HEVC']]);
        $runOptions->setStartedByPersonOrSchedule(true);
        [$discoverer] = $this->discoverer($runOptions, new ProcessState());
        $processor = self::createStub(ProcessorInterface::class);

        self::assertSame(SearchMode::FILESYSTEM, $discoverer->source($processor, SearchMode::FILESYSTEM));
        self::assertContains($unscanned, $discoverer->discover($processor, SearchMode::FILESYSTEM));
    }

    /**
     * A run that names no folder and is not a run over every library has nothing to walk, so a
     * library whose first scan has not finished leaves a library read as it is rather than turn
     * it into a walk that finds nothing.
     */
    public function testARunWithNoTargetKeepsReadingTheLibrary(): void
    {
        $this->pendingFirstScans = Result::successWithArray([['id' => 1, 'name' => 'Series']]);
        foreach ([SearchMode::QUERY, SearchMode::DATABASE] as $taskMode) {
            $runOptions = RunOptionsFactory::with(['include_extensions' => ['mkv', 'mp4']]);
            $runOptions->setStartedByPersonOrSchedule(true);
            [$discoverer] = $this->discoverer($runOptions, new ProcessState());
            $processor = self::createStub(ProcessorInterface::class);
            $processor->method('getDefaultSearchMode')->willReturn($taskMode);

            self::assertNotSame(SearchMode::FILESYSTEM, $discoverer->source($processor, SearchMode::resolve($runOptions, $taskMode)), $taskMode);
        }
    }

    /** @param list<string> $filters */
    #[DataProvider('fileSources')]
    public function testAFileNoScanHasReadIsFoundOnlyByAWalk(string $fileSource, bool $startedByPerson, string $taskMode, array $filters, string $source, bool $findsUnscanned): void
    {
        $unscanned = $this->root . '/Library/Show é/Season 01/new.mkv';
        file_put_contents($unscanned, 'media');
        $runOptions = RunOptionsFactory::with(['include_extensions' => ['mkv', 'mp4'], 'directories' => [$this->root . '/Library'], 'file_source' => $fileSource, 'filters' => $filters]);
        $runOptions->setStartedByPersonOrSchedule($startedByPerson);
        [$discoverer] = $this->discoverer($runOptions, new ProcessState());
        $processor = self::createStub(ProcessorInterface::class);
        $processor->method('getDefaultSearchMode')->willReturn($taskMode);
        $processor->method('getSearchQuery')->willReturn(new BuiltQuery('SELECT mf.file_path FROM media_files mf WHERE mf.deleted_at IS NULL'));
        $mode = SearchMode::resolve($runOptions, $taskMode);

        self::assertSame($source, $discoverer->source($processor, $mode));
        $files = $discoverer->discover($processor, $mode);
        self::assertSame($findsUnscanned, in_array($unscanned, $files, true));
        self::assertContains($this->root . '/Library/Show é/Season 01/one.mkv', $files);
    }

    /**
     * Required Paths are regular expressions or text tested on the whole path, so a run that
     * reads the library keeps what a walk keeps.
     *
     * @return iterable<string, array{string, list<string>}>
     */
    public static function requiredPaths(): iterable
    {
        foreach ([SearchMode::FILESYSTEM, SearchMode::DATABASE, SearchMode::QUERY] as $mode) {
            yield $mode . ' text' => [$mode, ['Season 01']];
            yield $mode . ' regex' => [$mode, ['/season 0[1]/i']];
        }
    }

    /** @param list<string> $required */
    #[DataProvider('requiredPaths')]
    public function testRequiredPathsKeepWhatAWalkKeeps(string $mode, array $required): void
    {
        $runOptions = RunOptionsFactory::with(['include_extensions' => ['mkv', 'mp4'], 'directories' => [$this->root . '/Library'], 'include_paths' => $required]);
        [$discoverer] = $this->discoverer($runOptions, new ProcessState());
        $processor = self::createStub(ProcessorInterface::class);
        $processor->method('getSearchQuery')->willReturnCallback(static function () use ($runOptions): BuiltQuery {
            $query = new LiveFileQuery($runOptions, new QueryPathFilter());

            return $query->select($query->hasTrack('mediainfo_video_tracks', 'mv', SqlFragment::raw('1 = 1')), new SqlPlaceholderAllocator());
        });

        self::assertSame([$this->root . '/Library/Show é/Season 01/one.mkv'], $discoverer->discover($processor, $mode));
    }

    /** The banner names the plain listing for a query-mode task that has no query of its own. */
    public function testAQueryModeTaskWithNoQueryReadsTheListing(): void
    {
        $runOptions = RunOptionsFactory::with(['include_extensions' => ['mkv', 'mp4'], 'directories' => [$this->root . '/Library']]);
        [$discoverer] = $this->discoverer($runOptions, new ProcessState());
        $processor = self::createStub(ProcessorInterface::class);
        $processor->method('getSearchQuery')->willReturn(null);

        self::assertSame(SearchMode::DATABASE, $discoverer->source($processor, SearchMode::QUERY));
        self::assertSame([$this->root . '/Library/Show é/Season 01/one.mkv', $this->root . '/Library/Show é/Season 02/二.mp4', $this->root . '/Library/excluded/skip.mkv'], $discoverer->discover($processor, SearchMode::QUERY));
    }

    /**
     * The task mode, the run's filter and the files a database read of `Library/Show é` finds.
     *
     * @return iterable<string, array{string, list<string>, list<string>}>
     */
    public static function libraryReadsOfAFolder(): iterable
    {
        yield 'the live listing' => [SearchMode::DATABASE, [], ['Library/Show é/Season 01/one.mkv', 'Library/Show é/Season 02/二.mp4']];
        yield "the task's query" => [SearchMode::QUERY, [], ['Library/Show é/Season 01/one.mkv', 'Library/Show é/Season 02/二.mp4']];
        yield 'a filtered walk read from the library' => [SearchMode::FILESYSTEM, ['mediainfo:Video.Format=HEVC'], ['Library/Show é/Season 01/one.mkv']];
    }

    /**
     * On Windows and macOS a folder named in another case is the folder a walk reads, so a
     * run that reads the library finds what it finds under the stored spelling.
     *
     * @param list<string> $filters
     * @param list<string> $expected
     */
    #[DataProvider('libraryReadsOfAFolder')]
    public function testAFolderNamedInAnotherCaseReadsTheLibrarysFiles(string $taskMode, array $filters, array $expected): void
    {
        if (!HostPlatform::current()->hasCaseInsensitiveNames()) {
            self::markTestSkipped('Only a host that matches names in any case reads a miscased folder.');
        }
        $read = function (string $folder) use ($taskMode, $filters): array {
            $runOptions = RunOptionsFactory::with(['include_extensions' => ['mkv', 'mp4'], 'directories' => [$folder], 'filters' => $filters]);
            $state = new ProcessState();
            [$discoverer] = $this->discoverer($runOptions, $state);
            $processor = self::createStub(ProcessorInterface::class);
            $processor->method('getDefaultSearchMode')->willReturn($taskMode);
            // Built when the run asks, from the run's folders, as every query-mode task builds it.
            $processor->method('getSearchQuery')->willReturnCallback(static function () use ($runOptions): BuiltQuery {
                $query = new LiveFileQuery($runOptions, new QueryPathFilter());

                return $query->select($query->hasTrack('mediainfo_video_tracks', 'mv', SqlFragment::raw('1 = 1')), new SqlPlaceholderAllocator());
            });
            $mode = SearchMode::resolve($runOptions, $taskMode);
            self::assertNotSame(SearchMode::FILESYSTEM, $discoverer->source($processor, $mode));

            return [$discoverer->discover($processor, $mode), $state->getScopeFileCount()];
        };
        $expectedPaths = array_map(fn(string $path): string => $this->root . '/' . $path, $expected);

        self::assertSame([$expectedPaths, 3], $read($this->root . '/Library/Show é'));
        self::assertSame([$expectedPaths, 3], $read($this->root . "/LIBRARY/SHOW \u{00C9}"));
    }

    /**
     * A walk of a folder named in another case walks the folder the library stores, so its files
     * carry the paths of the library's rows. On a Linux disk that finds names in any case, such as
     * an ext4 casefold folder or a CIFS share, a walk of the typed spelling gave each file a path
     * no row holds, and the run listed it as a new file. The walk over every file and the walk
     * by pages read the same folder.
     */
    public function testAWalkOfAFolderNamedInAnotherCaseWalksTheFolderTheLibraryStores(): void
    {
        if (!is_dir($this->root . '/library/SHOW é')) {
            // Links of the other spelling stand for a disk that finds a name in any case.
            symlink($this->root . '/Library', $this->root . '/library');
            symlink($this->root . '/Library/Show é', $this->root . '/Library/SHOW é');
        }
        $expected = [$this->root . '/Library/Show é/Season 01/one.mkv', $this->root . '/Library/Show é/Season 02/二.mp4', $this->root . '/Library/Show é/loose.mkv'];
        $walk = function (bool $byPages): array {
            $runOptions = RunOptionsFactory::with(['include_extensions' => ['mkv', 'mp4'], 'directories' => [$this->root . '/library/SHOW é']]);
            [$discoverer] = $this->discoverer($runOptions, new ProcessState());
            $processor = self::createStub(ProcessorInterface::class);
            $processor->method('getDefaultSearchMode')->willReturn(SearchMode::FILESYSTEM);
            self::assertSame(SearchMode::FILESYSTEM, $discoverer->source($processor, SearchMode::FILESYSTEM));
            if (!$byPages) {
                $found = $discoverer->discover($processor, SearchMode::FILESYSTEM);
                sort($found);

                return [$found, $runOptions->getDirectories()];
            }
            $found = [];
            $list = self::createStub(RunList::class);
            $list->method('found')->willReturnCallback(static function (string $path) use (&$found): Result {
                $found[] = $path;

                return Result::success('');
            });
            $list->method('forget')->willReturn(Result::success(''));
            $list->method('scopeCount')->willReturn(Result::successWithInt(3));
            self::assertTrue($discoverer->listInto($processor, SearchMode::FILESYSTEM, $list)->isSuccess());
            sort($found);

            return [$found, $runOptions->getDirectories()];
        };
        sort($expected);

        self::assertSame([$expected, [$this->root . '/Library/Show é']], $walk(false));
        self::assertSame([$expected, [$this->root . '/Library/Show é']], $walk(true));
    }

    /** @return iterable<string, array{string, list<array{paths: list<string>, mode: string, label: string, meta: array<string, string|null>}>}> */
    public static function groupedBatches(): iterable
    {
        yield 'all' => [BatchMode::ALL, [['paths' => ['show/Season 01/a.mkv', 'show/Season 01/b.mkv', 'show/Season 02/c.mkv', 'show/d.mkv', 'movie/e.mkv'], 'mode' => 'all', 'label' => 'all', 'meta' => []]]];
        yield 'title' => [BatchMode::TITLE, [
            ['paths' => ['show/Season 01/a.mkv', 'show/Season 01/b.mkv', 'show/Season 02/c.mkv', 'show/d.mkv'], 'mode' => 'title', 'label' => 'show', 'meta' => ['titlePath' => 'show']],
            ['paths' => ['movie/e.mkv'], 'mode' => 'title', 'label' => 'movie', 'meta' => ['titlePath' => 'movie']],
        ]];
        yield 'season' => [BatchMode::SEASON, [
            ['paths' => ['show/Season 01/a.mkv', 'show/Season 01/b.mkv'], 'mode' => 'season', 'label' => 'show - Season 01', 'meta' => ['titlePath' => 'show', 'seasonKey' => 'Season 01']],
            ['paths' => ['show/Season 02/c.mkv'], 'mode' => 'season', 'label' => 'show - Season 02', 'meta' => ['titlePath' => 'show', 'seasonKey' => 'Season 02']],
            ['paths' => ['show/d.mkv'], 'mode' => 'season', 'label' => 'show - Unknown Season', 'meta' => ['titlePath' => 'show', 'seasonKey' => 'Unknown Season']],
            ['paths' => ['movie/e.mkv'], 'mode' => 'season', 'label' => 'movie - 0', 'meta' => ['titlePath' => 'movie', 'seasonKey' => null]],
        ]];
    }

    /** @param list<array{paths: list<string>, mode: string, label: string, meta: array<string, string|null>}> $expected */
    #[DataProvider('groupedBatches')]
    public function testBatchesPreserveMembershipAndGroupingMetadata(string $mode, array $expected): void
    {
        $titles = self::createStub(TitlePathResolver::class);
        $titles->method('getTitlePath')->willReturnCallback(static fn(string $path): string => explode('/', $path)[0]);
        $titles->method('extractSeasonFolder')->willReturnCallback(static fn(string $path): string => str_contains($path, '/Season ') ? explode('/', $path)[1] : '');
        $types = self::createStub(MediaTypeClassifier::class);
        $types->method('getMediaKind')->willReturnCallback(static fn(string $path): ?MediaKind => match (explode('/', $path)[0]) {
            'movie' => MediaKind::Movie,
            'show'  => MediaKind::Series,
            default => null,
        });
        $discoverer = new BatchFileDiscoverer(RunOptionsFactory::with(), self::createStub(FileSearch::class), self::createStub(LiveFileSnapshotRepository::class), $titles, $types, $this->logger, new ProcessState(), self::createStub(LibraryRegistry::class), new FilterSqlCompiler(new \App\Core\Utils\LanguageMatcher(new \App\Core\Utils\LanguageUtils())), new LiveFileQuery(RunOptionsFactory::with(), new QueryPathFilter()), self::noFirstScanPending());
        self::assertSame([$expected, []], [iterator_to_array($discoverer->buildBatches(['show/Season 01/a.mkv', 'show/Season 01/b.mkv', 'show/Season 02/c.mkv', 'show/d.mkv', 'movie/e.mkv'], $mode)), iterator_to_array($discoverer->buildBatches([], $mode))]);
    }

    /** First scans that every library has finished. */
    private static function noFirstScanPending(): LibraryFirstScans
    {
        $firstScans = self::createStub(LibraryFirstScans::class);
        $firstScans->method('pendingFor')->willReturn(Result::successWithArray([]));

        return $firstScans;
    }

    /** The first scans {@see discoverer()} reports: none pending, unless a test set libraries or a failure. */
    private function firstScans(): LibraryFirstScans
    {
        $firstScans = self::createStub(LibraryFirstScans::class);
        $firstScans->method('pendingFor')->willReturn($this->pendingFirstScans);

        return $firstScans;
    }

}
