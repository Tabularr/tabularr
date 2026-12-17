<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Batch\Processors;

use App\Config\Cli\RunOptions;
use App\Config\Model\MediaKind;
use App\Config\Registry\LibraryRegistry;
use App\Core\Database\BuiltQuery;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Library\Files\LiveFileSnapshotRepository;
use App\Library\Libraries\LibraryFirstScans;
use App\Library\Paths\MediaTypeClassifier;
use App\Library\Paths\TitlePathResolver;
use App\Library\Scanner\FileSearch;
use App\MediaInfo\Filter\FilterSqlCompiler;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Utils\QueryPathFilter;
use App\Tasks\Batch\Contracts\BatchProgressListener;
use App\Tasks\Batch\Contracts\CarriesSidecarsInterface;
use App\Tasks\Batch\Contracts\NarrowsFoundFilesInterface;
use App\Tasks\Batch\Contracts\OrdersFoundFilesInterface;
use App\Tasks\Batch\Contracts\ProcessorInterface;
use App\Tasks\Batch\Contracts\ProvidesOwnFilesInterface;
use App\Tasks\Batch\Locking\FileMutationClaim;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Models\BatchMode;
use App\Tasks\Batch\Models\ProcessState;
use App\Tasks\Batch\Models\SearchMode;
use App\Tasks\Batch\Processors\BatchFileDiscoverer;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Facts\LiveFileQuery;
use App\Tasks\Jobs\TaskQueueRepository;
use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use PHPUnit\Framework\TestCase;
use Tests\Support\RunOptionsFactory;

final class BatchFileDiscovererTest extends TestCase
{
    use \Tests\Support\Temp\CreatesTemporaryDirectories;

    public function testFilesystemDiscoveryRetainsItsScopeBeforeInputRules(): void
    {
        $search = $this->createMock(FileSearch::class);
        $search->expects($this->once())->method('search');
        $search->method('getTotalFiles')->willReturn(2);
        $search->method('getScopeFileCount')->willReturn(12);
        $search->method('getFiles')->willReturn(['/a.mkv', '/b.mkv']);
        $search->expects($this->once())->method('clear');
        $state = new ProcessState();
        $discoverer = new BatchFileDiscoverer(
            self::createStub(RunOptions::class),
            $search,
            self::createStub(LiveFileSnapshotRepository::class),
            self::createStub(TitlePathResolver::class),
            self::createStub(MediaTypeClassifier::class),
            self::createStub(LoggerInterface::class),
            $state,
            self::createStub(LibraryRegistry::class),
            new FilterSqlCompiler(new \App\Core\Utils\LanguageMatcher(new \App\Core\Utils\LanguageUtils())),
            new LiveFileQuery(RunOptionsFactory::with(), new QueryPathFilter()),
            self::noFirstScanPending(),
        );

        self::assertSame(['/a.mkv', '/b.mkv'], $discoverer->discover(self::createStub(ProcessorInterface::class), SearchMode::FILESYSTEM));
        self::assertSame(12, $state->getScopeFileCount());
        self::assertSame(2, $state->getTotalItems());
    }

