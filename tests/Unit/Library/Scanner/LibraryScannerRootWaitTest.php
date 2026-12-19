<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner;

use App\Config\Cli\RunOptions;
use App\Config\Model\Library;
use App\Config\Model\LibraryPath;
use App\Config\Registry\LibraryRegistry;
use App\Core\Files\ConfiguredMounts;
use App\Core\Files\MountTable;
use App\Core\Files\PathAnswerWait;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Factories\LibraryOptionsFactory;
use App\Library\Files\MediaFileLifecycleRepository;
use App\Library\Files\MediaFileRepository;
use App\Library\Files\MediaFileScopeRepository;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Identity\MediaItemIdentityResolver;
use App\Library\Scanner\CompanionItemReclaimer;
use App\Library\Scanner\LibraryRootWait;
use App\Library\Scanner\LibraryScanner;
use App\Library\Scanner\ScanEnrichmentRunner;
use App\Library\Scanner\ScannedFilePipeline;
use App\Library\Scanner\ScanScopeResolver;
use App\Library\Scanner\ScanState;
use App\Library\Scanner\ScanTitlePathCache;
use App\Library\Scanner\ShareMountPoints;
use App\Library\Scanner\UnreadableScanPathRepository;
use App\Library\ValueObjects\LibraryScanOptions;
use App\Library\ValueObjects\ScanGates;
use App\Library\ValueObjects\ScanScope;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\HeldPathAnswerProbe;
use Tests\Support\Files\InMemoryMountPointRecord;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\RecordingScanProgressListener;
use Tests\Support\Scanner\BuildsScanProgressReporterFactories;
use Tests\Support\StubConnectionRegistry;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A scan asks its roots before it opens one, says which one it is waiting for, and goes on
 * when it answers. A scope with nothing to open ends as one notice.
 */
final class LibraryScannerRootWaitTest extends TestCase
{
    use BuildsScanProgressReporterFactories;
    use CreatesTemporaryDirectories;

    public function testALibraryWideScanAsksEveryLibraryPathBeforeOpeningOne(): void
    {
        $root = $this->createTemporaryDirectory('root-wait');
        $probe = new HeldPathAnswerProbe([$root => 2]);
        $listener = new RecordingScanProgressListener();

        $result = $this->scanner($probe, [], true, [$root], new SpyLogger(), $listener)->scan(ScanGates::scan());

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([$root], $probe->asked[0]['paths']);
        self::assertSame('Waiting for ' . $root . ' to answer, silent for 3 seconds.', $listener->events[0][2]);
        self::assertSame('Waiting for ' . $root . ' to answer, silent for 6 seconds.', $listener->events[1][2]);
        self::assertSame([$root], $probe->answered, 'the scan went on once the root answered');
    }

    /**
     * A share mounted inside a library is asked with the roots, because the walk would
     * otherwise open it in its own process and wait as long as the share's client does.
     */
    public function testAShareMountedInsideALibraryIsAskedWithItsRoot(): void
    {
        $root = PathNormalizer::normalize($this->createTemporaryDirectory('root-wait'));
        $share = $root . '/share';
        mkdir($share);
        $mounts = $root . '/mounts';
        file_put_contents($mounts, '//nas/films ' . str_replace(' ', '\040', $share) . " cifs rw 0 0\n");
        $probe = new HeldPathAnswerProbe();

        $result = $this->scanner($probe, [], true, [$root], new SpyLogger(), new RecordingScanProgressListener(), new MountTable($mounts))->scan(ScanGates::scan());

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([$root, $share], $probe->asked[0]['paths']);
    }

    public function testAScanOfAFolderAsksThatFolder(): void
    {
        $root = $this->createTemporaryDirectory('root-wait');
        $probe = new HeldPathAnswerProbe();

        $result = $this->scanner($probe, [$root], false, [], new SpyLogger(), new RecordingScanProgressListener())->scan(ScanGates::scan());

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([$root], $probe->asked[0]['paths']);
    }

    /**
     * Nothing to open is a fact about the storage, so the run fails as a notice, which keeps
     * it off the Events page and lets the task's failed event carry this sentence alone.
     */
    public function testAScopeWithNothingToOpenFailsAsOneNotice(): void
    {
        $missing = $this->createTemporaryDirectory('root-wait') . '/gone/Movies';
        $logger = new SpyLogger();

        $result = $this->scanner(new HeldPathAnswerProbe(), [$missing], false, [], $logger, new RecordingScanProgressListener())->scan(ScanGates::scan());

        self::assertTrue($result->isFailure());
        self::assertSame(LogLevel::Notice, $result->getLogLevel());
        self::assertStringStartsWith('Nothing to scan. None of these paths could be opened: ' . $missing . ': ', $result->getMessage());
        foreach ($logger->entries as $entry) {
            self::assertNotContains($entry['level'], [LogLevel::Warning, LogLevel::Error], (string) json_encode($entry['message']));
        }
    }

