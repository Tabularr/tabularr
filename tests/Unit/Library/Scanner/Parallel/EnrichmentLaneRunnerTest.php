<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner\Parallel;

use App\Core\Cache\VersionedCache;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Library\Paths\TitlePathResolver;
use App\Library\Scanner\Parallel\EnrichmentLane;
use App\Library\Scanner\Parallel\EnrichmentLaneRunner;
use App\Library\Scanner\Parallel\JobCancelRequests;
use App\Library\Scanner\Parallel\LaneAbortWatchFactory;
use App\Library\Scanner\Parallel\LaneScope;
use App\Library\ValueObjects\ScanPhase;
use App\MediaManager\MediaManagerSyncStats;
use App\MediaServer\MediaServerService;
use App\MediaServer\MusicSectionMode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Scanner\ForwardingMediaManagerScanSync;
use Tests\Support\Scanner\ForwardingMediaServerSync;
use Tests\Support\Scanner\JellyfinFamilyScanCalls;
use Tests\Support\Scanner\MediaManagerScanCalls;
use Tests\Support\Scanner\PlexScanCalls;
use Tests\Support\Scanner\ScanPhases;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The lane child's two shapes (docs/LIBRARY_SCAN_CONTRACT.md "Running phases in
 * parallel").
 *
 * These tests pin the rule the class docblock states: parallelism changes when work runs, never
 * which work runs. Each assertion is that the lane made the same call, with the same scope and
 * flags, that the sequential path would have, so a drift between the two shows up as a failure
 * rather than as a scan that enriches the wrong set.
 */
final class EnrichmentLaneRunnerTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('lane-runner');
    }

    // Media-manager lanes

    public function testAQuickMediaManagerLaneSyncsItsOwnTypeOverTheLedgerScope(): void
    {
        $servarr = $this->createMock(MediaManagerScanCalls::class);
        $servarr->expects(self::once())
            ->method('syncChangedTitles')
            ->with(['/media/Movies/Film'], self::anything(), self::anything(), 'radarr')
            ->willReturn(new MediaManagerSyncStats());
        $servarr->expects(self::never())->method('syncForceForDirectories');

        $this->runLane($this->scope(ScanPhases::lane('radarr'), titlePaths: ['/media/Movies/Film']), $servarr);
    }

    /** A lane merges nothing, and its summary carries the titles back to the parent. */
    public function testALanesSummaryCarriesTheTitlesItLeftForTheFinalMerge(): void
    {
        $servarr = self::createStub(MediaManagerScanCalls::class);
        $servarr->method('syncChangedTitles')
            ->willReturnCallback(static function (array $paths, mixed $progress, ?\App\Library\Merge\DeferredMerge $deferred): MediaManagerSyncStats {
                self::assertNotNull($deferred);
                $deferred->owe([11, 12]);
                $stats = new MediaManagerSyncStats();
                $stats->recordSyncedTitle(11, true);
                $stats->noteNotListed('Show B', 'Lab Sonarr');
                $stats->unlisted()->noteNone('Lab Sonarr');
                return $stats;
            });
        $scope = $this->scope(ScanPhases::lane('sonarr'), titlePaths: ['/media/Series/Show']);

        $this->runLane($scope, $servarr);

        $summary = null;
        foreach (file($scope->progressFile, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            $event = json_decode($line, true);
            if (is_array($event) && ($event['type'] ?? '') === 'summary') {
                $summary = $event;
            }
        }
        self::assertIsArray($summary);
        self::assertSame('sonarr', $summary['phase']);
        self::assertSame([11, 12], $summary['merge']);
        self::assertSame(['updated' => 1, 'unchanged' => 0, 'skipped' => 0, 'failed' => 0, 'notListed:["Lab Sonarr",""]' => 1, 'listsNothing:["Lab Sonarr"]' => 1], $summary['counts'], 'the parent\'s closing line counts the title Sonarr does not have');
        self::assertSame(['titles' => [11], 'volumes' => [], 'entries' => [], 'files' => []], $summary['changed'], 'the parent announces the row after its merge');
    }

    /** @return iterable<string, array{string, bool}> */
    public static function forceLookupChoices(): iterable
    {
        foreach (['sonarr', 'radarr', 'lidarr'] as $type) {
            yield $type . ' bulk' => [$type, true];
            yield $type . ' targeted' => [$type, false];
        }
    }

    #[DataProvider('forceLookupChoices')]
    public function testAForceLaneUsesTheParentsSerializedBulkFlagWhateverItsEnvironmentHolds(string $type, bool $bulk): void
    {
        $servarr = $this->createMock(MediaManagerScanCalls::class);
        $servarr->expects(self::once())
            ->method('syncForceForDirectories')
            ->with(['/media/Series', '/media/Music'], $bulk, self::anything(), [7, 9], self::anything(), $type)
            ->willReturn(new MediaManagerSyncStats());
        $servarr->expects(self::never())->method('syncChangedTitles');

        $scope = $this->scope(
            ScanPhases::lane($type),
            scanDirectories: ['/media/Series', '/media/Music'],
            force: true,
            preferBulkPathLookup: $bulk,
            skipTitleIds: [7, 9],
        );
        $encoded = $scope->encode();
        self::assertTrue($encoded->isSuccess());
        $decoded = LaneScope::decode($encoded->getValue());
        self::assertTrue($decoded->isSuccess());
        $previous = getenv('TASK_TRIGGER_SOURCE');
        putenv('TASK_TRIGGER_SOURCE=' . ($bulk ? 'schedule' : 'scan-all'));
        try {
            $this->runLane($decoded->getValue(), $servarr);
        } finally {
            putenv($previous === false ? 'TASK_TRIGGER_SOURCE' : 'TASK_TRIGGER_SOURCE=' . $previous);
        }
    }

    /**
     * A forced scan scoped below a title, such as a season folder, reaches the manager as the
     * title's folder, as the sequential path resolves it. A directory at or above title depth
     * resolves to nothing and passes through unchanged.
     */
    public function testAForceMediaManagerLaneSyncsTheTitleFolderOfADirectoryBelowATitle(): void
    {
        $resolver = self::createStub(TitlePathResolver::class);
        $resolver->method('getTitlePath')->willReturnMap([
            ['/media/Series/Show/Season 01', '/media/Series/Show'],
            ['/media/Series/Show/Season 02', '/media/Series/Show'],
            ['/media/Movies', ''],
        ]);
        $servarr = $this->createMock(MediaManagerScanCalls::class);
        $servarr->expects(self::once())
            ->method('syncForceForDirectories')
            ->with(['/media/Series/Show', '/media/Movies'], self::anything(), self::anything(), self::anything(), self::anything(), 'sonarr')
            ->willReturn(new MediaManagerSyncStats());

        $this->runLane(
            $this->scope(
                ScanPhases::lane('sonarr'),
                scanDirectories: ['/media/Series/Show/Season 01', '/media/Series/Show/Season 02', '/media/Movies'],
                force: true,
            ),
            $servarr,
            titlePathResolver: $resolver,
        );
    }

    /**
     *  An empty FORCE scope must do nothing. The service reads an empty prefix list as
     * "the whole library", so passing it through would turn a scan with no configured
     * directories into a full-library sweep. The exact behavior LIBRARY_SCAN_CONTRACT
     * forbids.
     */
    public function testAForceMediaManagerLaneWithNoDirectoriesSyncsNothing(): void
    {
        $servarr = $this->createMock(MediaManagerScanCalls::class);
        $servarr->expects(self::never())->method('syncForceForDirectories');
        $servarr->expects(self::never())->method('syncChangedTitles');

        $this->runLane($this->scope(ScanPhases::lane('sonarr'), scanDirectories: [], force: true), $servarr);
    }

    // Media-server lanes

    public function testAQuickPlexLaneUsesTheScopedScanFlags(): void
    {
        $plex = $this->createMock(PlexScanCalls::class);
        $plex->expects(self::once())
            ->method('syncScopedForPaths')
            // sweep=false, checkFiles=false, respectWatermark=true. A plain scan never
            // sweeps a scope it did not fully walk.
            ->with(['/media/Series/Show'], false, false, true, self::anything(), MusicSectionMode::Include)
            ->willReturn([]);
        $jellyfin = $this->createMock(JellyfinFamilyScanCalls::class);
        $jellyfin->expects(self::never())->method('syncScopedForPaths');

        $this->runLane($this->scope(ScanPhases::lane('plex'), titlePaths: ['/media/Series/Show']), plex: $plex, jellyfin: $jellyfin);
    }

    public function testAForceEmbyLaneSweepsIgnoresTheWatermarkAndCarriesFullWalk(): void
    {
        $plex = $this->createMock(PlexScanCalls::class);
        $plex->expects(self::never())->method('syncScopedForPaths');
        $jellyfin = $this->createMock(JellyfinFamilyScanCalls::class);
        $jellyfin->expects(self::once())
            ->method('syncScopedForPaths')
            ->with(MediaServerService::from('emby'), ['/media/Series'], true, false, self::anything(), true, MusicSectionMode::Include)
            ->willReturn([]);

        $this->runLane(
            $this->scope(ScanPhases::lane('emby'), scanDirectories: ['/media/Series'], force: true, fullWalk: true),
            plex: $plex,
            jellyfin: $jellyfin,
        );
    }

    /**
     * A plain scan's Jellyfin lane asks for the sweep that follows a full walk the count check
     * started, as the scan's sequential pass does, and a lane of Scan & Update, which sweeps,
     * does not.
     */
    public function testAQuickJellyfinLaneAsksForTheSweepAfterTheCountCheck(): void
    {
        foreach ([false => true, true => false] as $force => $asks) {
            $jellyfin = $this->createMock(JellyfinFamilyScanCalls::class);
            $jellyfin->expects(self::once())
                ->method('syncScopedForPaths')
                ->with(MediaServerService::from('jellyfin'), self::anything(), $force, self::anything(), self::anything(), self::anything(), self::anything(), self::anything(), self::anything(), $asks)
                ->willReturn([]);

            $this->runLane(
                $force
                    ? $this->scope(ScanPhases::lane('jellyfin'), scanDirectories: ['/media/Series'], force: true)
                    : $this->scope(ScanPhases::lane('jellyfin'), titlePaths: ['/media/Series/Show']),
                jellyfin: $jellyfin,
            );
        }
    }

    public function testDeferredMusicHoldsBackTheMusicSectionsInEitherShape(): void
    {
        $plex = $this->createMock(PlexScanCalls::class);
        $plex->expects(self::once())
            ->method('syncScopedForPaths')
            ->with(self::anything(), self::anything(), self::anything(), self::anything(), self::anything(), MusicSectionMode::Exclude)
            ->willReturn([]);

        $this->runLane(
            $this->scope(ScanPhases::lane('plex'), titlePaths: ['/media/Music/Artist/Album'], skipMusicSections: true),
            plex: $plex,
        );
    }

    /**
     * A provider's outage is a warning, as it is on the sequential path, so the lane still
     * exits cleanly and reports its summary for the parent's final merge.
     */
    public function testAProviderOutageIsAWarningAndTheLaneStillReports(): void
    {
        $plex = self::createStub(PlexScanCalls::class);
        $plex->method('syncScopedForPaths')->willThrowException(new \RuntimeException('plex is down'));
        $scope = $this->scope(ScanPhases::lane('plex'), scanDirectories: ['/media/Series'], force: true);

        $exit = $this->runLane($scope, plex: $plex);

        self::assertSame(0, $exit, 'a degraded provider is not a failed lane');
        self::assertStringContainsString('"type":"summary"', (string) file_get_contents($scope->progressFile));
    }

    // Harness

    /** A failed manager lane reports its error and preserves pending merge work. */
    public function testAFailedLaneReturnsItsFailureSummaryToTheParent(): void
    {
        $servarr = self::createStub(MediaManagerScanCalls::class);
        $stats = self::createStub(MediaManagerSyncStats::class);
        $stats->method('getUpdated')->willThrowException(new \RuntimeException('lane refused'));
        $servarr->method('syncChangedTitles')->willReturnCallback(
            static function (array $paths, mixed $progress, \App\Library\Merge\DeferredMerge $merge) use ($stats): MediaManagerSyncStats {
                $merge->owe([11, 12]);
                return $stats;
            },
        );
        $scope = $this->scope(ScanPhases::lane('sonarr'), titlePaths: ['/media/Show']);
        $exit = $this->runLane($scope, $servarr);
        $lines = file($scope->progressFile, FILE_IGNORE_NEW_LINES) ?: [];
        $summary = $lines === [] ? null : json_decode($lines[array_key_last($lines)], true);

        self::assertSame([1, [
            'type' => 'summary', 'counts' => [], 'ok' => false, 'note' => 'lane refused',
            'merge' => [11, 12], 'changed' => ['titles' => [], 'volumes' => [], 'entries' => [], 'files' => []], 'servers' => [], 'phase' => 'sonarr',
        ]], [$exit, $summary]);
    }

    /** An empty changed-title ledger never becomes a scan-directory enrichment scope. */
    #[\PHPUnit\Framework\Attributes\DataProvider('quickLanes')]
    public function testAQuickLaneWithNoChangedTitlesDoesNoWork(EnrichmentLane $lane): void
    {
        $servarr = $this->createMock(MediaManagerScanCalls::class);
        $servarr->expects(self::never())->method('syncChangedTitles');
        $servarr->expects(self::never())->method('syncForceForDirectories');
        $plex = $this->createMock(PlexScanCalls::class);
        $plex->expects(self::never())->method('syncScopedForPaths');
        $jellyfin = $this->createMock(JellyfinFamilyScanCalls::class);
        $jellyfin->expects(self::never())->method('syncScopedForPaths');
        $scope = $this->scope($lane, scanDirectories: ['/media']);

        $exit = $this->runLane($scope, $servarr, $plex, $jellyfin);
        $events = array_map(static fn(string $line): mixed => json_decode($line, true), file($scope->progressFile, FILE_IGNORE_NEW_LINES) ?: []);

        self::assertSame([0, [
            ['type' => 'end', 'note' => 'nothing changed', 'phase' => $lane->phase()->value],
            ['type' => 'summary', 'counts' => $lane->isMediaManager() ? ['titles' => 0] : ['titles' => 0, 'files' => 0],
                'ok' => true, 'note' => '', 'merge' => [], 'changed' => ['titles' => [], 'volumes' => [], 'entries' => [], 'files' => []], 'servers' => [], 'phase' => $lane->phase()->value],
        ]], [$exit, $events]);
    }

    /**
     * A media server lane whose read left a page unanswered says how many in its counts, so the
     * scanning process's outcome, and the run's closing sentence, say that part of the library
     * was not read.
     */
    public function testAMediaServerLaneCountsThePagesItsServerDidNotAnswer(): void
    {
        $read = \App\MediaServer\Support\MediaServerSyncStats::fromSummary(['counts' => ['titles' => 3, 'files' => 4, 'pagesFailed' => 1]]);
        $plex = self::createStub(PlexScanCalls::class);
        $plex->method('syncScopedForPaths')->willReturn(['plex_main' => $read]);
        $scope = $this->scope(ScanPhases::lane('plex'), scanDirectories: ['/media/Music'], force: true);

        self::assertSame(0, $this->runLane($scope, plex: $plex));

        $events = $this->events($scope->progressFile);
        self::assertSame(['titles' => 3, 'files' => 4, 'pagesFailed' => 1], $events[count($events) - 1]['counts'] ?? null);
    }

    /** @return iterable<string, array{EnrichmentLane}> */
    public static function quickLanes(): iterable
    {
        foreach ([...ScanPhase::mediaManagers(), ...ScanPhase::mediaServers()] as $phase) {
            $lane = EnrichmentLane::forPhase($phase);
            \assert($lane !== null);
            yield $lane->value => [$lane];
        }
    }


    // Wave 2 lanes

    /**
     * A media server's wave 2 lane makes its music pass and then its growth pass, the twins of
     * the scanning process's own, tells the parent each pass's name first, and sends back what
     * each pass read, in order, before it ends.
     */
    public function testAMediaServerWaveTwoLaneMakesItsPassesInOrderAndSendsBackWhatEachRead(): void
    {
        $music = \App\MediaServer\Support\MediaServerSyncStats::fromSummary(['counts' => ['titles' => 5, 'files' => 7], 'readFolders' => ['/media/Music']]);
        $calls = [];
        $jellyfin = $this->createMock(JellyfinFamilyScanCalls::class);
        $jellyfin->expects(self::exactly(2))->method('syncScopedForPaths')->willReturnCallback(
            static function (MediaServerService $service, array $paths, bool $sweep, bool $respectWatermark, mixed $progress, bool $fullWalk, MusicSectionMode $music2, mixed $merge, array $pending) use (&$calls, $music): array {
                $calls[] = [$paths, $sweep, $respectWatermark, $music2, $pending];

                return $music2 === MusicSectionMode::Only ? ['jellyfin_main' => $music] : [];
            },
        );
        $scope = new LaneScope(ScanPhases::lane('jellyfin'), [], [], 0, 0, $this->tempDir . '/wave2_jellyfin.ndjson', waveTwoPasses: [
            new \App\Library\Scanner\Parallel\WaveTwoPass(\App\Library\Scanner\Parallel\WaveTwoPassKind::ServerMusic, 'music', 2, true, ['/media/Music/Artist/Album'], musicSections: MusicSectionMode::Only),
            new \App\Library\Scanner\Parallel\WaveTwoPass(\App\Library\Scanner\Parallel\WaveTwoPassKind::ServerGrowth, 'titles read during the scan', 1, false, ['/media/TV/Show'], musicSections: MusicSectionMode::Exclude, pendingTitlePaths: ['jellyfin_main' => ['/media/TV/Owed']]),
        ]);

        self::assertSame(0, $this->runLane(LaneScope::decode($scope->encode()->getValue())->getValue(), jellyfin: $jellyfin));

        self::assertSame([
            [['/media/Music/Artist/Album'], false, true, MusicSectionMode::Only, []],
            [['/media/TV/Show'], false, true, MusicSectionMode::Exclude, ['jellyfin_main' => ['/media/TV/Owed']]],
        ], $calls);
        $events = $this->events($scope->progressFile);
        $types = array_map(static fn(array $event): mixed => $event['type'] ?? null, $events);
        self::assertSame(['pass', 'pass', 'end', 'summary'], array_values(array_filter(
            $types,
            static fn(mixed $type): bool => $type !== 'advance' && $type !== 'note',
        )));
        self::assertSame(['music', 2, 1], [$events[0]['note'] ?? null, $events[0]['done'] ?? null, $events[0]['total'] ?? null]);
        $saved = $events[count($events) - 1]['waveTwo'] ?? null;
        self::assertIsArray($saved);
        $results = array_map(\App\Library\Scanner\Parallel\WaveTwoPassResult::fromSaved(...), $saved);
        self::assertSame(5, ($results[0]->serverStats['jellyfin_main'] ?? null)?->getTitles());
        self::assertSame([], $results[1]?->serverStats);
    }

    /**
     * A media manager's wave 2 lane makes its scoped sync and leaves its row open, because the
     * scanning process makes the owed read pass after the lanes join.
     */
    public function testAMediaManagerWaveTwoLaneLeavesItsRowOpenForTheOwedReadPass(): void
    {
        $servarr = $this->createMock(MediaManagerScanCalls::class);
        $servarr->expects(self::once())
            ->method('syncChangedTitles')
            ->with(['/media/Music/Artist/Album'], self::anything(), self::anything(), 'lidarr')
            ->willReturn(new MediaManagerSyncStats());
        $servarr->expects(self::never())->method('syncOwedTitles');
        $scope = new LaneScope(ScanPhases::lane('lidarr'), [], [], 0, 0, $this->tempDir . '/wave2_lidarr.ndjson', waveTwoPasses: [
            new \App\Library\Scanner\Parallel\WaveTwoPass(\App\Library\Scanner\Parallel\WaveTwoPassKind::ManagerScoped, 'held albums and new titles', 2, true, ['/media/Music/Artist/Album']),
        ]);

        $this->runLane($scope, $servarr);

        $types = array_map(static fn(array $event): mixed => $event['type'] ?? null, $this->events($scope->progressFile));
        self::assertNotContains('end', $types);
        self::assertSame('summary', $types[count($types) - 1]);
    }

    /**
     * A media manager's force lane tells the scan which connections it read in a full sync but for
     * the albums it held back, and its wave 2 lane hands those albums on to the pass that reads them.
     */
    public function testAForceLaneReportsItsFullSyncsAndWaveTwoPassesTheHeldBackAlbumsOn(): void
    {
        $stats = new MediaManagerSyncStats();
        $stats->noteFullSync(3);
        $given = [];
        $servarr = $this->createStub(MediaManagerScanCalls::class);
        $servarr->method('syncForceForDirectories')->willReturnCallback(static function (array $paths, bool $bulk, mixed $progress, array $skip, mixed $merge, ?string $type, ?\App\MediaManager\HeldBackAlbums $heldBack) use (&$given, $stats): MediaManagerSyncStats {
            $given[] = [$skip, $heldBack?->toSaved()];

            return $stats;
        });
        $waveOne = new LaneScope(ScanPhases::lane('lidarr'), [], ['/media/Music'], 0, 0, $this->tempDir . '/wave1_lidarr.ndjson', force: true, skipTitleIds: [11]);
        $waveTwo = new LaneScope(ScanPhases::lane('lidarr'), [], [], 0, 0, $this->tempDir . '/wave2_lidarr.ndjson', waveTwoPasses: [
            new \App\Library\Scanner\Parallel\WaveTwoPass(\App\Library\Scanner\Parallel\WaveTwoPassKind::ManagerScoped, 'held albums and new titles', 2, true, ['/media/Music/Artist/Album'], force: true, heldBack: new \App\MediaManager\HeldBackAlbums([11], [3])),
        ]);

        $this->runLane($waveOne, $servarr);
        $this->runLane($waveTwo, $servarr);

        $events = $this->events($waveOne->progressFile);
        self::assertSame([3], $events[count($events) - 1]['fullSyncs'] ?? null);
        self::assertSame([[[11], null], [[], ['titleIds' => [11], 'fullSyncs' => [3]]]], $given);
    }

    /** @return list<array<string, mixed>> */
    private function events(string $progressFile): array
    {
        $events = [];
        foreach (file($progressFile, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            $event = json_decode($line, true);
            if (is_array($event)) {
                $events[] = \App\Core\Utils\Cast::toStringKeyedArray($event);
            }
        }

        return $events;
    }

    /**
     * @param list<string> $titlePaths
     * @param list<string> $scanDirectories
     * @param list<int> $skipTitleIds
     */
    private function scope(
        EnrichmentLane $lane,
        array          $titlePaths = [],
        array          $scanDirectories = [],
        bool           $force = false,
        bool           $fullWalk = false,
        bool           $preferBulkPathLookup = false,
        array          $skipTitleIds = [],
        bool           $skipMusicSections = false,
    ): LaneScope {
        return new LaneScope(
            $lane,
            $titlePaths,
            $scanDirectories,
            0,
            0,
            $this->tempDir . '/lane_' . $lane->value . '_progress.ndjson',
            $force,
            $fullWalk,
            $preferBulkPathLookup,
            $skipTitleIds,
            $skipMusicSections,
        );
    }

    private function runLane(
        LaneScope                   $scope,
        ?MediaManagerScanCalls         $servarr = null,
        ?PlexScanCalls            $plex = null,
        ?JellyfinFamilyScanCalls  $jellyfin = null,
        ?TitlePathResolver          $titlePathResolver = null,
    ): int {
        $servarr ??= self::createStub(MediaManagerScanCalls::class);
        $plex ??= self::createStub(PlexScanCalls::class);
        $jellyfin ??= self::createStub(JellyfinFamilyScanCalls::class);
        if ($titlePathResolver === null) {
            $titlePathResolver = self::createStub(TitlePathResolver::class);
            $titlePathResolver->method('getTitlePath')->willReturn('');
        }

        $jobs = self::createStub(JobCancelRequests::class);
        $jobs->method('isCancelRequested')->willReturn(Result::successWithBool(false, 'not canceled', LogLevel::Debug)->withCategory('test'));
        $logger = self::createStub(LoggerInterface::class);

        // The factory is final by design (it is a two-line constructor injection point),
        // so this builds a real one over a mocked repository rather than doubling it.
        $abortFactory = new LaneAbortWatchFactory(new \App\Core\Utils\SystemMonotonicClock(), $jobs, $logger);

        $runner = new EnrichmentLaneRunner(
            ForwardingMediaManagerScanSync::registry($servarr),
            new ForwardingMediaServerSync($plex, $jellyfin),
            $titlePathResolver,
            $abortFactory,
            self::createStub(VersionedCache::class),
            $logger,
            new \App\Library\Scanner\Parallel\LaneProgressWriterFactory(new \App\Core\Utils\ResultHandler(self::createStub(\App\Core\Logging\LoggerInterface::class))),
            self::createStub(\App\Library\Scanner\Parallel\MetadataProviderLaneRunner::class),
        );

        return $runner->run($scope);
    }
}
