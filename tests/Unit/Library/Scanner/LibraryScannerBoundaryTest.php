<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner;

use App\Config\Cli\RunOptions;
use App\Config\Registry\LibraryRegistry;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Factories\LibraryOptionsFactory;
use App\Library\Files\MediaFileLifecycleRepository;
use App\Library\Files\MediaFileRepository;
use App\Library\Files\MediaFileScopeRepository;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Identity\MediaItemIdentityResolver;
use App\Library\Scanner\CompanionItemReclaimer;
use App\Library\Scanner\LibraryScanner;
use App\Library\Scanner\ScanEnrichmentRunner;
use App\Library\Scanner\ScannedFilePipeline;
use App\Library\Scanner\ScanScopeResolver;
use App\Library\Scanner\ScanState;
use App\Library\Scanner\ScanTitlePathCache;
use App\Library\Scanner\UnreadableScanPathRepository;
use App\Library\ValueObjects\LibraryScanOptions;
use App\Library\ValueObjects\ScanGates;
use App\Library\ValueObjects\ScanStart;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\RunOptionsFactory;
use Tests\Support\Scanner\BuildsScanProgressReporterFactories;
use Tests\Support\StubConnectionRegistry;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** The force gates require an explicit scope only when reconcile does not run. */
final class LibraryScannerBoundaryTest extends TestCase
{
    use BuildsScanProgressReporterFactories;
    use CreatesTemporaryDirectories;

    /** Who enrichment was told started the scan. */
    private mixed $handedStart = null;

    #[DataProvider('forceGates')]
    public function testEachForceGateRejectsAnUnscopedRun(ScanGates $gates): void
    {
        $scanner = $this->scanner($gates, [], false);

        $result = $scanner->scan($gates);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('Scope is required.', $result->getMessage());
        self::assertSame([], $scanner->changedTitlePaths());
    }

    /** @return iterable<string, array{ScanGates}> */
    public static function forceGates(): iterable
    {
        yield 'mediainfo' => [new ScanGates(forcePopulateMediaInfo: true)];
        yield 'Servarr' => [new ScanGates(forcePopulateServarr: true)];
        yield 'Plex' => [new ScanGates(forcedMediaServers: ['plex'])];
        yield 'Jellyfin' => [new ScanGates(forcedMediaServers: ['jellyfin'])];
        yield 'Emby' => [new ScanGates(forcedMediaServers: ['emby'])];
    }

    public function testAForceRunAcceptsAnExplicitVanishedFile(): void
    {
        $gates = new ScanGates(forcePopulateServarr: true);
        $file = $this->createTemporaryDirectory('scanner-boundary') . '/vanished.mkv';

        self::assertTrue($this->scanner($gates, [$file], true)->scan($gates)->isSuccess());
    }

    public function testReconcileSuppliesTheScopeForAnUnscopedForceRun(): void
    {
        $gates = new ScanGates(reconcileFiles: true, forcePopulateServarr: true);

        self::assertTrue($this->scanner($gates, [], true)->scan($gates)->isSuccess());
    }

    public function testAPlainUnscopedGapFillDoesNotRequireAForceScope(): void
    {
        $gates = new ScanGates(populateServarr: true);

        self::assertTrue($this->scanner($gates, [], true)->scan($gates)->isSuccess());
    }

    public function testTheResolvedAllLibraryDecisionReachesEnrichmentAfterReconcile(): void
    {
        $root = $this->createTemporaryDirectory('scanner-scope');
        $libraries = FixedLibraryRegistry::of([
            new \App\Config\Model\Library('lib', 'Library', '', [new \App\Config\Model\LibraryPath($root, 'movie', 1, null, false)]),
        ]);
        $gates = ScanGates::scanAndUpdate();

        self::assertTrue($this->scanner($gates, [], true, RunOptionsFactory::fromCli(['run-all' => true]), $libraries, true)->scan($gates)->isSuccess());
    }

    /**
     * While Read MediaInfo in Library Scans is off, every scan hands enrichment gates that leave
     * the mediainfo gap-fill unread, and keeps every other gate, so the scan still walks and
     * asks the other sources. While it is on, the gates reach enrichment as they came.
     */
    public function testAScanLeavesMediaInfoUnreadWhileReadMediaInfoInLibraryScansIsOff(): void
    {
        $root = $this->createTemporaryDirectory('scanner-switch');
        $libraries = FixedLibraryRegistry::of([
            new \App\Config\Model\Library('lib', 'Library', '', [new \App\Config\Model\LibraryPath($root, 'movie', 1, null, false)]),
        ]);
        foreach ([ScanGates::scan(), ScanGates::scanAndUpdate()] as $gates) {
            $left = $this->handedGates($gates, $libraries, false);
            self::assertTrue($left->leavesMediaInfoUnread);
            self::assertFalse($left->shouldPopulateMediaInfo());
            self::assertSame($gates->presetName(), $left->presetName());

            $read = $this->handedGates($gates, $libraries, true);
            self::assertFalse($read->leavesMediaInfoUnread);
            self::assertTrue($read->shouldPopulateMediaInfo());
        }
    }

