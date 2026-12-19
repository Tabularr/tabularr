<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Config\Cli\RunOptions;
use App\Core\Cache\CacheNamespace;
use App\Core\Cache\VersionedCache;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Progress\Stage;
use App\Core\Progress\StageSnapshot;
use App\Core\Progress\StageState;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Exclusions\ScanExclusionPolicyFactory;
use App\Library\Files\MediaFileScopeRepository;
use App\Library\Libraries\LibraryRepository;
use App\Library\Models\ScanStats;
use App\Library\OwedRefreshes\OwedRefreshSettler;
use App\Library\Scanner\LibraryScanner;
use App\Library\Scanner\RowUpdatePublisherFactory;
use App\Library\Scanner\ScanProgressReporterFactory;
use App\Library\Scanner\ScanScopeResolver;
use App\Library\Statistics\LibraryStatisticsCache;
use App\Library\Statistics\LibraryStatisticsCalculator;
use App\Library\ValueObjects\ScanGates;
use App\Library\ValueObjects\ScanStart;
use App\Library\ValueObjects\UnreachableDirectory;
use App\MediaProcessing\Subtitles\Checks\NewSubtitlesNotifier;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleSource;
use App\MediaServer\Notify\LibraryChangeBroadcaster;
use App\Realtime\Mercure\MercurePublisher;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Models\TaskRunSummary;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\System\LibraryScanSystemTask;
use App\Tasks\System\ScanNotifier;
use App\Tasks\System\UpdateLibraryStatisticsTaskLauncher;
use App\Tasks\Triggers\Trigger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\ProvidesDefaultExtensionGroups;
use Tests\Support\RunOptionsFactory;
use Tests\Support\Scanner\BuildsScanProgressReporterFactories;
use Tests\Support\StubConnectionRegistry;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The library-ids contract, driven through the public surface.
 *
 * Normalization (`normalizeLibraryIds`) is private. It is
 * observable for real: `resolveConfiguredLibraryPaths()` calls
 * `LibraryRepository::listActivePaths([$id])` once per normalized id, in order,
 * so a repository mock records exactly what normalization produced. Filtering,
 * de-duplication and ordering included.
 */
final class LibraryScanSystemTaskTest extends TestCase
{
    use BuildsScanProgressReporterFactories;
    use ProvidesDefaultExtensionGroups;
    use CreatesTemporaryDirectories;

    private ?\App\Library\Artwork\RefreshedTitlePictures $pictures = null;

    /** The media servers that take the provider's text, which a test sets to see what a scan asks of them. */
    private ?\App\MediaServer\ProviderSetup\ProviderTextRefresh $providerText = null;

    /** @return iterable<string, array{array{run_all?: bool, target_paths?: list<string>}, bool}> */
    public static function narrowedRuns(): iterable
    {
        yield 'folders' => [['target_paths' => ['/media/Movies/One']], true];
        yield 'every library' => [['run_all' => true], false];
    }