    public function testAProcessorThatTakesFewerFilesIsCountedByThem(): void
    {
        $search = $this->createMock(FileSearch::class);
        $search->expects($this->once())->method('search');
        $search->method('getTotalFiles')->willReturn(3);
        $search->method('getFiles')->willReturn([3 => '/A/1.mkv', 4 => '/A/2.mkv', 5 => '/B/1.mkv']);
        $state = new ProcessState();
        $processor = self::createStubForIntersectionOfInterfaces([ProcessorInterface::class, NarrowsFoundFilesInterface::class]);
        self::assertInstanceOf(ProcessorInterface::class, $processor);
        $processor->method('narrowFoundFiles')->willReturnCallback(static function (array $files): array {
            self::assertSame(['/A/1.mkv', '/A/2.mkv', '/B/1.mkv'], $files);

            return ['/A/1.mkv', '/B/1.mkv'];
        });
        $discoverer = new BatchFileDiscoverer(
            self::createStub(RunOptions::class),
            $search,
            self::createStub(LiveFileSnapshotRepository::class),
            self::createStub(TitlePathResolver::class),
            self::createStub(MediaTypeClassifier::class),
            self::createStub(LoggerInterface::class),
            $state,
            self::createStub(LibraryRegistry::class),
            new FilterSqlCompiler(new \App\Core\Utils\LanguageMatcher(new \App\Core\Utils\LanguageUtils())),
            new LiveFileQuery(RunOptionsFactory::with(), new QueryPathFilter()),
            self::noFirstScanPending(),
        );

        self::assertSame(['/A/1.mkv', '/B/1.mkv'], $discoverer->discover($processor, SearchMode::FILESYSTEM));
        self::assertSame(2, $state->getTotalItems());
        self::assertSame(2, $state->getScopeFileCount(), 'A file that was narrowed away is not one the input rules left out.');
    }

    /**
     * A named file that is gone from disk is an item of a run the worker starts, after the files
     * the processor took and ordered, so the item check lists it as a row "File not found",
     * skipped, and the run counts it. On the command line it stays a file the run did not see.
     */
    public function testANamedFileThatIsGoneIsAnItemOfTheRunAfterTheFilesItFound(): void
    {
        $search = self::createStub(FileSearch::class);
        $search->method('getTotalFiles')->willReturn(2);
        $search->method('getScopeFileCount')->willReturn(2);
        $search->method('getFiles')->willReturn(['/A/1.mkv', '/A/2.mkv']);
        $search->method('getUnseenFiles')->willReturn(['/A/gone.mkv', '/silent/3.mkv']);
        $search->method('getMissingFiles')->willReturn(['/A/gone.mkv']);
        $state = new ProcessState();
        $processor = self::createStubForIntersectionOfInterfaces([ProcessorInterface::class, NarrowsFoundFilesInterface::class]);
        self::assertInstanceOf(ProcessorInterface::class, $processor);
        $processor->method('narrowFoundFiles')->willReturnCallback(static function (array $files): array {
            self::assertSame(['/A/1.mkv', '/A/2.mkv'], $files, 'The processor narrows the files on disk only.');

            return $files;
        });
        $discoverer = new BatchFileDiscoverer(
            self::createStub(RunOptions::class),
            $search,
            self::createStub(LiveFileSnapshotRepository::class),
            self::createStub(TitlePathResolver::class),
            self::createStub(MediaTypeClassifier::class),
            self::createStub(LoggerInterface::class),
            $state,
            self::createStub(LibraryRegistry::class),
            new FilterSqlCompiler(new \App\Core\Utils\LanguageMatcher(new \App\Core\Utils\LanguageUtils())),
            new LiveFileQuery(RunOptionsFactory::with(), new QueryPathFilter()),
            self::noFirstScanPending(),
        );

        self::assertSame(['/A/1.mkv', '/A/2.mkv'], $discoverer->discover($processor, SearchMode::FILESYSTEM), 'The command line names a gone file as one it did not see.');
        self::assertSame(['/A/gone.mkv', '/silent/3.mkv'], $state->getUnseenFiles());

        self::assertSame(['/A/1.mkv', '/A/2.mkv', '/A/gone.mkv'], $discoverer->discover($processor, SearchMode::FILESYSTEM, listsGoneFiles: true));
        self::assertSame(3, $state->getTotalItems());
        self::assertSame(3, $state->getScopeFileCount());
        self::assertSame(['/silent/3.mkv'], $state->getUnseenFiles());
    }