    /**
     * A run that named only folders inside its libraries, and opened none, gets the scan's one
     * file-not-found failure, which the task closes completed. Its library path is away too.
     */
    public function testAFolderInsideALibraryWithNothingToOpenIsAFileNotFoundFailure(): void
    {
        $root = $this->createTemporaryDirectory('root-wait') . '/gone/Movies';
        $folder = $root . '/Film (2020)';

        $result = $this->scanner(new HeldPathAnswerProbe(), [$folder], false, [$root], new SpyLogger(), new RecordingScanProgressListener())->scan(ScanGates::scan());

        self::assertTrue($result->isFileNotFoundFailure());
        self::assertSame(LogLevel::Notice, $result->getLogLevel());
        self::assertStringStartsWith('Nothing to scan. None of these paths could be opened: ' . $folder . ': ', $result->getMessage());
    }

    /**
     * A run named at a library path itself, through the API, a trigger or `--dir`, fails like a
     * whole-library run when it opens nothing, with the same sentence and level.
     */
    #[DataProvider('libraryPathRuns')]
    public function testALibraryPathNamedItselfWithNothingToOpenFails(bool $runAll): void
    {
        $root = $this->createTemporaryDirectory('root-wait') . '/gone/Movies';

        $result = $this->scanner(new HeldPathAnswerProbe(), $runAll ? [] : [$root], $runAll, [$root], new SpyLogger(), new RecordingScanProgressListener())->scan(ScanGates::scan());

        self::assertTrue($result->isFileSystemFailure());
        self::assertSame(LogLevel::Notice, $result->getLogLevel());
        self::assertStringStartsWith('Nothing to scan. None of these paths could be opened: ' . $root . ': ', $result->getMessage());
    }

    /**
     * A targeted scan whose server stayed silent past the limit ends the same way whether it was
     * named at a title folder or at the library path, because in both the storage did not answer,
     * which the Status page's checks own. Both end as the file-not-found failure the task closes
     * completed with the scan's sentence, so the sentence is said once and raises no alert.
     */
    public function testATargetedScanOnASilentServerEndsOneWayForAFolderAndALibraryPath(): void
    {
        $root = $this->createTemporaryDirectory('root-wait');
        $folder = $root . '/Show (2010)';
        mkdir($folder);
        foreach ([$folder, $root] as $named) {
            $logger = new SpyLogger();
            $result = $this->scanner(new HeldPathAnswerProbe([$named => PHP_INT_MAX]), [$named], false, [$root], $logger, new RecordingScanProgressListener())->scan(ScanGates::scan());

            self::assertTrue($result->isFileNotFoundFailure(), $named);
            self::assertSame(LogLevel::Notice, $result->getLogLevel());
            self::assertStringStartsWith('Nothing to scan. None of these paths could be opened: ' . $named . ': It did not answer within the 2 minutes', $result->getMessage());
            self::assertSame([], array_filter($logger->entries, static fn(array $entry): bool => str_contains((string) json_encode($entry['message']), 'Nothing to scan')), 'The task says the sentence once.');
        }
    }