    /**
     * A run over folders tells which it covered, so their pictures are asked about, and a run over a
     * library does not.
     *
     * @param array{run_all?: bool, target_paths?: list<string>} $config
     */
    #[DataProvider('narrowedRuns')]
    public function testARunOverFoldersHasTheirPicturesAskedAbout(array $config, bool $told): void
    {
        $pictures = $this->createMock(\App\Library\Artwork\RefreshedTitlePictures::class);
        $pictures->expects($told ? self::once() : self::never())->method('askAgain')->with(self::anything(), ['/media/Movies/One']);
        $this->pictures = $pictures;

        $result = $this->createTask()->execute(new TaskExecutionContext(0, TaskKeys::scan('scan-and-update'), $config, [], null), self::createStub(TaskProgressReporter::class));

        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /** A schedule's scan that left libraries out names each one in its task log, and any other scan writes no such line. */
    public function testAScheduledScanNamesEachLibraryItLeftOutInItsTaskLog(): void
    {
        $logger = new \Tests\Support\Logging\SpyLogger();

        self::assertTrue($this->executeTask($this->createTask(logger: $logger), ['target_paths' => ['/media/Series'], \App\Tasks\Jobs\TaskJob::LEFT_OUT_LIBRARIES_OPTION => ['Movies', 'Music']])->isSuccess());
        self::assertSame(
            [\App\Tasks\Jobs\FirstScanHold::leftOutLine(['Movies', 'Music'])],
            $logger->messagesAt(LogLevel::Notice),
        );

        $quiet = new \Tests\Support\Logging\SpyLogger();
        self::assertTrue($this->executeTask($this->createTask(logger: $quiet), ['target_paths' => ['/media/Series']])->isSuccess());
        self::assertSame([], $quiet->messagesAt(LogLevel::Notice));
    }

    /** @return iterable<string, array{array{run_all?: bool, library_ids?: list<int>, target_paths?: list<string>}, bool}> */
    public static function libraryCoverageScopes(): iterable
    {
        yield 'run all without folders' => [['run_all' => true], true];
        yield 'every library id' => [['library_ids' => [4, 8]], true];
        yield 'one library id' => [['library_ids' => [4]], false];
        yield 'every target path' => [['target_paths' => ['series', 'movies']], true];
        yield 'one folder' => [['target_paths' => ['series']], false];
        yield 'run all with a folder subset' => [['run_all' => true, 'target_paths' => ['series']], false];
    }

    /** @param array{run_all?: bool, library_ids?: list<int>, target_paths?: list<string>} $config */
    #[DataProvider('libraryCoverageScopes')]
    public function testTheTaskScopeDecidesWhetherEveryLibraryIsCovered(array $config, bool $expected): void
    {
        $series = $this->createTemporaryDirectory('task-series');
        $movies = $this->createTemporaryDirectory('task-movies');
        if (isset($config['target_paths'])) {
            $config['target_paths'] = array_map(static fn(string $path): string => $path === 'series' ? $series : $movies, $config['target_paths']);
        }
        $repository = self::createStub(LibraryRepository::class);
        $repository->method('listActivePaths')->willReturnCallback(static fn(?array $ids = null): Result => Result::successWithArray(match ($ids) {
            [4] => [$series],
            [8] => [$movies],
            default => [$series, $movies],
        }));
        $libraries = FixedLibraryRegistry::of([
            new \App\Config\Model\Library('series', 'Series', '', [new \App\Config\Model\LibraryPath($series, 'series', 1, null, false)]),
            new \App\Config\Model\Library('movies', 'Movies', '', [new \App\Config\Model\LibraryPath($movies, 'movie', 1, null, false)]),
        ]);
        $runOptions = RunOptionsFactory::with();
        $scopeRepository = self::createStub(MediaFileScopeRepository::class);
        $scopeRepository->method('hasLiveFilesUnderPath')->willReturn(Result::successWithBool(false));
        $scopeRepository->method('isStoredFile')->willReturn(Result::successWithBool(false));
        $resolver = new ScanScopeResolver($runOptions, $libraries, self::createStub(LoggerInterface::class), $scopeRepository, \Tests\Support\Files\InMemoryMountPointRecord::noShares($scopeRepository));
        $scanner = $this->createMock(LibraryScanner::class);
        $scanner->method('stageSnapshot')->willReturn(StageSnapshot::empty());
        $scanner->expects(self::once())->method('scan')->willReturnCallback(static function () use ($resolver, $expected): Result {
            self::assertSame($expected, $resolver->resolve()->coversEveryLibrary);
            return Result::successWithObject(new ScanStats());
        });

        self::assertTrue($this->executeTask($this->createTask(libraryRepository: $repository, scanner: $scanner, runOptions: $runOptions), $config)->isSuccess());
    }

    /** @return iterable<string, array{string, NewSubtitleSource}> */
    public static function triggerSources(): iterable
    {
        yield 'a Bazarr trigger' => [Trigger::SOURCE_BAZARR, NewSubtitleSource::Bazarr];
        yield 'a person' => ['manual', NewSubtitleSource::Scan];
        yield 'a Sonarr trigger' => ['sonarr', NewSubtitleSource::Scan];
    }

    /**
     * Bazarr 1.5.4 names only the video's folder when it calls, so the subtitle it downloaded
     * is found by the Library Scan its trigger runs. That run lists the new subtitles it finds as
     * Bazarr's, and the scanner lists them as a scan's again once the run ends.
     */
    #[DataProvider('triggerSources')]
    public function testTheRunsTriggerSourceDecidesWhoTheNewSubtitlesAreListedFrom(string $triggerSource, NewSubtitleSource $expected): void
    {
        $calls = [];
        $scanner = $this->createMock(LibraryScanner::class);
        $scanner->method('stageSnapshot')->willReturn(StageSnapshot::empty());
        $scanner->method('listNewSubtitlesAs')->willReturnCallback(static function (NewSubtitleSource $source) use (&$calls): void {
            $calls[] = $source;
        });
        $scanner->expects(self::once())->method('scan')->willReturnCallback(static function () use (&$calls): Result {
            $calls[] = 'scan';
            return Result::successWithObject(new ScanStats());
        });

        $result = $this->createTask(scanner: $scanner)->execute(
            new TaskExecutionContext(0, TaskKeys::scan('scan'), ['target_paths' => ['/media/Series/Severance (2022)']], [], null, [], $triggerSource),
            self::createStub(TaskProgressReporter::class),
        );

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([$expected, 'scan', NewSubtitleSource::Scan], $calls);
    }

    /**
     * The files a scan left because they were still being written are handed on for a scan of
     * their folders once they stop changing, so a setup with no watcher and no page that shows
     * them still reads them. The run that left them goes with them, because the wait of the next
     * scan depends on it.
     */
    public function testTheFilesAScanLeftWhileWrittenAreHandedOnForTheScanAfterTheWrite(): void
    {
        $stats = new ScanStats();
        $stats->incrementStillWritten('/media/Movies/Heat (1995)/Heat (1995).ts');
        $scanner = self::createStub(LibraryScanner::class);
        $scanner->method('stageSnapshot')->willReturn(StageSnapshot::empty());
        $scanner->method('scan')->willReturn(Result::successWithObject($stats));
        $launcher = $this->createMock(\App\Tasks\System\StillWrittenScanLauncher::class);
        $launcher->expects(self::once())->method('queue')->with(['/media/Movies/Heat (1995)/Heat (1995).ts'], 41);

        $result = $this->createTask(scanner: $scanner, stillWrittenScans: $launcher)->execute(
            new TaskExecutionContext(41, TaskKeys::scan('scan-and-update'), ['target_paths' => ['/media/Movies/Heat (1995)']], [], null),
            self::createStub(TaskProgressReporter::class),
        );

        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /**
     * A scan a person's decision on Metadata Matches queued asks the media servers that take the
     * Tabularr Metadata Provider's text for a metadata refresh of each decided title once the scan's
     * fetch is done, and a scan that carries no decided title asks nothing.
     */
    public function testTheScanOfADecisionRefreshesTheTitleInTheServersThatTakeTheProvidersText(): void
    {
        $scanner = self::createStub(LibraryScanner::class);
        $scanner->method('stageSnapshot')->willReturn(StageSnapshot::empty());
        $scanner->method('scan')->willReturn(Result::successWithObject(new ScanStats()));
        $refresh = $this->createMock(\App\MediaServer\ProviderSetup\ProviderTextRefresh::class);
        $refresh->expects(self::once())->method('refresh')->with(4)->willReturn(['Plex']);
        $this->providerText = $refresh;

        $decided = $this->createTask(scanner: $scanner)->execute(
            new TaskExecutionContext(0, TaskKeys::scan('force-populate-themoviedb'), [
                'target_paths'                 => ['/media/Movies/Heat (1995)'],
                TaskJob::DECIDED_TITLES_OPTION => [[4, '/media/Movies/Heat (1995)']],
            ], [], null),
            self::createStub(TaskProgressReporter::class),
        );
        $plain = $this->createTask(scanner: $scanner)->execute(
            new TaskExecutionContext(0, TaskKeys::scan('force-populate-themoviedb'), ['target_paths' => ['/media/Movies/Heat (1995)']], [], null),
            self::createStub(TaskProgressReporter::class),
        );

        self::assertTrue($decided->isSuccess(), $decided->getMessage());
        self::assertTrue($plain->isSuccess(), $plain->getMessage());
    }

    /**
     * A scan Get Recent Changes from Managers and Servers queued hands the scanner the ids each
     * media server's change gave its folders, which its job carries, so the scan fetches the
     * titles by them.
     */
    public function testTheScanGetsTheIdsItsJobCarries(): void
    {
        $scanner = $this->createMock(LibraryScanner::class);
        $scanner->method('stageSnapshot')->willReturn(StageSnapshot::empty());
        $scanner->expects(self::once())->method('scan')
            ->with(self::anything(), self::anything(), [], ['jellyfin_main' => ['/media/Movies/Film' => ['a1']]])
            ->willReturn(Result::successWithObject(new ScanStats()));

        $result = $this->createTask(scanner: $scanner)->execute(
            new TaskExecutionContext(0, TaskKeys::scan('scan'), [
                'target_paths'               => ['/media/Movies/Film'],
                TaskJob::FEED_ITEM_IDS_OPTION => [['jellyfin_main', '/media/Movies/Film', ['a1']]],
            ], [], null, [], 'recent-changes'),
            self::createStub(TaskProgressReporter::class),
        );

        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /**
     * A Bazarr 1.5 download that the run's scan lists raises the toast of the download, as the
     * webhook of Bazarr 1.6 does when it names the file.
     */
    public function testEachDownloadABazarrRunListsRaisesTheToast(): void
    {
        $scanner = $this->createStub(LibraryScanner::class);
        $scanner->method('stageSnapshot')->willReturn(StageSnapshot::empty());
        $scanner->method('scan')->willReturn(Result::successWithObject(new ScanStats()));
        $scanner->method('takeBazarrArrivals')->willReturn([7, 9]);
        $toasts = [];
        $notifier = $this->createMock(NewSubtitlesNotifier::class);
        $notifier->expects(self::exactly(2))->method('bazarrDownloaded')->willReturnCallback(static function (int $row) use (&$toasts): void {
            $toasts[] = $row;
        });

        $result = $this->createTask(scanner: $scanner, newSubtitles: $notifier)->execute(
            new TaskExecutionContext(0, TaskKeys::scan('scan'), ['target_paths' => ['/media/Series/Severance (2022)']], [], null, [], Trigger::SOURCE_BAZARR),
            self::createStub(TaskProgressReporter::class),
        );

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([7, 9], $toasts);
    }

    /** @return iterable<string, array{array<string, mixed>, list<string>, list<string>}> */
    public static function resolvedScopes(): iterable
    {
        yield 'configured paths are trimmed and reindexed' => [['target_paths' => [3 => ' ', 9 => ' /one ', 14 => '/two']], ['/ignored'], ['/one', '/two']];
        yield 'blank configured paths fall back to context' => [['target_paths' => [' ']], ['/context'], ['/context']];
        yield 'whole library retains every path' => [['run_all' => true], [], ['/one', '/two']];
        yield 'no implicit whole library' => [[], [], []];
        yield 'scoped libraries share and deduplicate paths' => [['library_ids' => [4, 8]], [], ['/one', '/two', '/three']];
    }

    /**
     * @param array<string, mixed> $config
     * @param list<string> $contextPaths
     * @param list<string> $expected
     */
    #[DataProvider('resolvedScopes')]
    public function testResolvedPathsReachTheRunDefaultsAndOpeningProgress(array $config, array $contextPaths, array $expected): void
    {
        $repository = self::createStub(LibraryRepository::class);
        $repository->method('listActivePaths')->willReturnCallback(static fn(?array $ids = null): Result => Result::successWithArray(match ($ids) {
            [4] => ['/one', ' ', '/two'],
            [8] => ['/two', '/three'],
            default => ['/one', '/two'],
        }));
        $runOptions = $this->createMock(RunOptions::class);
        $runOptions->expects(self::once())->method('setScriptDefaults')->with([
            'directories' => $expected,
            'files' => [],
            'check_file_use' => false,
            'skip_processed' => false,
            'include_extensions' => [],
        ]);
        $events = [];
        $reporter = self::createStub(TaskProgressReporter::class);
        $reporter->method('emit')->willReturnCallback(static function (string $status, int $percent, string $message, ?string $path, string $level, array $extra) use (&$events): void {
            $events[] = [$status, $percent, $extra];
        });
        $result = $this->createTask(libraryRepository: $repository, runOptions: $runOptions)->execute(
            new TaskExecutionContext(0, TaskKeys::scan('scan'), $config, $contextPaths, null),
            $reporter,
        );

        self::assertTrue($result->isSuccess());
        self::assertSame(['running', 1, ['target_paths' => $expected]], $events[0]);
    }

    /**
     * Every target reaches the scan as given, and nothing here asks the filesystem about it.
     * The scope resolver makes a target that is a file a scope file once its folder has
     * answered, because asking a silent share here would hold the worker in the kernel.
     */
    public function testTargetsReachTheScanUnaskedAndTheResolverSplitsThem(): void
    {
        $root = '//nas-silent/media/Films';
        $targets = [$root . '/Loose (2010).mkv', $root . '/Title (2020)', $root . '/Gone (2011).mkv'];

        $runOptions = $this->createMock(RunOptions::class);
        $runOptions->expects(self::once())->method('setScriptDefaults')->with([
            'directories' => $targets,
            'files' => [],
            'check_file_use' => false,
            'skip_processed' => false,
            'include_extensions' => [],
        ]);

        self::assertTrue($this->executeTask($this->createTask(runOptions: $runOptions), ['target_paths' => $targets])->isSuccess());
    }

    public function testCompletedSnapshotCarriesEveryScanMetric(): void
    {
        $stats = new ScanStats();
        $stats->incrementTotalScanned();
        $stats->incrementNewFiles();
        $stats->incrementRenamed();
        $stats->incrementMoved();
        $stats->incrementChanged();
        $stats->addMissing(2);
        $scanner = self::createStub(LibraryScanner::class);
        $scanner->method('scan')->willReturn(Result::successWithObject($stats));
        $scanner->method('stageSnapshot')->willReturn(StageSnapshot::empty());
        $providers = [];
        $reporter = self::createStub(TaskProgressReporter::class);
        $reporter->method('setStageSnapshotProvider')->willReturnCallback(static function (?callable $provider) use (&$providers): void {
            self::assertNotNull($provider);
            $providers[] = $provider;
        });
        $result = $this->createTask(scanner: $scanner)->execute(new TaskExecutionContext(0, TaskKeys::scan('scan'), [], [], null), $reporter);

        self::assertTrue($result->isSuccess());
        self::assertCount(2, $providers);
        $snapshot = $providers[1]();
        self::assertInstanceOf(StageSnapshot::class, $snapshot);
        self::assertSame([
            ['label' => 'Scanned', 'value' => 1],
            ['label' => 'Added', 'value' => 1],
            ['label' => 'Renamed', 'value' => 1],
            ['label' => 'Moved', 'value' => 1],
            ['label' => 'Changed', 'value' => 1],
            ['label' => 'Missing', 'value' => 2],
        ], $snapshot->metrics);
    }

    /** @return iterable<string, array{list<string>, string|null}> */
    public static function progressScopes(): iterable
    {
        yield 'one path' => [['/one'], '/one'];
        yield 'several paths' => [['/one', '/two'], null];
    }

    /** @param list<string> $paths */
    #[DataProvider('progressScopes')]
    public function testTheProgressListenerCarriesOnlyASinglePathScope(array $paths, ?string $currentPath): void
    {
        $scanner = $this->scannerReturningEmptyStats();
        $scanner->method('setProgressListener')->willReturnCallback(static function (\App\Library\Contracts\ScanProgressListener $listener): void {
            $listener->onScanProgress(\App\Library\ValueObjects\ScanPhase::reconcile(), 42, 'Fake scan progress.');
        });
        $events = [];
        $reporter = self::createStub(TaskProgressReporter::class);
        $reporter->method('emit')->willReturnCallback(static function (string $status, int $percent, string $message, ?string $path = null) use (&$events): void {
            $events[] = [$status, $percent, $message, $path];
        });
        $result = $this->createTask(scanner: $scanner)->execute(new TaskExecutionContext(0, TaskKeys::scan('scan'), ['target_paths' => $paths], [], null), $reporter);

        self::assertTrue($result->isSuccess());
        self::assertSame(['running', 42, 'Fake scan progress.', $currentPath], end($events));
    }

    /** @var list<array<int, int>|null> */
    private array $listActivePathsCalls = [];

    /** @var non-empty-list<int> the highest title id each read answers, in order, the last one repeating */
    private array $highestTitleIds = [5];

    private function addedTitles(): \App\Library\Identity\AddedTitleRepository
    {
        $answers = $this->highestTitleIds;
        $titles = self::createStub(\App\Library\Identity\AddedTitleRepository::class);
        $titles->method('highestTitleId')->willReturnCallback(static function () use (&$answers): Result {
            $next = count($answers) > 1 ? array_shift($answers) : $answers[0];

            return Result::successWithInt($next);
        });

        return $titles;
    }

    private function createTask(
        ?LibraryRepository $libraryRepository = null,
        ?LibraryStatisticsCache $statisticsCache = null,
        ?UpdateLibraryStatisticsTaskLauncher $statisticsLauncher = null,
        ?LoggerInterface $logger = null,
        ?VersionedCache $cache = null,
        ?LibraryScanner $scanner = null,
        ?LibraryChangeBroadcaster $broadcaster = null,
        ?RunOptions $runOptions = null,
        ?OwedRefreshSettler $settler = null,
        ?ScanNotifier $notifier = null,
        ?NewSubtitlesNotifier $newSubtitles = null,
        ?\App\Connections\Registry\ConnectionRunWatch $runWatch = null,
        ?\App\Tasks\System\StillWrittenScanLauncher $stillWrittenScans = null,
    ): LibraryScanSystemTask {
        $logger ??= self::createStub(LoggerInterface::class);
        if ($libraryRepository === null) {
            $libraryRepository = self::createStub(LibraryRepository::class);
            $libraryRepository->method('listActivePaths')->willReturn(Result::successWithArray(['/media/Movies']));
        }

        return new LibraryScanSystemTask(
            $libraryRepository,
            $scanner ?? $this->scannerReturningEmptyStats(),
            $this->rowUpdatePublisherFactory(),
            $runOptions ?? self::createStub(RunOptions::class),
            $logger,
            self::createStub(ResultHandler::class),
            new \App\Tasks\Execution\Support\TaskScanProgressListenerFactory(),
            $statisticsCache ?? $this->populatedStatisticsCache(),
            $this->statisticsCalculator(),
            $statisticsLauncher ?? self::createStub(UpdateLibraryStatisticsTaskLauncher::class),
            $cache ?? $this->permissiveVersionedCache(),
            $this->scanProgressReporterFactory(),
            $broadcaster ?? self::createStub(LibraryChangeBroadcaster::class),
            $settler ?? self::createStub(OwedRefreshSettler::class),
            new TaskRegistry(),
            $notifier ?? self::createStub(ScanNotifier::class),
            $this->addedTitles(),
            $this->pictures ?? self::createStub(\App\Library\Artwork\RefreshedTitlePictures::class),
            $newSubtitles ?? self::createStub(NewSubtitlesNotifier::class),
            new \App\Library\Scanner\ScanMediaInfoSwitch(self::createConfiguredStub(\App\Config\Config::class, ['settingBool' => true])),
            $this->providerText ?? self::createStub(\App\MediaServer\ProviderSetup\ProviderTextRefresh::class),
            $runWatch,
            $stillWrittenScans,
        );
    }

    private function scanProgressReporterFactory(): ScanProgressReporterFactory
    {
        return self::buildScanProgressReporterFactory(StubConnectionRegistry::allScanProviders()->providers());
    }

    /**
 * `Result` is final, so a bare mock cannot auto-generate a return value for bump().
 * Tests that care which way the bump went pass their own mock.
 */
    private function permissiveVersionedCache(): VersionedCache
    {
        $cache = self::createStub(VersionedCache::class);
        $cache->method('bump')->willReturn(Result::successWithInt(1));
        return $cache;
    }

    private function populatedStatisticsCache(): LibraryStatisticsCache
    {
        $cache = self::createStub(LibraryStatisticsCache::class);
        $cache->method('loadRaw')->willReturn([
            '_payload_version' => 5,
            'computed_at' => '2026-08-02T00:00:00+00:00',
        ]);
        return $cache;
    }

    private function statisticsCalculator(): LibraryStatisticsCalculator
    {
        $db = new SqliteConnection(':memory:');
        $db->exec('CREATE TABLE libraries (id INTEGER PRIMARY KEY, deleted_at TEXT)');
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($db);
        $logger = self::createStub(LoggerInterface::class);

        return new LibraryStatisticsCalculator(
            $mainDatabase,
            new LanguageUtils(),
            $logger,
            new SqliteRunnerFactory(),
            $this->extensionGroups(),
            self::createStub(ScanExclusionPolicyFactory::class),
        );
    }

    /**
     * RowUpdatePublisherFactory is `final`, so it is built for real over a stub publisher.
     * Every test runs with jobId 0, and execute() reaches the factory only when jobId > 0.
     */
    private function rowUpdatePublisherFactory(): RowUpdatePublisherFactory
    {
        return new RowUpdatePublisherFactory(
            new \App\Core\Utils\SystemMonotonicClock(),
            self::createStub(MercurePublisher::class),
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
        );
    }

    /**
     * A connection a step of the scan could not read, or a lane left out because the connection
     * monitor holds it, leads the closing line once, by its name and with why, and the run
     * completes with errors. What the scan filled in is untouched. A plain scan leaves what it
     * could not read for a later scan, which asks again about what no source answered, but a run
     * that refreshes, such as Get Latest from Jellyfin or Scan & Update, leaves it as it was,
     * because a later plain scan refreshes nothing.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('scansAndTheirWords')]
    public function testAConnectionTheScanCouldNotReadLeadsItsClosingLine(string $gates, string $lead): void
    {
        $sonarr = new \App\Connections\Registry\Connection('sonarr_lab', 'Lab Sonarr', 'sonarr', true, '192.168.1.201', 8989, false, '', 'k', '');
        $registry = self::createStub(\App\Connections\Registry\ConnectionRegistry::class);
        $registry->method('getConnection')->willReturn($sonarr);
        $watch = new \App\Connections\Registry\ConnectionRunWatch(
            \Tests\Support\Connections\ConnectionReaches::with(self::createStub(\App\Connections\Registry\ConnectionHealthLedger::class), self::createStub(\App\Config\Config::class), []),
            $registry,
        );
        $scanner = self::createStub(LibraryScanner::class);
        $scanner->method('scan')->willReturnCallback(static function () use ($watch): Result {
            $watch->notRead()?->failed(new \App\Connections\Registry\Connection('sonarr_lab', 'Lab Sonarr', 'sonarr', true, '192.168.1.201', 8989, false, '', 'k', ''), \App\Connections\Registry\ConnectionFailure::Refused);

            return Result::successWithObject(self::createStub(ScanStats::class));
        });

        $result = $this->createTask(scanner: $scanner, runWatch: $watch)->execute(new TaskExecutionContext(0, TaskKeys::scan('scan'), ['run_all' => true, 'scan_gates' => $gates], [], null), self::createStub(TaskProgressReporter::class));

        self::assertTrue($result->isSuccess());
        $summary = $result->getValue();
        self::assertInstanceOf(TaskRunSummary::class, $summary);
        // A connection that stops answering in one lane may have answered another lane and the
        // scan's earlier steps, so the line says what happens to what it did not give rather than
        // that nothing was read from it.
        self::assertStringStartsWith('Lab Sonarr did not answer, so ' . $lead . ' Nothing is accepting connections at 192.168.1.201:8989. ', $summary->terminalMessage());
        self::assertSame($summary->terminalMessage(), $result->getMessage());
        self::assertSame(\App\Tasks\Execution\Models\JobLifecycle::CompletedWithErrors, $summary->terminalLifecycle());
        self::assertNull($watch->notRead(), 'The run ends with the scan.');
    }

    /** @return iterable<string, array{string, string}> */
    public static function scansAndTheirWords(): iterable
    {
        yield 'a plain scan' => ['scan', 'a later scan of the same folders reads what this scan could not read from it.'];
        yield 'Get Latest from Jellyfin' => ['force-populate-jellyfin', 'what this run could not read from it stays as it was.'];
        yield 'Get Latest from Media Managers' => ['force-populate-servarr', 'what this run could not read from it stays as it was.'];
        yield 'Scan & Update' => ['scan-and-update', 'what this run could not read from it stays as it was.'];
    }

    /** @return LibraryScanner&Stub */
    private function scannerReturningEmptyStats(): LibraryScanner
    {
        $scanner = self::createStub(LibraryScanner::class);
        $scanner->method('scan')->willReturn(
            Result::successWithObject(self::createStub(ScanStats::class)),
        );
        return $scanner;
    }

    /**
     * A scan of named paths that are all gone, such as a watched folder deleted while its
     * scan waited, completes with the scan's sentence at warning level. A failed job would
     * raise a failed-task alert about a path that has just gone.
     */
    public function testATargetedScanWithNothingToOpenCompletesWithItsSentence(): void
    {
        $sentence = 'Nothing to scan. None of these paths could be opened: /lib/Gone: That folder is not on disk.'
            . ' No files were indexed and nothing was removed from the library.';
        $scanner = self::createStub(LibraryScanner::class);
        $scanner->method('scan')->willReturn(Result::fileNotFoundFailure($sentence, LogLevel::Notice));
        $scanner->method('stageSnapshot')->willReturn(StageSnapshot::empty());
        $emitted = [];
        $reporter = self::createStub(TaskProgressReporter::class);
        $reporter->method('emit')->willReturnCallback(static function (string $status) use (&$emitted): void {
            $emitted[] = $status;
        });

        $result = $this->createTask(scanner: $scanner)->execute(
            new TaskExecutionContext(0, TaskKeys::scan('scan'), ['target_paths' => ['/lib/Gone']], [], null, triggerSource: 'watch'),
            $reporter,
        );

        self::assertTrue($result->isSuccess());
        $summary = $result->getValue();
        self::assertInstanceOf(TaskRunSummary::class, $summary);
        self::assertSame('completed', $summary->terminalStatus());
        self::assertSame($sentence, $summary->terminalMessage());
        self::assertTrue($summary->scopeIncomplete, 'The run closes at warning level with its sentence kept.');
        self::assertNotContains('failed', $emitted);
    }

    /** A whole-library scan with nothing to open still fails, because every library is out of reach. */
    public function testAWholeLibraryScanWithNothingToOpenStillFails(): void
    {
        $scanner = self::createStub(LibraryScanner::class);
        $scanner->method('scan')->willReturn(Result::fileNotFoundFailure('Nothing to scan.', LogLevel::Notice));
        $scanner->method('stageSnapshot')->willReturn(StageSnapshot::empty());

        self::assertTrue($this->executeTask($this->createTask(scanner: $scanner), ['run_all' => true])->isFailure());
    }

    /**
     * A scan of every library when no library has a folder, as on a data root the web never
     * booted before config.json was synced, says there is nothing to scan and walks nothing.
     *
     * @param array<string, mixed> $config
     */
    #[DataProvider('scopesOfNoFolder')]
    public function testAScanOfLibrariesWithNoFolderSaysThereIsNothingToScan(array $config): void
    {
        $repository = self::createStub(LibraryRepository::class);
        $repository->method('listActivePaths')->willReturn(Result::successWithArray([]));
        $repository->method('listLibraries')->willReturn(Result::successWithArray([['id' => 4, 'name' => 'TV']]));
        $scanner = $this->createMock(LibraryScanner::class);
        $scanner->expects(self::never())->method('scan');

        $result = $this->executeTask($this->createTask(libraryRepository: $repository, scanner: $scanner), $config);

        self::assertTrue($result->isFailure());
        self::assertSame(LogLevel::Notice, $result->getLogLevel());
        self::assertStringStartsWith('Nothing to scan. No library folder is set up for this scan', $result->getMessage());
    }

    /**
     * A scan whose libraries are all removed says so, because a library added beside them does not help it.
     *
     * @param non-empty-string $sentence
     */
    #[DataProvider('scopesOfRemovedLibraries')]
    public function testAScanOfRemovedLibrariesAloneSaysTheyAreRemoved(mixed $ids, string $sentence): void
    {
        $repository = self::createStub(LibraryRepository::class);
        $repository->method('listActivePaths')->willReturn(Result::successWithArray([]));
        $repository->method('listLibraries')->willReturn(Result::successWithArray([['id' => 4, 'name' => 'TV']]));
        $scanner = $this->createMock(LibraryScanner::class);
        $scanner->expects(self::never())->method('scan');

        $result = $this->executeTask($this->createTask(libraryRepository: $repository, scanner: $scanner), ['library_ids' => $ids]);

        self::assertTrue($result->isFailure());
        self::assertSame(LogLevel::Notice, $result->getLogLevel());
        self::assertStringStartsWith($sentence, $result->getMessage());
        self::assertStringNotContainsString('Add a library', $result->getMessage());
    }

    /** @return iterable<string, array{mixed, non-empty-string}> */
    public static function scopesOfRemovedLibraries(): iterable
    {
        yield 'one' => [[2], 'Nothing to scan. The library this scan covers has been removed'];
        yield 'one, as text' => ['2', 'Nothing to scan. The library this scan covers has been removed'];
        yield 'two' => [[2, 3], 'Nothing to scan. The libraries this scan covers have been removed'];
    }

    /** A list of libraries that cannot be read does not call any of them removed. */
    public function testAScanWhoseLibrariesCannotBeReadCallsNoneRemoved(): void
    {
        $repository = self::createStub(LibraryRepository::class);
        $repository->method('listActivePaths')->willReturn(Result::successWithArray([]));
        $repository->method('listLibraries')->willReturn(Result::databaseFailure('The database is locked.'));

        $result = $this->executeTask($this->createTask(libraryRepository: $repository), ['library_ids' => [2]]);

        self::assertTrue($result->isFailure());
        self::assertStringStartsWith('Nothing to scan. No library folder is set up for this scan', $result->getMessage());
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function scopesOfNoFolder(): array
    {
        return [
            'every library' => [['run_all' => true]],
            'named libraries' => [['library_ids' => [4]]],
        ];
    }

    /**
     * A scan named at a library path itself that opens nothing fails, because the scanner gives
     * it the filesystem kind, as it does a whole-library scan.
     */
    public function testAScanNamedAtALibraryPathWithNothingToOpenFails(): void
    {
        $scanner = self::createStub(LibraryScanner::class);
        $scanner->method('scan')->willReturn(Result::fileSystemFailure('Nothing to scan.', LogLevel::Notice));
        $scanner->method('stageSnapshot')->willReturn(StageSnapshot::empty());

        $result = $this->executeTask($this->createTask(scanner: $scanner), ['target_paths' => ['/lib']]);

        self::assertTrue($result->isFailure());
        self::assertSame(LogLevel::Notice, $result->getLogLevel());
    }

    /** Any other failure of a targeted scan stays a failure. */
    public function testATargetedScanThatFailsForAnotherReasonStillFails(): void
    {
        $scanner = self::createStub(LibraryScanner::class);
        $scanner->method('scan')->willReturn(Result::databaseFailure('The database is locked.'));
        $scanner->method('stageSnapshot')->willReturn(StageSnapshot::empty());

        self::assertTrue($this->executeTask($this->createTask(scanner: $scanner), ['target_paths' => ['/lib']])->isFailure());
    }

    public function testSuccessfulScanForwardsItsChangedTitleLedgerAndTriggerSource(): void
    {
        $scanner = $this->scannerReturningEmptyStats();
        $scanner->method('changedTitlePaths')->willReturn(['/lib/Show', '/lib/Nfo']);
        $scanner->method('moveDestinations')->willReturn(['/lib/Old' => ['/lib/Show']]);
        $scanner->method('sidecarOnlyTitlePaths')->willReturn(['/lib/Nfo']);
        $scanner->method('heldMoveDestinations')->willReturn([]);
        $scanner->method('goneFiles')->willReturn(['/lib/Gone/Gone.mkv']);
        $broadcaster = $this->createMock(LibraryChangeBroadcaster::class);
        $broadcaster->expects(self::once())->method('afterScanLedger')->with(['/lib/Show', '/lib/Nfo'], 'watch', ['/lib/Old' => ['/lib/Show']], ['/lib/Nfo'], [], ['/lib/Gone/Gone.mkv']);
        $task = $this->createTask(scanner: $scanner, broadcaster: $broadcaster);

        $result = $task->execute(
            new TaskExecutionContext(
                0,
                TaskKeys::scan('scan'),
                ['target_paths' => ['/lib']],
                [],
                null,
                triggerSource: 'watch',
            ),
            self::createStub(TaskProgressReporter::class),
        );

        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /** A finished scan announces itself with the job, the title id from before it ran and the titles it changed. */
    public function testAFinishedScanAnnouncesItsTitlesFromTheIdBeforeItRan(): void
    {
        $scanner = $this->scannerReturningEmptyStats();
        $scanner->method('changedTitlePaths')->willReturn(['/lib/Show']);
        $finished = [];
        $notifier = $this->createMock(ScanNotifier::class);
        $notifier->expects(self::once())->method('begin')->willReturn(41);
        $notifier->expects(self::once())->method('finished')->willReturnCallback(
            static function (int $jobId, string $taskName, ?int $startTitleId, ScanStats $stats, array $ledger) use (&$finished): void {
                $finished = [$jobId, $startTitleId, $ledger];
            },
        );

        $result = $this->createTask(scanner: $scanner, notifier: $notifier)->execute(
            new TaskExecutionContext(7, TaskKeys::scan('scan'), ['target_paths' => ['/lib']], [], null),
            self::createStub(TaskProgressReporter::class),
        );

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([7, 41, ['/lib/Show']], $finished);
    }

    /**
 * A repository that records every listActivePaths() argument it is handed.
 */
    private function recordingLibraryRepository(): LibraryRepository
    {
        $repository = self::createStub(LibraryRepository::class);
        $repository->method('listActivePaths')->willReturnCallback(
            function (?array $libraryIds = null): Result {
                /** @var list<int>|null $libraryIds */
                $this->listActivePathsCalls[] = $libraryIds;
                return Result::successWithArray(['/media/Movies']);
            },
        );
        return $repository;
    }

    /**
 * Run execute() with the given config and return what the repository saw.
 *
 * jobId 0 is deliberate: `execute()` only wires the Mercure row publisher
 * when jobId > 0, so this drives the real code path without standing up a
 * transport/publisher/presence graph.
 *
 * @param array<string, mixed> $config
 * @return list<array<int, int>|null>
 */
    private function repositoryCallsForConfig(array $config): array
    {
        $this->listActivePathsCalls = [];
        $task = $this->createTask($this->recordingLibraryRepository());
        $context = new TaskExecutionContext(
            jobId      : 0,
            taskKey     : TaskKeys::scan('scan'),
            config     : $config,
            targetPaths: [],
            mediaFileId: null,
        );

        $result = $task->execute($context, self::createStub(TaskProgressReporter::class));
        // Also guards the premise: if execute() bailed early, an empty call list
        // would look like "the repository was correctly never asked".
        self::assertTrue($result->isSuccess(), 'execute() should complete: ' . $result->getMessage());

        return $this->listActivePathsCalls;
    }


    // execute(). Phase-aware progress wiring


    /**
 * The scanner must be handed a progress listener BEFORE `scan()` runs. That
 * listener is the only thing that moves the job's bar. Without it a scan
 * reports its opening percent and nothing else for its entire duration, which
 * is exactly the frozen-scan bug the phase model replaced.
 */
    /** @return array<string, array{string, ScanStart}> Every origin a scan is started from. */
    public static function origins(): array
    {
        $starts = [
            'manual' => ScanStart::Person,
            'scan-all' => ScanStart::Person,
            'search-bar' => ScanStart::Person,
            'schedule-manual' => ScanStart::Person,
            'cli' => ScanStart::Person,
            'schedule' => ScanStart::Automatic,
            'schedule-catchup' => ScanStart::Automatic,
            'watch' => ScanStart::Automatic,
            'recent-changes' => ScanStart::Automatic,
            'auto' => ScanStart::Automatic,
            'auto-missing' => ScanStart::Automatic,
            'external' => ScanStart::Automatic,
            'script' => ScanStart::Automatic,
            'sonarr' => ScanStart::Automatic,
            'bazarr' => ScanStart::Automatic,
        ];

        $cases = [];
        foreach ($starts as $origin => $start) {
            $cases[$origin] = [$origin, $start];
        }

        return $cases;
    }

    /** The bulk-deletion guard judges a person's scan apart. The origin decides, never the label. */
    #[DataProvider('origins')]
    public function testTheScanIsToldWhoStartedIt(string $origin, ScanStart $expected): void
    {
        $started = null;
        $scanner = self::createStub(LibraryScanner::class);
        $scanner->method('scan')->willReturnCallback(static function (ScanGates $gates, ScanStart $start) use (&$started): Result {
            $started = $start;

            return Result::successWithObject(new ScanStats());
        });

        $result = $this->createTask(scanner: $scanner)->execute(
            new TaskExecutionContext(0, TaskKeys::scan('scan'), ['target_paths' => ['/lib']], [], null, triggerSource: 'manual', origin: $origin),
            self::createStub(TaskProgressReporter::class),
        );

        self::assertTrue($result->isSuccess());
        self::assertSame($expected, $started);
    }

    public function testExecuteInstallsTheProgressListenerBeforeScanning(): void
    {
        $listenerInstalledBeforeScan = false;
        $installed = false;

        $scanner = self::createStub(LibraryScanner::class);
        $scanner->method('setProgressListener')
            ->willReturnCallback(static function () use (&$installed): void {
                $installed = true;
            });
        $scanner->method('scan')
            ->willReturnCallback(function () use (&$installed, &$listenerInstalledBeforeScan): Result {
                $listenerInstalledBeforeScan = $installed;
                return Result::successWithObject(self::createStub(ScanStats::class));
            });

        $this->executeWith($scanner, TaskKeys::scan('scan'), self::createStub(TaskProgressReporter::class));

        self::assertTrue($listenerInstalledBeforeScan);
    }

    /**
 * The checklist has to be published by the run's FIRST emit, not by its first
 * mid-scan one.
 *
 * The dashboard offers the Monitor button only to a job that has written a checklist,
 * and a checklist is only written when the run emits. A scan's opening emit and its
 * first reported unit are minutes apart on a large library. `scan()` opens the
 * reconcile phase, then walks the whole tree building a file list before it can count
 * anything. So wiring the provider after the opening emit left the button dead for
 * exactly the stretch a worried reader would reach for it.
 */
    public function testTheChecklistProviderIsWiredBeforeTheOpeningEmit(): void
    {
        $providerSetFirst = null;
        $providerWired = false;

        $reporter = self::createStub(TaskProgressReporter::class);
        $reporter->method('setStageSnapshotProvider')
            ->willReturnCallback(static function () use (&$providerWired): void {
                $providerWired = true;
            });
        $reporter->method('emit')
            ->willReturnCallback(static function () use (&$providerWired, &$providerSetFirst): void {
                $providerSetFirst ??= $providerWired;
            });

        $this->executeWith($this->scannerReturningEmptyStats(), TaskKeys::scan('scan'), $reporter);

        self::assertTrue($providerSetFirst, 'the first emit must already be able to carry the checklist');
    }

    /**
 * The pre-scan fallback is ONE-WAY, and this is the trap it exists to avoid.
 *
 * `LibraryScanner` publishes its progress reporter for the duration of `scan()` and
 * nulls it in the same `finally`. An empty live snapshot therefore means one of two
 * OPPOSITE things. The scan has not started, or it has finished. And a fallback
 * that cannot tell them apart would have the run's terminal 'completed' emit
 * overwrite the finished checklist with one claiming phase 1 is still running.
 *
 * Null is the correct answer for the second case: `updateProgress()` reads it as
 * "no news" and leaves the stored checklist exactly as the scan left it.
 */
    public function testTheFallbackChecklistIsUsedBeforeAScanButNeverAfterOne(): void
    {
        /** @var (callable(): ?StageSnapshot)|null $provider */
        $provider = null;
        $reporter = self::createStub(TaskProgressReporter::class);
        $reporter->method('setStageSnapshotProvider')
            ->willReturnCallback(static function (?callable $p) use (&$provider): void {
                $provider = $p;
            });

        // The real scanner's shape: empty, then live for the duration of scan(), then
        // empty again once its `finally` has nulled the reporter.
        $finished = new StageSnapshot([new Stage('reconcile', 'Files', StageState::Done, 9, 9)]);
        $liveNow = StageSnapshot::empty();
        $scanner = self::createStub(LibraryScanner::class);
        // A closure, not an arrow fn: this has to read $liveNow as it changes, and an
        // arrow fn binds it by value at creation (i.e. permanently empty).
        $scanner->method('stageSnapshot')->willReturnCallback(
            static function () use (&$liveNow): StageSnapshot {
                return $liveNow;
            },
        );

        $duringScan = null;
        $scanner->method('scan')->willReturnCallback(
            function () use (&$provider, &$liveNow, &$duringScan, $finished): Result {
                self::assertNotNull($provider);
                $liveNow = $finished;
                $duringScan = $provider();
                $liveNow = StageSnapshot::empty();

                return Result::successWithObject(self::createStub(ScanStats::class));
            },
        );

        $this->executeWith($scanner, TaskKeys::scan('scan'), $reporter);

        self::assertInstanceOf(StageSnapshot::class, $duringScan);
        self::assertEquals($finished->stages, $duringScan->stages, 'a live snapshot always wins outright');

        self::assertNotNull($provider);
        $afterScan = $provider();
        self::assertInstanceOf(StageSnapshot::class, $afterScan);
        self::assertEquals($finished->stages, $afterScan->stages);
        self::assertSame('Scanned', $afterScan->metrics[0]['label']);
    }

    /**
 * Before anything has run, the fallback still names every phase. That list is what
 * lights the Monitor button and what the first paint renders.
 */
    public function testTheFallbackChecklistNamesEveryPlannedPhase(): void
    {
        /** @var (callable(): ?StageSnapshot)|null $provider */
        $provider = null;
        $reporter = self::createStub(TaskProgressReporter::class);
        $reporter->method('setStageSnapshotProvider')
            ->willReturnCallback(static function (?callable $p) use (&$provider): void {
                $provider = $p;
            });

        $scanner = self::createStub(LibraryScanner::class);
        $scanner->method('stageSnapshot')->willReturn(StageSnapshot::empty());
        $scanner->method('scan')->willReturnCallback(
            fn(): Result => Result::successWithObject(self::createStub(ScanStats::class)),
        );

        $this->executeWith($scanner, TaskKeys::scan('scan'), $reporter);

        self::assertNotNull($provider);
        $captured = $provider();
        self::assertInstanceOf(StageSnapshot::class, $captured);
        self::assertNotSame([], $captured->stages, 'an empty checklist is never written, so the button would stay dead');
        self::assertSame('reconcile', $captured->stages[0]->key);
        self::assertSame(StageState::Active, $captured->stages[0]->state);
    }

    /**
 * The opening line names the steps THIS scan type will run. Scan types differ
 * in what they do. Force Update Servarr does no file discovery at all. So
 * stating the sequence up front is what makes the later per-step progress
 * readable instead of mysterious.
 */
    #[DataProvider('startMessageCases')]
    public function testStartMessageNamesTheStepsForThisScanType(string $taskKey, string $expected): void
    {
        $reporter = self::createStub(TaskProgressReporter::class);
        $messages = [];
        $reporter->method('emit')
            ->willReturnCallback(static function (string $status, int $percent, string $message) use (&$messages): void {
                $messages[] = $message;
            });

        $this->executeWith($this->scannerReturningEmptyStats(), $taskKey, $reporter);

        self::assertSame($expected, $messages[0] ?? '');
    }

    /** @return iterable<string, array{0: string, 1: string}> */
    public static function startMessageCases(): iterable
    {
        yield 'plain scan lists every connected provider step' => [
            TaskKeys::scan('scan'),
            'Library scan starts with 11 steps: Scanning files, Matching companion files, Reading MediaInfo, Updating Radarr data, Updating Sonarr data, Updating Lidarr data, Updating Plex data, Updating Jellyfin data, Updating Emby data, Checking unlisted files, Merging metadata.',
        ];
        yield 'force media managers is one step per manager and the merge' => [
            TaskKeys::scan('force-populate-servarr'),
            'Library scan starts with 4 steps: Updating Radarr data, Updating Sonarr data, Updating Lidarr data, Merging metadata.',
        ];
        yield 'force absolute numbers walks, then reads what it added' => [
            TaskKeys::scan('force-absolute-numbers'),
            'Library scan starts with 4 steps: Scanning files, Matching companion files, Reading MediaInfo, Merging metadata.',
        ];
        yield 'force plex is Plex and the merge' => [
            TaskKeys::scan('force-populate-plex'),
            'Library scan starts with 2 steps: Updating Plex data, Merging metadata.',
        ];
        yield 'force jellyfin is Jellyfin and the merge' => [
            TaskKeys::scan('force-populate-jellyfin'),
            'Library scan starts with 2 steps: Updating Jellyfin data, Merging metadata.',
        ];
        yield 'force emby is Emby and the merge' => [
            TaskKeys::scan('force-populate-emby'),
            'Library scan starts with 2 steps: Updating Emby data, Merging metadata.',
        ];
    }

    /**
     * While Read MediaInfo in Library Scans is off, the opening line and the checklist name no
     * MediaInfo step, because the scan reads none, and the scanner is handed gates that leave it
     * unread.
     */
    public function testAScanWhileReadMediaInfoInLibraryScansIsOffNamesNoMediaInfoStep(): void
    {
        $reporter = self::createStub(TaskProgressReporter::class);
        $messages = [];
        $reporter->method('emit')
            ->willReturnCallback(static function (string $status, int $percent, string $message) use (&$messages): void {
                $messages[] = $message;
            });
        $handed = [];
        $scanner = self::createStub(LibraryScanner::class);
        $scanner->method('stageSnapshot')->willReturn(StageSnapshot::empty());
        $scanner->method('scan')->willReturnCallback(static function (ScanGates $gates) use (&$handed): Result {
            $handed[] = $gates;

            return Result::successWithObject(self::createStub(ScanStats::class));
        });

        $this->executeWith($scanner, TaskKeys::scan('scan'), $reporter, false);

        self::assertSame(
            'Library scan starts with 10 steps: Scanning files, Matching companion files, Updating Radarr data, Updating Sonarr data, Updating Lidarr data, Updating Plex data, Updating Jellyfin data, Updating Emby data, Checking unlisted files, Merging metadata.',
            $messages[0] ?? '',
        );
        self::assertCount(1, $handed);
        self::assertTrue($handed[0]->leavesMediaInfoUnread);
    }

    /**
     * A scan the folder watcher queues starts with the gates every scan starts with, so under
     * Detailed MediaInfo's Automatic it reads up to 100 new files in detail and more fast, as a
     * scan a person starts does.
     */
    public function testAScanTheFolderWatcherQueuedReadsInDetailUpToTheSameLimit(): void
    {
        $handed = [];
        $scanner = self::createStub(LibraryScanner::class);
        $scanner->method('stageSnapshot')->willReturn(StageSnapshot::empty());
        $scanner->method('scan')->willReturnCallback(static function (ScanGates $gates) use (&$handed): Result {
            $handed[] = $gates;

            return Result::successWithObject(self::createStub(ScanStats::class));
        });

        $result = $this->createTask(scanner: $scanner)->execute(
            new TaskExecutionContext(0, TaskKeys::scan('scan'), ['target_paths' => ['/media/Movies/New (2026)']], [], null, triggerSource: 'watch'),
            self::createStub(TaskProgressReporter::class),
        );

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertCount(1, $handed);
        self::assertTrue($handed[0]->readsMediaInfoInDetail(100));
        self::assertFalse($handed[0]->readsMediaInfoInDetail(101));
    }

    /** A value left in the process environment by an earlier job never overrides the task id. */
    public function testTheTaskKeyDecidesTheGatesWhateverTheProcessEnvironmentHolds(): void
    {
        $reporter = self::createStub(TaskProgressReporter::class);
        $messages = [];
        $reporter->method('emit')
            ->willReturnCallback(static function (string $status, int $percent, string $message) use (&$messages): void {
                $messages[] = $message;
            });

        $previous = getenv('TASK_SCAN_GATES');
        putenv('TASK_SCAN_GATES=scan');
        try {
            $this->executeWith($this->scannerReturningEmptyStats(), TaskKeys::scan('force-populate-plex'), $reporter);
        } finally {
            putenv($previous === false ? 'TASK_SCAN_GATES' : 'TASK_SCAN_GATES=' . $previous);
        }

        self::assertSame('Library scan starts with 2 steps: Updating Plex data, Merging metadata.', $messages[0] ?? '');
    }

    private function executeWith(LibraryScanner $scanner, string $taskKey, TaskProgressReporter $reporter, bool $readsMediaInfo = true): void
    {
        $task = new LibraryScanSystemTask(
            self::createStub(LibraryRepository::class),
            $scanner,
            $this->rowUpdatePublisherFactory(),
            self::createStub(RunOptions::class),
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            new \App\Tasks\Execution\Support\TaskScanProgressListenerFactory(),
            $this->populatedStatisticsCache(),
            $this->statisticsCalculator(),
            self::createStub(UpdateLibraryStatisticsTaskLauncher::class),
            $this->permissiveVersionedCache(),
            $this->scanProgressReporterFactory(),
            self::createStub(LibraryChangeBroadcaster::class),
            self::createStub(OwedRefreshSettler::class),
            new TaskRegistry(),
            self::createStub(\App\Tasks\System\ScanNotifier::class),
            $this->addedTitles(),
            $this->pictures ?? self::createStub(\App\Library\Artwork\RefreshedTitlePictures::class),
            self::createStub(NewSubtitlesNotifier::class),
            new \App\Library\Scanner\ScanMediaInfoSwitch(self::createConfiguredStub(\App\Config\Config::class, ['settingBool' => $readsMediaInfo])),
            self::createStub(\App\MediaServer\ProviderSetup\ProviderTextRefresh::class),
        );

        $result = $task->execute(
            new TaskExecutionContext(
                jobId      : 0,
                taskKey     : $taskKey,
                config     : ['target_paths' => ['/lib']],
                targetPaths: [],
                mediaFileId: null,
            ),
            $reporter,
        );

        self::assertTrue($result->isSuccess(), 'execute() should complete: ' . $result->getMessage());
    }

    public function testSeveralMissingStatisticsCachesLaunchOneAllLibrariesTask(): void
    {
        $cache = $this->createMock(LibraryStatisticsCache::class);
        $cache->expects(self::exactly(2))->method('loadRaw')->willReturn(null);
        $launcher = $this->createMock(UpdateLibraryStatisticsTaskLauncher::class);
        $launcher->expects(self::once())->method('launchIfNotActive')->with(null, true);

        $result = $this->executeTask(
            $this->createTask(statisticsCache: $cache, statisticsLauncher: $launcher),
            ['library_ids' => [4, 8]],
        );

        self::assertTrue($result->isSuccess());
    }

    public function testOneMissingStatisticsCacheLaunchesOnlyThatLibrary(): void
    {
        $cache = self::createStub(LibraryStatisticsCache::class);
        $cache->method('loadRaw')->willReturnCallback(
            static fn(int $libraryId): ?array => $libraryId === 8
                ? null
                : ['_payload_version' => 5, 'computed_at' => '2026-08-02T00:00:00+00:00'],
        );
        $launcher = $this->createMock(UpdateLibraryStatisticsTaskLauncher::class);
        $launcher->expects(self::once())->method('launchIfNotActive')->with(8, true);

        $result = $this->executeTask(
            $this->createTask(statisticsCache: $cache, statisticsLauncher: $launcher),
            ['library_ids' => [4, 8]],
        );

        self::assertTrue($result->isSuccess());
    }

    /**
     * A scan that added titles recomputes the statistics of its libraries once, after its last
     * pass, whatever payload exists, because a payload computed while the first scan still
     * walked holds no Recently Added title.
     */
    public function testAScanThatAddedTitlesRecomputesItsLibrariesStatistics(): void
    {
        $this->highestTitleIds = [5, 9];
        $launcher = $this->createMock(UpdateLibraryStatisticsTaskLauncher::class);
        $launcher->expects(self::once())->method('launchIfNotActive')->with(null, true);

        $result = $this->executeTask(
            $this->createTask(statisticsLauncher: $launcher),
            ['library_ids' => [4, 8]],
        );

        self::assertTrue($result->isSuccess());
    }

    /** One library's scan that added titles recomputes that library alone. */
    public function testAScanOfOneLibraryThatAddedTitlesRecomputesThatLibrary(): void
    {
        $this->highestTitleIds = [5, 6];
        $launcher = $this->createMock(UpdateLibraryStatisticsTaskLauncher::class);
        $launcher->expects(self::once())->method('launchIfNotActive')->with(8, true);

        self::assertTrue($this->executeTask($this->createTask(statisticsLauncher: $launcher), ['library_ids' => [8]])->isSuccess());
    }

    public function testPopulatedStatisticsCachesDoNotLaunchAStatisticsTask(): void
    {
        $launcher = $this->createMock(UpdateLibraryStatisticsTaskLauncher::class);
        $launcher->expects(self::never())->method('launchIfNotActive');

        $result = $this->executeTask(
            $this->createTask(statisticsLauncher: $launcher),
            ['library_ids' => [4, 8]],
        );

        self::assertTrue($result->isSuccess());
    }

    public function testStatisticsLauncherFailureDoesNotFailSuccessfulScan(): void
    {
        $cache = self::createStub(LibraryStatisticsCache::class);
        $cache->method('loadRaw')->willReturn(null);
        $launcher = self::createStub(UpdateLibraryStatisticsTaskLauncher::class);
        $launcher->method('launchIfNotActive')->willThrowException(new \RuntimeException('worker unavailable'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with(self::stringContains('worker unavailable'));

        $result = $this->executeTask(
            $this->createTask(statisticsCache: $cache, statisticsLauncher: $launcher, logger: $logger),
            ['library_ids' => [4]],
        );

        self::assertTrue($result->isSuccess());
    }

    /**
 * @param array<string, mixed> $config
 * @return Result<TaskRunSummary|null>
 */
    private function executeTask(LibraryScanSystemTask $task, array $config): Result
    {
        return $task->execute(
            new TaskExecutionContext(0, TaskKeys::scan('scan'), $config, [], null),
            self::createStub(TaskProgressReporter::class),
        );
    }


    // Field-population cache invalidation. Coarse, and only for a full scan


    /**
 * A whole-library scan is the one event that plausibly changes which columns hold
 * data across the library at once. The "added a library path, scanned it, opened a
 * builder" case. It gets exactly one bump.
 */
    public function testAnUnscopedScanBumpsTheFieldPopulationCacheOnce(): void
    {
        $cache = $this->createMock(VersionedCache::class);
        $cache->expects(self::once())
            ->method('bump')
            ->with(CacheNamespace::FIELD_POPULATION)
            ->willReturn(Result::successWithInt(1));

        self::assertTrue($this->executeTask($this->createTask(cache: $cache, scanner: $this->scannerReturning(self::statsThatChangedAFile())), ['run_all' => true])->isSuccess());
    }

    /**
     * A whole-library scan that changed nothing, as a Scan & Update or a Deep Scan & Update of an
     * unchanged library, leaves the hints as they were, because no column gained or lost a value.
     */
    public function testAnUnscopedScanThatChangedNothingLeavesTheFieldPopulationCache(): void
    {
        $cache = $this->createMock(VersionedCache::class);
        $cache->expects(self::never())->method('bump');

        self::assertTrue($this->executeTask($this->createTask(cache: $cache, scanner: $this->scannerReturning(new ScanStats())), ['run_all' => true])->isSuccess());
    }

    private static function statsThatChangedAFile(): ScanStats
    {
        $stats = new ScanStats();
        $stats->incrementNewFiles();

        return $stats;
    }

    public function testAWholeLibraryScanByIdAlsoBumps(): void
    {
        $cache = $this->createMock(VersionedCache::class);
        $cache->expects(self::once())
            ->method('bump')
            ->with(CacheNamespace::FIELD_POPULATION)
            ->willReturn(Result::successWithInt(1));

        self::assertTrue($this->executeTask($this->createTask(cache: $cache, scanner: $this->scannerReturning(self::statsThatChangedAFile())), ['library_ids' => [4]])->isSuccess());
    }

    /**
 * The load-bearing half. The inotify watcher enqueues one of these per touched
 * folder ({@see \App\Library\Watch\WatchDuty}), so bumping on a path-scoped
 * run would invalidate the cache continuously during ordinary file activity. Which
 * is the behavior this whole change exists to remove.
 */
    public function testAPathScopedScanDoesNotBumpTheFieldPopulationCache(): void
    {
        $cache = $this->createMock(VersionedCache::class);
        $cache->expects(self::never())->method('bump');

        self::assertTrue($this->executeTask($this->createTask(cache: $cache), ['target_paths' => ['/media/shows/Some Show']])->isSuccess());
    }

    /** The watcher's other shape: paths on the context rather than in the config. */
    public function testAScanScopedByContextPathsDoesNotBumpEither(): void
    {
        $cache = $this->createMock(VersionedCache::class);
        $cache->expects(self::never())->method('bump');

        $result = $this->createTask(cache: $cache)->execute(
            new TaskExecutionContext(0, TaskKeys::scan('scan'), [], ['/media/shows/Some Show'], null),
            self::createStub(TaskProgressReporter::class),
        );

        self::assertTrue($result->isSuccess(), $result->getMessage());
    }


    /**
     * A scan that stopped partway reports the failure, whether the scanner returned it or
     * threw it.
     *
     * @return iterable<string, array{\Closure(self): LibraryScanner}>
     */
    public static function scansThatStopped(): iterable
    {
        yield 'failure result' => [static function (self $test): LibraryScanner {
            $scanner = $test->createStub(LibraryScanner::class);
            $scanner->method('scan')->willReturn(Result::runtimeFailure('database is locked'));
            return $scanner;
        }];
        yield 'exception' => [static function (self $test): LibraryScanner {
            $scanner = $test->createStub(LibraryScanner::class);
            $scanner->method('scan')->willThrowException(new \RuntimeException('disk vanished'));
            return $scanner;
        }];
    }

    /** @param \Closure(self): LibraryScanner $scanner */
    #[\PHPUnit\Framework\Attributes\DataProvider('scansThatStopped')]
    public function testAScanThatStoppedPartwayReportsItsFailure(\Closure $scanner): void
    {
        $events = [];
        $reporter = self::createStub(TaskProgressReporter::class);
        $reporter->method('emit')->willReturnCallback(static function (string $status, int $percent, string $message) use (&$events): void {
            $events[] = [$status, $percent, $message];
        });
        $result = $this->createTask(scanner: $scanner($this))->execute(
            new TaskExecutionContext(0, TaskKeys::scan('scan'), ['target_paths' => ['/media/Movies']], [], null),
            $reporter,
        );

        self::assertTrue($result->isFailure());
        // The line says what failed in Tabularr's words, and the run's error keeps the system's
        // message for Run Info.
        self::assertSame(['failed', 0, "The library scan failed, so it stopped before it finished. The run's " . NameMark::of('Run Info') . " says why."], end($events));
        self::assertNotSame('', $result->getMessage());
    }

    /**
     * The scan's own level reaches the worker. A notice stays a notice, so a scope with
     * nothing to open is logged off the Events page and its failed event carries the
     * sentence, one row rather than three. Any other failure stays an error.
     *
     * @return iterable<string, array{\App\Core\Models\LogLevel}>
     */
    public static function scanFailureLevels(): iterable
    {
        yield 'nothing to open' => [\App\Core\Models\LogLevel::Notice];
        yield 'anything else' => [\App\Core\Models\LogLevel::Error];
    }

    /** The settler decides coverage from the gates and every path the run walked. */
    public function testASuccessfulScanSettlesOwedRefreshesWithItsGatesAndWalkedPaths(): void
    {
        $settler = $this->createMock(OwedRefreshSettler::class);
        $settler->expects(self::once())
            ->method('settleScan')
            ->with(
                self::callback(static fn(\App\Library\ValueObjects\ScanGates $gates): bool => $gates->presetName() === 'scan-and-update'),
                ['/media/Movies', '/media/TV'],
            );

        $result = $this->createTask(settler: $settler)->execute(
            new TaskExecutionContext(0, TaskKeys::scan('scan-and-update'), ['target_paths' => ['/media/Movies', '/media/TV']], [], null),
            self::createStub(TaskProgressReporter::class),
        );

        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    public function testAFailedScanSettlesNothing(): void
    {
        $scanner = self::createStub(LibraryScanner::class);
        $scanner->method('scan')->willReturn(Result::databaseFailure('The database is locked.'));
        $settler = $this->createMock(OwedRefreshSettler::class);
        $settler->expects(self::never())->method('settleScan');

        $result = $this->executeTask($this->createTask(scanner: $scanner, settler: $settler), ['target_paths' => ['/media/Movies']]);

        self::assertTrue($result->isFailure());
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('scanFailureLevels')]
    public function testAFailedScanKeepsItsLevel(\App\Core\Models\LogLevel $level): void
    {
        $scanner = self::createStub(LibraryScanner::class);
        $scanner->method('scan')->willReturn(Result::fileNotFoundFailure('Nothing to scan.', $level));

        $result = $this->executeTask($this->createTask(scanner: $scanner), ['run_all' => true]);

        self::assertTrue($result->isFailure());
        self::assertSame($level, $result->getLogLevel());
        self::assertSame('Nothing to scan.', $result->getMessage());
    }

    // A scan that indexed nothing it walked must not read as an ordinary success


    /**
 * The reporting half of the 2026-08-16 VM defect. The scan walked 942 files,
 * refused every one of them for having no owning library, and finished as a
 * plain success. `skipped` was hardwired to 0 and the closing line was the
 * generic "Completed." /media then showed its ordinary empty state, "Scan not
 * started.", which is what sent the user looking for a scan that had already
 * run. The per-file warnings existed, but only in the log.
 *
 * So the refusal has to travel: into `skipped`, and into the one sentence the
 * history row and the terminal event show.
 */
    public function testRefusedFilesAreReportedAsSkippedAndNamedInTheClosingSentence(): void
    {
        $result = $this->executeTask($this->createTask(scanner: $this->scannerReturningStatsWithUnownedFiles(942)), []);

        self::assertTrue($result->isSuccess());
        $summary = $result->getValue();
        self::assertInstanceOf(TaskRunSummary::class, $summary);
        self::assertSame(942, $summary->skipped);
        self::assertStringContainsString('942 files were not indexed', $result->getMessage());
        self::assertStringContainsString('no configured library path owns them', $result->getMessage());
    }

    public function testASingleRefusedFileIsWordedInTheSingular(): void
    {
        $result = $this->executeTask($this->createTask(scanner: $this->scannerReturningStatsWithUnownedFiles(1)), []);

        self::assertTrue($result->isSuccess());
        self::assertStringContainsString('1 file was not indexed', $result->getMessage());
        self::assertStringContainsString('owns it', $result->getMessage());
    }

    /** The ordinary run is unchanged. No refusals, no extra noise in the sentence. */
    public function testAScanWithNothingRefusedKeepsThePlainClosingSentence(): void
    {
        $result = $this->executeTask($this->createTask(), []);

        self::assertTrue($result->isSuccess());
        $summary = $result->getValue();
        self::assertInstanceOf(TaskRunSummary::class, $summary);
        self::assertSame(0, $summary->skipped);
        self::assertSame('No changes needed.', $result->getMessage());
    }


    // A scan that saw less than its scope


    // The contract: an incomplete scan must never read as a clean empty one, anywhere
    // the user actually looks. On TrueNAS, a library root owned by uid 3000 mode 0750
    // with the app running as 568 produced a run that closed on "Completed: no files
    // were found in the selected location". Arithmetically correct, and exactly wrong.

    public function testADirectoryTheScanCouldNotReadReplacesTheEmptyLocationWording(): void
    {
        $stats = new ScanStats();
        $stats->recordUnreadableDirectories(['/mnt/tank/media']);

        $result = $this->executeTask($this->createTask(scanner: $this->scannerReturning($stats)), []);

        self::assertTrue($result->isSuccess());
        $summary = $result->getValue();
        self::assertInstanceOf(TaskRunSummary::class, $summary);

        $message = $summary->terminalMessage();
        self::assertStringContainsString('1 folder could not be read', $message);
        self::assertStringContainsString('/mnt/tank/media', $message);
        // INSTEAD of, never after. The two together tell the user both that their folder
        // is empty and that nobody looked in it.
        self::assertStringNotContainsString('no files were found', $message);
    }

    /**
 * Not a failure and not a no-op. Everything the run COULD reach was indexed
 * correctly and no item errored, so the lifecycle stays `completed`; what the flag
 * buys is the worker closing it at warning level with its message kept, and the run
 * being notable enough to reach the event history.
 */
    public function testAnUnreadableDirectoryMarksTheRunIncompleteWithoutFailingIt(): void
    {
        $stats = new ScanStats();
        $stats->recordUnreadableDirectories(['/mnt/tank/media']);

        $summary = $this->executeTask($this->createTask(scanner: $this->scannerReturning($stats)), [])->getValue();
        self::assertInstanceOf(TaskRunSummary::class, $summary);

        self::assertTrue($summary->scopeIncomplete);
        self::assertTrue($summary->notable());
        self::assertSame('completed', $summary->terminalStatus());
    }

    /** A configured root the pre-flight could not open is the same fault one level up. */
    public function testASkippedRootAlsoMarksTheRunIncomplete(): void
    {
        $stats = new ScanStats();
        $stats->recordSkippedRoots([new UnreachableDirectory('Z:/Videos')]);

        $summary = $this->executeTask($this->createTask(scanner: $this->scannerReturning($stats)), [])->getValue();
        self::assertInstanceOf(TaskRunSummary::class, $summary);

        self::assertTrue($summary->scopeIncomplete);
    }

    /** The ordinary run is untouched: the scope was covered, so nothing is flagged. */
    public function testAnOrdinaryScanIsNotMarkedIncomplete(): void
    {
        $summary = $this->executeTask($this->createTask(), [])->getValue();
        self::assertInstanceOf(TaskRunSummary::class, $summary);

        self::assertFalse($summary->scopeIncomplete);
        self::assertSame('No changes needed.', $summary->closingSentence, 'The line under the name of an ordinary scan is empty, because the results bar says all there is.');
    }

    private function scannerReturning(ScanStats $stats): LibraryScanner
    {
        $scanner = self::createStub(LibraryScanner::class);
        $scanner->method('scan')->willReturn(Result::successWithObject($stats));

        return $scanner;
    }

    private function scannerReturningStatsWithUnownedFiles(int $count): LibraryScanner
    {
        // A real ScanStats, not a mock: the point is that the counter the pipeline
        // increments is the one the task reads.
        $stats = new ScanStats();
        for ($i = 0; $i < $count; $i++) {
            $stats->incrementUnownedFiles();
        }

        $scanner = self::createStub(LibraryScanner::class);
        $scanner->method('scan')->willReturn(Result::successWithObject($stats));

        return $scanner;
    }


    // validate(). The explicit-target rail


    public function testValidateSucceedsWithTargetPaths(): void
    {
        $result = $this->createTask()->validate(new TaskExecutionContext(
            jobId      : 1,
            taskKey     : TaskKeys::scan('scan'),
            config     : ['target_paths' => ['/media/shows']],
            targetPaths: ['/media/shows'],
            mediaFileId: null,
        ));

        $this->assertTrue($result->isSuccess());
    }

    public function testValidateSucceedsWithRunAll(): void
    {
        $result = $this->createTask()->validate(new TaskExecutionContext(
            jobId      : 2,
            taskKey     : TaskKeys::scan('scan'),
            config     : ['run_all' => true],
            targetPaths: [],
            mediaFileId: null,
        ));

        $this->assertTrue($result->isSuccess());
    }

    public function testValidateSucceedsWithLibraryIds(): void
    {
        $result = $this->createTask()->validate(new TaskExecutionContext(
            jobId      : 3,
            taskKey     : TaskKeys::scan('scan'),
            config     : ['library_ids' => [1, 2, 3]],
            targetPaths: [],
            mediaFileId: null,
        ));

        $this->assertTrue($result->isSuccess());
    }

    public function testValidateFailsWithoutTargets(): void
    {
        $result = $this->createTask()->validate(new TaskExecutionContext(
            jobId      : 4,
            taskKey     : TaskKeys::scan('scan'),
            config     : [],
            targetPaths: [],
            mediaFileId: null,
        ));

        $this->assertTrue($result->isFailure());
        // The subtype is the contract, not merely "some failure": a bad target is
        // an invalid argument, and the rail must not be satisfied by an unrelated
        // failure class.
        $this->assertTrue($result->isInvalidArgumentFailure());
        $this->assertSame(NameMark::fromStars('This scan covers nothing. Add a path under *Target Paths*, or turn on *Include All Libraries*.'), $result->getMessage());
    }

    public function testValidateFailsWhenEveryTargetIsBlankOrUnusable(): void
    {
        // Whitespace-only paths and an empty id list must not count as a target, or a malformed
        // request scans the whole library.
        $result = $this->createTask()->validate(new TaskExecutionContext(
            jobId      : 5,
            taskKey     : TaskKeys::scan('scan'),
            config     : ['target_paths' => ['', '   '], 'library_ids' => []],
            targetPaths: [],
            mediaFileId: null,
        ));

        $this->assertTrue($result->isFailure());
        $this->assertTrue($result->isInvalidArgumentFailure());
    }

    public function testValidateFailsWhenLibraryIdsContainNothingUsable(): void
    {
        // ['0', -1, 'abc'] normalizes to []. No positive id survives, so this is
        // "no target given", not "scan everything".
        $result = $this->createTask()->validate(new TaskExecutionContext(
            jobId      : 6,
            taskKey     : TaskKeys::scan('scan'),
            config     : ['library_ids' => ['0', -1, 'abc']],
            targetPaths: [],
            mediaFileId: null,
        ));

        $this->assertTrue($result->isFailure());
        $this->assertTrue($result->isInvalidArgumentFailure());
    }


    // library_ids normalization, observed where it actually lands


    public function testLibraryIdsAreFilteredDedupedAndOrderedBeforeReachingTheRepository(): void
    {
        // 0 and -5 are not ids, 'abc' is not numeric, and 2 appears twice: the
        // repository must be asked for exactly 1, 2, 3. One scoped call each.
        $calls = $this->repositoryCallsForConfig(['library_ids' => [1, 0, -5, 2, 'abc', 3, 2]]);

        $this->assertSame([[1], [2], [3]], $calls);
    }

    public function testCommaSeparatedLibraryIdsAreSplitBeforeReachingTheRepository(): void
    {
        // The UI submits a comma string; it must arrive as separate scoped calls.
        $calls = $this->repositoryCallsForConfig(['library_ids' => '1, 2, 3']);

        $this->assertSame([[1], [2], [3]], $calls);
    }

    public function testASingleScalarLibraryIdIsAcceptedAsAOneElementScope(): void
    {
        $calls = $this->repositoryCallsForConfig(['library_ids' => 42]);

        $this->assertSame([[42]], $calls);
    }

    public function testRunAllAsksForEveryActiveLibraryPathUnscoped(): void
    {
        // No ids + run_all to a single unscoped call. Passing [] instead of null
        // here would ask for "the paths of no libraries" and scan nothing.
        $calls = $this->repositoryCallsForConfig(['run_all' => true]);

        $this->assertSame([null], $calls);
    }

    public function testExplicitTargetPathsBypassTheRepositoryEntirely(): void
    {
        // When the caller named the paths, there is nothing to resolve.
        $calls = $this->repositoryCallsForConfig([
            'target_paths' => ['/media/shows'],
            'library_ids'  => [1, 2],
        ]);

        $this->assertSame([], $calls);
    }
}