    /** A processor that orders its files gets them in its order, and the run counts them all. */
    public function testAProcessorOrdersTheFilesTheRunFound(): void
    {
        $search = self::createStub(FileSearch::class);
        $search->method('getTotalFiles')->willReturn(3);
        $search->method('getScopeFileCount')->willReturn(3);
        $search->method('getFiles')->willReturn([3 => '/A/1.en.srt', 4 => '/A/1.mkv', 5 => '/B/1.mkv']);
        $state = new ProcessState();
        $processor = self::createStubForIntersectionOfInterfaces([ProcessorInterface::class, OrdersFoundFilesInterface::class]);
        self::assertInstanceOf(ProcessorInterface::class, $processor);
        $processor->method('orderFoundFiles')->willReturnCallback(static function (array $files): array {
            self::assertSame(['/A/1.en.srt', '/A/1.mkv', '/B/1.mkv'], $files);

            return ['/A/1.mkv', '/A/1.en.srt', '/B/1.mkv'];
        });
        $discoverer = new BatchFileDiscoverer(
            self::createStub(RunOptions::class),
            $search,
            self::createStub(LiveFileSnapshotRepository::class),
            self::createStub(TitlePathResolver::class),
            self::createStub(MediaTypeClassifier::class),
            self::createStub(LoggerInterface::class),
            $state,
            self::createStub(LibraryRegistry::class),
            new FilterSqlCompiler(new \App\Core\Utils\LanguageMatcher(new \App\Core\Utils\LanguageUtils())),
            new LiveFileQuery(RunOptionsFactory::with(), new QueryPathFilter()),
            self::noFirstScanPending(),
        );

        self::assertSame(['/A/1.mkv', '/A/1.en.srt', '/B/1.mkv'], $discoverer->discover($processor, SearchMode::FILESYSTEM));
        self::assertSame(3, $state->getTotalItems());
    }

    /**
     * A run of a task that takes sidecars along with their video gets the videos and the files
     * no video owns, and counts only those, while any other task gets every file it found.
     */
    public function testARunThatCarriesSidecarsTakesNoSidecarAsAFileOfItsOwn(): void
    {
        $season = $this->createTemporaryDirectory('discover-sidecars');
        $names = ['Show - S01E01.mkv', 'Show - S01E01.nfo', 'Show - S01E01.en.srt', 'Show - S01E01-thumb.jpg', 'Show - S01E02.mkv', 'Show - S01E02.nfo', 'tvshow.nfo'];
        foreach ($names as $name) {
            file_put_contents($season . '/' . $name, $name);
        }
        $found = array_map(static fn(string $name): string => $season . '/' . $name, $names);

        $carrying = self::createStubForIntersectionOfInterfaces([ProcessorInterface::class, CarriesSidecarsInterface::class]);
        self::assertInstanceOf(ProcessorInterface::class, $carrying);
        $state = new ProcessState();
        self::assertSame(
            [$season . '/Show - S01E01.mkv', $season . '/Show - S01E02.mkv', $season . '/tvshow.nfo'],
            $this->discovererFinding($found, $state)->discover($carrying, SearchMode::FILESYSTEM),
        );
        self::assertSame(3, $state->getTotalItems());
        self::assertSame(7, $state->getScopeFileCount(), 'The scope is what the run saw before it chose its files.');

        $plain = new ProcessState();
        self::assertSame($found, $this->discovererFinding($found, $plain)->discover(self::createStub(ProcessorInterface::class), SearchMode::FILESYSTEM));
        self::assertSame(7, $plain->getTotalItems());
    }