    /** Enrichment learns who started the scan, because the posters it owes are saved sooner for a person. */
    public function testEnrichmentIsToldWhoStartedTheScan(): void
    {
        $gates = new ScanGates(reconcileFiles: true);
        $libraries = FixedLibraryRegistry::of([
            new \App\Config\Model\Library('lib', 'Library', '', [new \App\Config\Model\LibraryPath($this->createTemporaryDirectory('scanner-start'), 'movie', 1, null, false)]),
        ]);
        $scan = fn(ScanStart $start): bool => $this->scanner($gates, [], true, RunOptionsFactory::fromCli(['run-all' => true]), $libraries, true)->scan($gates, $start)->isSuccess();

        self::assertTrue($scan(ScanStart::Person));
        self::assertSame(ScanStart::Person, $this->handedStart);
        self::assertTrue($scan(ScanStart::Automatic));
        self::assertSame(ScanStart::Automatic, $this->handedStart);
    }

    /** The gates one scan of every library hands enrichment, with the setting on or off. */
    private function handedGates(ScanGates $gates, LibraryRegistry $libraries, bool $readsMediaInfo): ScanGates
    {
        /** @var \ArrayObject<int, ScanGates> $handed */
        $handed = new \ArrayObject();
        self::assertTrue($this->scanner($gates, [], true, RunOptionsFactory::fromCli(['run-all' => true]), $libraries, true, $readsMediaInfo, $handed)->scan($gates)->isSuccess());
        self::assertCount(1, $handed);
        $first = $handed[0];
        self::assertInstanceOf(ScanGates::class, $first);

        return $first;
    }

    /**
     * Builds the real preflight over an empty registry and observes whether work starts.
     *
     * @param list<string> $files
     * @param \ArrayObject<int, ScanGates>|null $handed Receives the gates enrichment is handed.
     */
    private function scanner(
        ScanGates $gates,
        array $files,
        bool $accepted,
        ?RunOptions $runOptions = null,
        ?LibraryRegistry $libraries = null,
        bool $coversEveryLibrary = false,
        bool $readsMediaInfo = true,
        ?\ArrayObject $handed = null,
    ): LibraryScanner {
        $logger = self::createStub(LoggerInterface::class);
        if ($runOptions === null) {
            $runOptions = self::createStub(RunOptions::class);
            $runOptions->method('getFiles')->willReturn($files);
        }
        $libraries ??= self::createStub(LibraryRegistry::class);
        $options = $this->createMock(LibraryOptionsFactory::class);
        $options->expects($accepted ? self::once() : self::never())->method('create')
            ->willReturn(new LibraryScanOptions('/S(?P<season>\d+)E(?P<start>\d+)/i'));
        $pipeline = $this->createMock(ScannedFilePipeline::class);
        $pipeline->expects($accepted && $gates->reconcileFiles ? self::once() : self::never())
            ->method('reconcile')->willReturn([new ScanState([]), [], []]);
        $enrichment = $this->createMock(ScanEnrichmentRunner::class);
        $enrichment->expects($accepted ? self::once() : self::never())->method('run')
            ->with(self::anything(), self::anything(), self::anything(), self::anything(), self::anything(), self::anything(), self::anything(), $coversEveryLibrary)
            ->willReturnCallback(function (ScanGates $gates, mixed ...$more) use ($handed): void {
                $handed?->append($gates);
                $this->handedStart = array_last($more);
            });
        $scopeRepository = self::createStub(MediaFileScopeRepository::class);
        $scopeRepository->method('hasLiveFilesUnderPath')->willReturn(Result::successWithBool(false));
        $scopeRepository->method('isStoredFile')->willReturn(Result::successWithBool(false));
        $unreadable = self::createStub(UnreadableScanPathRepository::class);
        $unreadable->method('recordScanResult')->willReturn(Result::success());

        return new LibraryScanner(
            $logger,
            $options,
            self::createStub(ScanTitlePathCache::class),
            $pipeline,
            $enrichment,
            self::buildScanProgressReporterFactory(StubConnectionRegistry::allScanProviders()->providers(), $logger),
            new ScanScopeResolver($runOptions, $libraries, $logger, $scopeRepository, \Tests\Support\Files\InMemoryMountPointRecord::noShares($scopeRepository)),
            new \App\Library\Scanner\LibraryRootWait(new \App\Core\Files\PathAnswerWait(new \Tests\Support\Files\HeldPathAnswerProbe(), $logger)),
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
            $libraries,
            \Tests\Support\Library\InMemoryLibraryFirstScans::none(),
            self::createConfiguredStub(\App\Library\Identity\TitleMerges::class, ['settle' => Result::successWithArray([])]),
            new \App\Library\Scanner\ScanMediaInfoSwitch(self::createConfiguredStub(\App\Config\Config::class, ['settingBool' => $readsMediaInfo])),
        );
    }

    /** A refresher that finds no table outgrown, so the scan's statistics checkpoints do nothing. */
    private static function outgrowsNothing(): \App\Core\Database\PlannerStatisticsRefresher
    {
        $refresher = self::createStub(\App\Core\Database\PlannerStatisticsRefresher::class);
        $refresher->method('refreshOutgrown')->willReturn(\App\Core\Models\Result::successWithArray([]));

        return $refresher;
    }
}