    /** A root that answered after a wait at the start hands the wait to the walk's closing line. */
    public function testAWaitAtTheStartGoesToTheClosingLine(): void
    {
        $root = $this->createTemporaryDirectory('root-wait');
        $quick = $this->createTemporaryDirectory('root-wait-quick');
        $pipeline = $this->createMock(ScannedFilePipeline::class);
        $pipeline->expects(self::once())->method('reconcile')
            ->with(self::anything(), self::anything(), self::callback(static fn(ScanScope $scope): bool => $scope->startWaits === [$root => 15.0]))
            ->willReturn([new ScanState([]), [], []]);

        $result = $this->scanner(new HeldPathAnswerProbe([$root => 5, $quick => 3]), [], true, [$root, $quick], new SpyLogger(), new RecordingScanProgressListener(), pipeline: $pipeline)->scan(ScanGates::scan());

        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /** @return array<string, array{bool}> */
    public static function libraryPathRuns(): array
    {
        return ['named library path' => [false], 'every library' => [true]];
    }

    /**
     * The failed run's sentence names three roots and counts the rest, because it is the
     * Events row and every notification. A notice names every root, so the log keeps them.
     */
    public function testTheSentenceNamesThreeRootsAndTheLogNamesEvery(): void
    {
        $base = $this->createTemporaryDirectory('root-wait') . '/gone';
        $missing = array_map(static fn(int $i): string => $base . '/Series-' . $i, range(1, 5));
        $logger = new SpyLogger();

        $result = $this->scanner(new HeldPathAnswerProbe(), $missing, false, [], $logger, new RecordingScanProgressListener())->scan(ScanGates::scan());

        self::assertTrue($result->isFailure());
        self::assertStringStartsWith(
            'Nothing to scan. None of these paths could be opened: ' . $missing[0] . ', ' . $missing[1] . ', ' . $missing[2] . ', and 2 more: ',
            $result->getMessage(),
        );
        self::assertStringNotContainsString($missing[4], $result->getMessage());
        $notices = array_values(array_filter(
            $logger->entries,
            static fn(array $entry): bool => $entry['level'] === LogLevel::Notice && str_contains((string) json_encode($entry['message']), 'could not be opened'),
        ));
        self::assertCount(1, $notices);
        $notice = $notices[0]['message'];
        self::assertIsString($notice);
        foreach ($missing as $path) {
            self::assertStringContainsString($path, $notice);
        }
    }

    /** The closing sentence names three vanished folders, so a notice names every one. */
    public function testTheLogNamesEveryVanishedFolder(): void
    {
        $root = $this->createTemporaryDirectory('root-wait');
        // The library still holds a show, so its storage vouches for the five that are gone.
        mkdir($root . '/Series-0');
        $gone = array_map(static fn(int $i): string => $root . '/Series-' . $i, range(1, 5));
        $logger = new SpyLogger();

        $result = $this->scanner(new HeldPathAnswerProbe(), $gone, false, [$root], $logger, new RecordingScanProgressListener())->scan(ScanGates::scan());

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $notices = array_values(array_filter(
            $logger->entries,
            static fn(array $entry): bool => $entry['level'] === LogLevel::Notice && str_contains((string) json_encode($entry['message']), 'no longer exist'),
        ));
        self::assertCount(1, $notices);
        $notice = $notices[0]['message'];
        self::assertIsString($notice);
        foreach ($gone as $path) {
            self::assertStringContainsString(PathNormalizer::forDisplay($path), $notice);
        }
    }

    /**
     * The task log's lines about skipped paths and folders that are gone count in whole words, so
     * one path reads as one path and its files as its own.
     */
    public function testTheSkippedAndVanishedLinesAgreeWithTheirCounts(): void
    {
        $root = $this->createTemporaryDirectory('root-wait');
        mkdir($root . '/Series/Show 0', 0777, true);
        $one = $root . '/Away';
        $two = $root . '/Away Too';

        foreach ([
            [[$root . '/Series', $one], 'Skipping 1 library path that could not be opened. Its indexed files are left untouched rather than treated as deleted: ' . $one . ': '],
            [[$root . '/Series', $one, $two], 'Skipping 2 library paths that could not be opened. Their indexed files are left untouched rather than treated as deleted: ' . $one . ', ' . $two . ': '],
        ] as [$paths, $expected]) {
            $logger = new SpyLogger();
            $result = $this->scanner(new HeldPathAnswerProbe(), $paths, false, $paths, $logger, new RecordingScanProgressListener())->scan(ScanGates::scan());
            self::assertTrue($result->isSuccess(), $result->getMessage());
            self::assertStringStartsWith($expected, self::lineContaining($logger, 'that could not be opened'));
        }

        // A folder inside a library is a folder, not a library path, in the line that names it.
        $logger = new SpyLogger();
        $result = $this->scanner(new HeldPathAnswerProbe(), [$one . '/Show 1'], false, [$root . '/Series', $one], $logger, new RecordingScanProgressListener())->scan(ScanGates::scan());
        self::assertTrue($result->isFailure());
        self::assertStringStartsWith('1 folder could not be opened: ' . $one . '/Show 1: ', self::lineContaining($logger, 'could not be opened'));

        foreach ([
            [[$root . '/Series/Show 1'], '1 folder this scan was given no longer exists, though its library path does, so the files indexed under it count as missing: ' . PathNormalizer::forDisplay($root . '/Series/Show 1')],
            [[$root . '/Series/Show 1', $root . '/Series/Show 2'], '2 folders this scan was given no longer exist, though their library paths do, so the files indexed under them count as missing: ' . PathNormalizer::forDisplay($root . '/Series/Show 1') . ', ' . PathNormalizer::forDisplay($root . '/Series/Show 2')],
        ] as [$gone, $expected]) {
            $logger = new SpyLogger();
            $result = $this->scanner(new HeldPathAnswerProbe(), $gone, false, [$root . '/Series'], $logger, new RecordingScanProgressListener())->scan(ScanGates::scan());
            self::assertTrue($result->isSuccess(), $result->getMessage());
            self::assertSame($expected, self::lineContaining($logger, 'no longer exist'));
        }
    }

    private static function lineContaining(SpyLogger $logger, string $needle): string
    {
        foreach ($logger->entries as $entry) {
            if (is_string($entry['message']) && str_contains($entry['message'], $needle)) {
                return $entry['message'];
            }
        }
        self::fail('No line contains "' . $needle . '".');
    }

    /**
     * @param list<string> $directories
     * @param list<string> $libraryPaths
     */
    private function scanner(
        HeldPathAnswerProbe $probe,
        array $directories,
        bool $runAll,
        array $libraryPaths,
        SpyLogger $logger,
        RecordingScanProgressListener $listener,
        ?MountTable $table = null,
        ?ScannedFilePipeline $pipeline = null,
    ): LibraryScanner {
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('getFiles')->willReturn([]);
        $runOptions->method('getDirectories')->willReturn($directories);
        $runOptions->method('isRunAll')->willReturn($runAll);
        $libraries = array_map(
            static fn(string $path): Library => new Library('lib-' . md5($path), 'Movies', '', [new LibraryPath($path, 'movie', 1, null, false)]),
            $libraryPaths,
        );
        $registry = self::createStub(LibraryRegistry::class);
        $registry->method('getLibraries')->willReturn($libraries);
        $registry->method('getLibrariesAndWorkFolders')->willReturn($libraries);
        $scope = self::createStub(MediaFileScopeRepository::class);
        $scope->method('hasLiveFilesUnderPath')->willReturn(Result::successWithBool(false));
        $scope->method('isStoredFile')->willReturn(Result::successWithBool(false));

        $options = self::createStub(LibraryOptionsFactory::class);
        $options->method('create')->willReturn(new LibraryScanOptions('/S(?P<season>\d+)E(?P<start>\d+)/i'));
        if ($pipeline === null) {
            $pipeline = self::createStub(ScannedFilePipeline::class);
            $pipeline->method('reconcile')->willReturn([new ScanState([]), [], []]);
        }
        $unreadable = self::createStub(UnreadableScanPathRepository::class);
        $unreadable->method('recordScanResult')->willReturn(Result::success());

        $scanner = new LibraryScanner(
            $logger,
            $options,
            self::createStub(ScanTitlePathCache::class),
            $pipeline,
            self::createStub(ScanEnrichmentRunner::class),
            self::buildScanProgressReporterFactory(StubConnectionRegistry::allScanProviders()->providers(), $logger),
            new ScanScopeResolver($runOptions, $registry, $logger, $scope, new ShareMountPoints(
                new InMemoryMountPointRecord(),
                $scope,
                $logger,
                new ConfiguredMounts('/nonexistent/fstab', '/nonexistent/mounts'),
                $table ?? new MountTable('/nonexistent/mounts'),
            )),
            new LibraryRootWait(new PathAnswerWait($probe, $logger)),
            $unreadable,
            new CompanionItemReclaimer(
                self::createStub(MediaFileRepository::class),
                self::createStub(MediaFileLifecycleRepository::class),
                self::createStub(MediaIdentityRepository::class),
                self::createStub(MediaItemIdentityResolver::class),
                $logger,
                new \Tests\Support\Identity\CueSheetsReadNothing(),
            ),
            new \App\Library\Scanner\ScanPlannerStatistics(
                self::outgrowsNothing(),
                self::createStub(\App\Config\Cli\RunOptions::class),
                new \App\Core\Utils\ResultHandler($logger),
            ),
            new ResultHandler($logger),
            $registry,
            \Tests\Support\Library\InMemoryLibraryFirstScans::none(),
            self::createConfiguredStub(\App\Library\Identity\TitleMerges::class, ['settle' => Result::successWithArray([])]),
            new \App\Library\Scanner\ScanMediaInfoSwitch(self::createConfiguredStub(\App\Config\Config::class, ['settingBool' => true])),
        );
        $scanner->setProgressListener($listener);

        return $scanner;
    }

    /** A refresher that finds no table outgrown, so the scan's statistics checkpoints do nothing. */
    private static function outgrowsNothing(): \App\Core\Database\PlannerStatisticsRefresher
    {
        $refresher = self::createStub(\App\Core\Database\PlannerStatisticsRefresher::class);
        $refresher->method('refreshOutgrown')->willReturn(\App\Core\Models\Result::successWithArray([]));

        return $refresher;
    }
}