    /**
     * The files a stopped run's row names that another run moves now, or that wait for a later
     * run, are no files of a run that carries sidecars, so it never renames one under the old name
     * of its video. A folder the row names stands for every file below it, and a run of a task
     * that carries no sidecars keeps them.
     */
    public function testARunThatCarriesSidecarsLeavesOutTheFilesAStoppedRunsRowNames(): void
    {
        $season = $this->createTemporaryDirectory('discover-left-out');
        mkdir($season . '/Show - S01E01 Old.trickplay');
        $names = ['Show - S01E01 New.mkv', 'Show - S01E01 Old.en.srt', 'Show - S01E01 Old-thumb.jpg', 'Show - S01E01 Old.trickplay/0.jpg', 'Show - S01E02.mkv'];
        foreach ($names as $name) {
            file_put_contents($season . '/' . $name, $name);
        }
        $found = array_map(static fn(string $name): string => $season . '/' . $name, $names);
        $leftOut = [$season . '/Show - S01E01 Old.en.srt', $season . '/Show - S01E01 Old-thumb.jpg', $season . '/Show - S01E01 Old.trickplay'];

        $carrying = self::createStubForIntersectionOfInterfaces([ProcessorInterface::class, CarriesSidecarsInterface::class]);
        self::assertInstanceOf(ProcessorInterface::class, $carrying);
        $state = new ProcessState();
        self::assertSame(
            [$season . '/Show - S01E01 New.mkv', $season . '/Show - S01E02.mkv'],
            $this->discovererFinding($found, $state)->discover($carrying, SearchMode::FILESYSTEM, leftOut: $leftOut),
        );
        self::assertSame(2, $state->getTotalItems());
        self::assertSame($found, $this->discovererFinding($found, new ProcessState())->discover(self::createStub(ProcessorInterface::class), SearchMode::FILESYSTEM, leftOut: $leftOut));
    }

    /** @param list<string> $found */
    private function discovererFinding(array $found, ProcessState $state): BatchFileDiscoverer
    {
        $search = self::createStub(FileSearch::class);
        $search->method('getTotalFiles')->willReturn(count($found));
        $search->method('getScopeFileCount')->willReturn(count($found));
        $search->method('getFiles')->willReturn($found);

        return new BatchFileDiscoverer(
            self::createStub(RunOptions::class),
            $search,
            self::createStub(LiveFileSnapshotRepository::class),
            self::createStub(TitlePathResolver::class),
            self::createStub(MediaTypeClassifier::class),
            self::createStub(LoggerInterface::class),
            $state,
            self::createStub(LibraryRegistry::class),
            new FilterSqlCompiler(new \App\Core\Utils\LanguageMatcher(new \App\Core\Utils\LanguageUtils())),
            new LiveFileQuery(RunOptionsFactory::with(), new QueryPathFilter()),
            self::noFirstScanPending(),
        );
    }

    public function testAllBatchesReindexTheIncomingPathList(): void
    {
        $paths = [4 => '/a.mkv', 8 => '/b.mkv'];
        $batches = iterator_to_array($this->createDiscoverer(self::createStub(RunOptions::class))->buildBatches($paths, BatchMode::ALL));

        self::assertSame([['paths' => ['/a.mkv', '/b.mkv'], 'mode' => BatchMode::ALL, 'label' => 'all', 'meta' => []]], $batches);
    }

    public function testQueryModeKeepsThePreQueryScopeCount(): void
    {
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('getFiles')->willReturn([]);
        $runOptions->method('getDirectories')->willReturn([]);
        $runOptions->method('isRunAll')->willReturn(false);

        $repository = $this->createMock(LiveFileSnapshotRepository::class);
        $repository->expects($this->once())->method('getLiveFileCount')->willReturn(12);
        // The processor's query reaches the repository whole, SQL and its bindings.
        // Passing only the SQL is how a bound value would go missing at this seam.
        $repository->expects($this->once())->method('getLiveFilePathsFromQuery')
            ->with(self::callback(static function (BuiltQuery $query): bool {
                return $query->sql === 'SELECT file_path FROM media_files WHERE deleted_at IS NULL AND file_extension = :v1'
                    && $query->bindings === [':v1' => ['mp4', SQLITE3_TEXT]];
            }))
            ->willReturn(Result::successWithArray(['/media/a.mp4', '/media/b.mp4']));

        $fileSearch = $this->createMock(FileSearch::class);
        $fileSearch->expects($this->once())->method('searchFromPaths')->with(['/media/a.mp4', '/media/b.mp4']);
        $fileSearch->method('getTotalFiles')->willReturn(2);
        $fileSearch->method('getScopeFileCount')->willReturn(2);
        $fileSearch->method('getFiles')->willReturn(['/media/a.mp4', '/media/b.mp4']);
        $fileSearch->expects($this->once())->method('clear');

        $processor = self::createStub(ProcessorInterface::class);
        $processor->method('getSearchQuery')->willReturn(new BuiltQuery(
            'SELECT file_path FROM media_files WHERE deleted_at IS NULL AND file_extension = :v1',
            [':v1' => ['mp4', SQLITE3_TEXT]],
        ));

        $state = new ProcessState();
        $discoverer = new BatchFileDiscoverer(
            $runOptions,
            $fileSearch,
            $repository,
            self::createStub(TitlePathResolver::class),
            self::createStub(MediaTypeClassifier::class),
            self::createStub(LoggerInterface::class),
            $state,
            self::createStub(LibraryRegistry::class),
            new FilterSqlCompiler(new \App\Core\Utils\LanguageMatcher(new \App\Core\Utils\LanguageUtils())),
            new LiveFileQuery(RunOptionsFactory::with(), new QueryPathFilter()),
            self::noFirstScanPending(),
        );

        self::assertSame(['/media/a.mp4', '/media/b.mp4'], $discoverer->discover($processor, SearchMode::QUERY));
        self::assertSame(2, $state->getTotalItems());
        self::assertSame(12, $state->getScopeFileCount());
    }

    /**
     * A processor that provides its own files is asked, and nothing is searched. An upload's
     * files arrive in a staging directory the walk never sees, so a search would find none.
     */
    public function testAProcessorThatProvidesItsOwnFilesIsAskedInsteadOfASearch(): void
    {
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('getFiles')->willReturn(['/media/a.srt']);
        $runOptions->method('getDirectories')->willReturn([]);

        $fileSearch = $this->createMock(FileSearch::class);
        $fileSearch->expects(self::never())->method('search');
        $fileSearch->expects(self::never())->method('searchFromPaths');

        $listener = self::createStub(BatchProgressListener::class);
        $processor = new class implements ProcessorInterface, ProvidesOwnFilesInterface {
            public ?BatchProgressListener $askedWith = null;

            public ?FileMutationClaim $claimedWith = null;

            public function provideFiles(BatchProgressListener $listener, ?FileMutationClaim $claim): array
            {
                $this->askedWith = $listener;
                $this->claimedWith = $claim;

                return ['/media/a.srt', '/media/b.srt'];
            }

            public function settledOutcome(string $path): ?ProcessOutcome
            {
                return null;
            }

            public function getDefaultBatchMode(): string
            {
                return BatchMode::SINGLE;
            }

            public function getDefaultSearchMode(): string
            {
                return SearchMode::FILESYSTEM;
            }

            public function getSearchQuery(): ?BuiltQuery
            {
                return null;
            }

            public function processBatch(BatchContext $batch): void {}

            public function processItem(TaskRunFile $taskRunFile): Result
            {
                return Result::successWithObject(ProcessOutcome::evaluated());
            }

            public function processItemCleanup(TaskRunFile $taskRunFile): void {}
        };

        $state = new ProcessState();
        $discoverer = new BatchFileDiscoverer(
            $runOptions,
            $fileSearch,
            self::createStub(LiveFileSnapshotRepository::class),
            self::createStub(TitlePathResolver::class),
            self::createStub(MediaTypeClassifier::class),
            self::createStub(LoggerInterface::class),
            $state,
            self::createStub(LibraryRegistry::class),
            new FilterSqlCompiler(new \App\Core\Utils\LanguageMatcher(new \App\Core\Utils\LanguageUtils())),
            new LiveFileQuery(RunOptionsFactory::with(), new QueryPathFilter()),
            self::noFirstScanPending(),
        );

        $claim = new FileMutationClaim(self::createStub(TaskQueueRepository::class), self::createStub(LoggerInterface::class), 7, new \App\Tasks\Execution\TaskDeadline(new \Tests\Support\Clock\SettableMonotonicClock()));
        self::assertSame(['/media/a.srt', '/media/b.srt'], $discoverer->discover($processor, SearchMode::FILESYSTEM, $listener, $claim));
        self::assertSame($listener, $processor->askedWith);
        self::assertSame($claim, $processor->claimedWith);
        self::assertSame(2, $state->getTotalItems());
        self::assertSame(2, $state->getScopeFileCount());
    }

    /**
     * A report from the library's history scopes its rows by the run's folders, so it reads
     * them as the library stores them, as a database listing does. On a host that tells names
     * apart by case nothing is read and the folder stays as named.
     */
    public function testAHistoryReportReadsTheRunsFoldersAsTheLibraryStoresThem(): void
    {
        if (!\App\Core\Platform\HostPlatform::current()->hasCaseInsensitiveNames()) {
            self::markTestSkipped('Only a host that matches names in any case spells a folder another way.');
        }
        $root = \App\Core\Utils\PathNormalizer::normalize($this->createTemporaryDirectory('history-spelling'));
        mkdir($root . '/Library/Show Name', 0777, true);
        $runOptions = RunOptionsFactory::with(['directories' => [$root . '/LIBRARY/show name']]);
        $registry = self::createStub(LibraryRegistry::class);
        $registry->method('findLibraryPathForPath')->willReturn(new \App\Config\Model\LibraryPath($root . '/Library', 'series', 1, null, false));
        $processor = new class ($runOptions) implements ProcessorInterface, \App\Tasks\Batch\Contracts\SettlesLibraryFilesInterface {
            public function __construct(private readonly RunOptions $runOptions) {}

            /** It answers with the folders it would read, which is what the test compares. */
            public function provideFiles(BatchProgressListener $listener, ?FileMutationClaim $claim): array
            {
                return array_values($this->runOptions->getDirectories());
            }

            public function settledFile(string $path): ?\App\Tasks\Batch\Results\SettledFile
            {
                return null;
            }

            public function settledOutcome(string $path): ?ProcessOutcome
            {
                return null;
            }

            public function getDefaultBatchMode(): string
            {
                return BatchMode::SINGLE;
            }

            public function getDefaultSearchMode(): string
            {
                return SearchMode::DATABASE;
            }

            public function getSearchQuery(): ?BuiltQuery
            {
                return null;
            }

            public function processBatch(BatchContext $batch): void {}

            public function processItem(TaskRunFile $taskRunFile): Result
            {
                return Result::successWithObject(ProcessOutcome::evaluated());
            }

            public function processItemCleanup(TaskRunFile $taskRunFile): void {}
        };
        $discoverer = new BatchFileDiscoverer(
            $runOptions,
            self::createStub(FileSearch::class),
            self::createStub(LiveFileSnapshotRepository::class),
            self::createStub(TitlePathResolver::class),
            self::createStub(MediaTypeClassifier::class),
            self::createStub(LoggerInterface::class),
            new ProcessState(),
            $registry,
            new FilterSqlCompiler(new \App\Core\Utils\LanguageMatcher(new \App\Core\Utils\LanguageUtils())),
            new LiveFileQuery(RunOptionsFactory::with(), new QueryPathFilter()),
            self::noFirstScanPending(),
        );

        $readFolders = $discoverer->discover($processor, SearchMode::DATABASE);

        self::assertSame([$root . '/Library/Show Name'], $readFolders);
    }

    /**
 * DIRECTORY mode groups by the configured directory, not by each file's own folder.
 *
 * The two sides reach this method spelled differently. The paths come from the
 * walk, which spells every one through {@see \App\Config\LibraryPathSpelling}, one
 * separator convention throughout. The configured directory is the raw string
 * `--dir`, the API, or a preset supplied. Joining the prefix with
 * `DIRECTORY_SEPARATOR` on Windows compares `C:/lib\` against `C:/lib/…` and
 * never matches anything at all.
 *
 * The case-only difference matches only on Windows, which compares paths without case.
 *
 * A miss is silent. It falls through to `dirname()`, so the run still processed the
 * right files, in one batch per deepest folder instead of one per configured
 * directory, each labeled with that folder. The grouping is the only place the
 * difference is visible.
 */
    #[RequiresOperatingSystemFamily('Windows')]
    public function testDirectoryModeGroupsUnderAConfiguredDirectoryWhateverItsSpelling(): void
    {
        $paths = [
            'C:/lib/Anime/Show/ep1.mkv',
            'C:/lib/Anime/Show/Season 02/ep2.mkv',
            'C:/lib/Movies/film.mkv',
        ];

        // As Explorer, the API or --dir hands them over on Windows: native separators, a
        // trailing one on the first, and a case that differs from the walk's spelling.
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('getDirectories')->willReturn(['C:\\lib\\Anime\\', 'c:\\LIB\\movies']);

        $batches = $this->createDiscoverer($runOptions)->buildBatches($paths, BatchMode::DIRECTORY);

        // Labeled with the configured directory in the app's one comparable spelling, not
        // with 'C:/lib/Anime/Show' and 'C:/lib/Anime/Show/Season 02' as two separate batches.
        $byLabel = [];
        foreach ($batches as $batch) {
            $byLabel[$batch['label']] = $batch['paths'];
            self::assertSame($batch['label'], $batch['meta']['directoryPath'] ?? null);
        }

        self::assertSame(['C:/lib/Anime', 'c:/LIB/movies'], array_keys($byLabel));
        self::assertSame(
            ['C:/lib/Anime/Show/ep1.mkv', 'C:/lib/Anime/Show/Season 02/ep2.mkv'],
            $byLabel['C:/lib/Anime'],
        );
        self::assertSame(['C:/lib/Movies/film.mkv'], $byLabel['c:/LIB/movies']);
    }

    /**
 * A file no configured directory owns still has to land somewhere, and nesting has to
 * resolve to the inner directory. Otherwise a run scoped to both a library and a folder
 * inside it batches the folder's files under the library.
 */
    public function testTheDeepestConfiguredDirectoryWinsAndAnUnownedFileFallsBackToItsParent(): void
    {
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('getDirectories')->willReturn(['/lib', '/lib/Anime']);

        $batches = $this->createDiscoverer($runOptions)->buildBatches(
            ['/lib/Anime/ep.mkv', '/lib/Other/ep.mkv', '/elsewhere/loose.mkv'],
            BatchMode::DIRECTORY,
        );

        $byLabel = [];
        foreach ($batches as $batch) {
            $byLabel[$batch['label']] = $batch['paths'];
        }

        self::assertSame(['/lib/Anime/ep.mkv'], $byLabel['/lib/Anime'] ?? null);
        self::assertSame(['/lib/Other/ep.mkv'], $byLabel['/lib'] ?? null);
        self::assertSame(['/elsewhere/loose.mkv'], $byLabel['/elsewhere'] ?? null);
    }

    /**
 * Batches are produced lazily. The one production caller
 * ({@see \App\Tasks\Batch\Processors\BatchProcessor::run()}) only foreaches
 * them. Materializing the list cost a second full copy of the run on top of
 * the file list it already holds, measured at about +95 MB in SINGLE mode on a
 * 138,000-file library, where each batch is a 4-key array wrapping one path.
 *
 * The assertion is on memory, not on the return type. A generator that built the
 * whole list internally and then yielded from it would pass an
 * `assertInstanceOf(Generator::class)` check while holding the memory this
 * removes. That mutation slips past the type check, which is why this test
 * measures instead.
 *
 * The gap it discriminates is about 30x, not a few KB. At 100,000 paths an eager
 * SINGLE build costs about 65 MB against a ceiling of 2 MB here, so arena reuse
 * and suite-order noise cannot flip it.
 */
    public function testSingleModeBatchesAreProducedLazily(): void
    {
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('getDirectories')->willReturn([]);

        $paths = [];
        for ($i = 0; $i < 100000; $i++) {
            $paths[] = sprintf('/lib/f%06d.mkv', $i);
        }

        $discoverer = $this->createDiscoverer($runOptions);
        $before = memory_get_usage(true);

        $consumed = 0;
        foreach ($discoverer->buildBatches($paths, BatchMode::SINGLE) as $batch) {
            $consumed++;
            self::assertSame(['/lib/f000000.mkv'], $batch['paths']);
            self::assertSame('f000000.mkv', $batch['label']);
            break;
        }

        $grew = memory_get_usage(true) - $before;

        self::assertSame(1, $consumed);
        self::assertLessThan(
            2 * 1024 * 1024,
            $grew,
            sprintf(
                'consuming one batch of %d must not build the rest; grew by %s MB',
                count($paths),
                number_format($grew / 1048576, 1),
            ),
        );
    }

    /** Laziness must not change what comes out: every file still gets its own batch. */
    public function testSingleModeStillYieldsOneBatchPerFileInOrder(): void
    {
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('getDirectories')->willReturn([]);

        $paths = ['/lib/a.mkv', '/lib/b.mkv', '/lib/c.mkv'];

        $labels = [];
        foreach ($this->createDiscoverer($runOptions)->buildBatches($paths, BatchMode::SINGLE) as $batch) {
            $labels[] = $batch['label'];
            self::assertSame(BatchMode::SINGLE, $batch['mode']);
        }

        self::assertSame(['a.mkv', 'b.mkv', 'c.mkv'], $labels);
    }

    /**
     * Every file of a movie folder joins the title's batch. The grouping once kept only the
     * last path of each movie, so a video beside its `.idx` and `.sub` pair was never
     * processed by a task batching by title or season.
     */
    public function testEveryFileOfAMovieFolderJoinsTheTitleBatch(): void
    {
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('getDirectories')->willReturn([]);
        $titlePaths = self::createStub(TitlePathResolver::class);
        $titlePaths->method('getTitlePath')->willReturnCallback(static fn(string $path): string => dirname($path));
        $kinds = self::createStub(MediaTypeClassifier::class);
        $kinds->method('getMediaKind')->willReturn(MediaKind::Movie);

        $paths = ['/lib/Movie (2025)/Movie.idx', '/lib/Movie (2025)/Movie.mkv', '/lib/Movie (2025)/Movie.sub', '/lib/Other (2020)/Other.mkv'];

        foreach ([BatchMode::TITLE, BatchMode::SEASON] as $mode) {
            $byLabel = [];
            foreach ($this->createDiscoverer($runOptions, $titlePaths, $kinds)->buildBatches($paths, $mode) as $batch) {
                $byLabel[$batch['meta']['titlePath'] ?? ''] = $batch['paths'];
            }

            self::assertSame(
                ['/lib/Movie (2025)' => array_slice($paths, 0, 3), '/lib/Other (2020)' => ['/lib/Other (2020)/Other.mkv']],
                $byLabel,
                $mode,
            );
        }
    }

    private function createDiscoverer(
        RunOptions           $runOptions,
        ?TitlePathResolver   $titlePathResolver = null,
        ?MediaTypeClassifier $mediaTypeClassifier = null,
    ): BatchFileDiscoverer {
        return new BatchFileDiscoverer(
            $runOptions,
            self::createStub(FileSearch::class),
            self::createStub(LiveFileSnapshotRepository::class),
            $titlePathResolver ?? self::createStub(TitlePathResolver::class),
            $mediaTypeClassifier ?? self::createStub(MediaTypeClassifier::class),
            self::createStub(LoggerInterface::class),
            new ProcessState(),
            self::createStub(LibraryRegistry::class),
            new FilterSqlCompiler(new \App\Core\Utils\LanguageMatcher(new \App\Core\Utils\LanguageUtils())),
            new LiveFileQuery(RunOptionsFactory::with(), new QueryPathFilter()),
            self::noFirstScanPending(),
        );
    }

    /** First scans that every library has finished. */
    private static function noFirstScanPending(): LibraryFirstScans
    {
        $firstScans = self::createStub(LibraryFirstScans::class);
        $firstScans->method('pendingFor')->willReturn(Result::successWithArray([]));

        return $firstScans;
    }

}
