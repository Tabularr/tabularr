<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner\Parallel;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Scanner\Parallel\LaneScope;
use App\Library\Scanner\Parallel\LaneSupervisor;
use App\Library\Scanner\Parallel\LaneSupervisorFactory;
use App\Library\Scanner\Parallel\ParallelEnrichmentCoordinator;
use App\Library\Scanner\Parallel\ParallelEnrichmentPlan;
use App\Library\ValueObjects\ScanGates;
use App\Library\ValueObjects\ScanPhase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Scanner\ScanPhases;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The activation predicate and the deferred set (docs/LIBRARY_SCAN_CONTRACT.md "Running
 * phases in parallel").
 *
 *  The load-bearing tests here are the deferred-set ones. Lidarr's artist resolution
 * reads the MusicBrainz id that media-info extraction produces and the metadata merge
 * materialises, so a Lidarr pass that runs *before* that phase loses a nomination tier
 * for a path-disagreeing artist, concludes "no match", and Part B persists that verdict
 * as a `mediamanager_title_absences` row, which then retires that title's owed read for
 * good. A mis-ordered lane does not merely miss data; it poisons the marker the owed read
 * retires on.
 *
 * What is NOT load-bearing, and was wrong before: deferring music *wholesale*. Only an
 * album whose files THIS scan is still reading has unsettled inputs. The rest ride wave
 * 1 with the video, and these tests pin that narrowing as much as the boundary itself.
 */
final class ParallelEnrichmentCoordinatorTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** @var array<string, bool> */
    private array $musicPaths = [];

    /** @var array{ids: list<int>, paths: list<string>} */
    private array $deferred = ['ids' => [], 'paths' => []];

    private function makeCoordinator(bool $settingEnabled = true): ParallelEnrichmentCoordinator
    {
        $config = self::createStub(Config::class);
        $config->method('settingBool')->willReturnCallback(
            static fn(string $key): bool => $key === 'scan.parallel_enrichment' ? $settingEnabled : false,
        );

        $identities = [];
        foreach ($this->musicPaths as $path => $isMusic) {
            $identities[$path] = ['id' => crc32($path), 'music' => $isMusic];
        }

        $repository = self::createStub(MediaIdentityRepository::class);
        $repository->method('findTitleIdentitiesByPaths')->willReturn(Result::successWithArray($identities));
        $repository->method('findMusicTitlesForFileIds')->willReturn(Result::successWithArray($this->deferred));

        $logger = self::createStub(LoggerInterface::class);

        return new ParallelEnrichmentCoordinator(
            $config,
            $repository,
            self::createStub(LaneSupervisorFactory::class),
            $logger,
            new ResultHandler($logger),
        );
    }

    /** @return list<ScanPhase> */
    private function allEnrichmentPhases(): array
    {
        return [
            ScanPhase::mediaInfo(),
            ScanPhases::of('sonarr'),
            ScanPhases::of('radarr'),
            ScanPhases::of('lidarr'),
            ScanPhases::of('plex'),
            ScanPhases::of('jellyfin'),
            ScanPhases::of('emby'),
        ];
    }

    /** @return list<int> */
    private function pendingFiles(int $count): array
    {
        return range(1, max(1, $count));
    }

    /**
     * A quick-shape scope large enough to be a workstream in its own right. Anything
     * smaller is legitimately sequential, so a test that wants to observe the partition
     * has to clear the floor first or it observes the floor instead.
     *
     * @return list<string>
     */
    private function bigVideoScope(): array
    {
        $scope = [];
        for ($i = 0; $i < SettingsRegistry::SCAN_PARALLEL_MIN_QUICK_TITLES; $i++) {
            $scope[] = '/media/Series/Show ' . $i;
        }

        return $scope;
    }

    // The deferred set

    public function testAnAlbumThisScanIsStillReadingIsHeldForWaveTwo(): void
    {
        $album = '/media/Music/M2M/Shades of Purple';
        $this->deferred = ['ids' => [11], 'paths' => [$album]];

        $plan = $this->makeCoordinator()->plan(
            ScanGates::scan(),
            [$album, ...$this->bigVideoScope()],
            $this->pendingFiles(SettingsRegistry::SCAN_PARALLEL_MIN_MEDIAINFO_FILES),
            $this->allEnrichmentPhases(),
        );

        self::assertTrue($plan->enabled, 'reason was: ' . $plan->reason);
        self::assertSame($this->bigVideoScope(), $plan->laneTitlePaths);
        self::assertSame([$album], $plan->deferredMusicTitlePaths);
        self::assertSame([11], $plan->deferredMusicTitleIds);

        foreach ($plan->deferredMusicTitlePaths as $deferredPath) {
            self::assertNotContains(
                $deferredPath,
                $plan->laneTitlePaths,
                'A deferred album reaching wave 1 lets Lidarr write a permanent false "no match" probe row.',
            );
        }
    }

    /**
     * The narrowing the coordinator exists for. An album with no pending file had its tags
     * read by an earlier scan; nothing this scan does will move them, so holding it back
     * buys nothing and costs a whole extra pass.
     */
    public function testASettledAlbumRidesWaveOneWithTheVideo(): void
    {
        // Album titles are in the ledger, but none of them owns a pending-mediainfo file.
        $this->deferred = ['ids' => [], 'paths' => []];
        $album = '/media/Music/Aqua/Aquarium';

        $plan = $this->makeCoordinator()->plan(
            ScanGates::scan(),
            [$album, ...$this->bigVideoScope()],
            $this->pendingFiles(SettingsRegistry::SCAN_PARALLEL_MIN_MEDIAINFO_FILES),
            $this->allEnrichmentPhases(),
        );

        self::assertTrue($plan->enabled, 'reason was: ' . $plan->reason);
        self::assertContains($album, $plan->laneTitlePaths, 'a settled album must ride wave 1');
        self::assertSame([], $plan->deferredMusicTitlePaths);
        self::assertFalse($plan->hasDeferredMusic());
    }

    public function testAForceMediaInfoPassDefersEveryAlbumInScope(): void
    {
        // Every live file is about to be re-read, so no album's tags are settled.
        $this->musicPaths = [
            '/media/Music/Aqua/Aquarium' => true,
            '/media/Series/Some Show' => false,
        ];
        $this->deferred = ['ids' => [], 'paths' => []];

        $plan = $this->makeCoordinator()->plan(
            new ScanGates(
                reconcileFiles: true,
                forcePopulateMediaInfo: true,
                forcePopulateServarr: true,
            ),
            array_keys($this->musicPaths),
            [],
            $this->allEnrichmentPhases(),
            ['/media'],
        );

        self::assertTrue($plan->enabled);
        self::assertSame(['/media/Music/Aqua/Aquarium'], $plan->deferredMusicTitlePaths);
    }

    public function testATitleWithNoRowYetIsNotDeferred(): void
    {
        // The reconcile just created it, so the identity lookup returns nothing. Sending
        // unknowns to wave 2 would cost a whole extra pass for the common case of a
        // brand-new episode.
        $this->musicPaths = [];
        $this->deferred = ['ids' => [], 'paths' => []];

        $plan = $this->makeCoordinator()->plan(
            ScanGates::scan(),
            $this->bigVideoScope(),
            $this->pendingFiles(10_000),
            $this->allEnrichmentPhases(),
        );

        self::assertTrue($plan->enabled, 'reason was: ' . $plan->reason);
        self::assertSame($this->bigVideoScope(), $plan->laneTitlePaths);
        self::assertSame([], $plan->deferredMusicTitlePaths);
    }

    // Force passes get lanes

    /**
     *  Scan & Update, the everyday scan, used to be refused outright. Its satellite
     * workloads share no API hosts, so each provider gets its own lane even though its
     * media-info gap-fill is usually tiny.
     */
    public function testScanAndUpdateRunsInParallelWithOneForceShapedLanePerProvider(): void
    {
        $plan = $this->makeCoordinator()->plan(
            ScanGates::scanAndUpdate(),
            ['/media/Series/Show'],
            $this->pendingFiles(9),
            $this->allEnrichmentPhases(),
            ['/media/Series', '/media/Movies'],
        );

        self::assertTrue($plan->enabled, 'reason was: ' . $plan->reason);
        self::assertTrue($plan->servarrForce);
        self::assertTrue($plan->mediaServerForce);
        self::assertFalse($plan->fullMediaServerWalk);
        self::assertSame(
            [
                ScanPhases::lane('sonarr'),
                ScanPhases::lane('radarr'),
                ScanPhases::lane('lidarr'),
                ScanPhases::lane('plex'),
                ScanPhases::lane('jellyfin'),
                ScanPhases::lane('emby'),
            ],
            $plan->lanes,
        );
    }

    public function testDeepScanAndUpdateCarriesTheFullWalkFlag(): void
    {
        $plan = $this->makeCoordinator()->plan(
            ScanGates::deepScanAndUpdate(),
            ['/media/Series/Show'],
            $this->pendingFiles(9),
            $this->allEnrichmentPhases(),
            ['/media/Series'],
        );

        self::assertTrue($plan->enabled, 'reason was: ' . $plan->reason);
        self::assertTrue($plan->fullMediaServerWalk);
    }

    public function testTheParentsBulkLookupChoiceReachesThePlan(): void
    {
        $plan = $this->makeCoordinator()->plan(
            ScanGates::scanAndUpdate(),
            ['/media/Series/Show'],
            $this->pendingFiles(9),
            $this->allEnrichmentPhases(),
            ['/media/Series'],
            true,
        );

        self::assertTrue($plan->preferBulkServarrLookup);
    }

    /**
     * A force pass with no configured directories has no scope its lanes could use. The
     * service would read an empty prefix list as "the whole library".
     */
    public function testAForcePassWithNoDirectoriesStaysSequential(): void
    {
        $plan = $this->makeCoordinator()->plan(
            ScanGates::scanAndUpdate(),
            ['/media/Series/Show'],
            $this->pendingFiles(9),
            $this->allEnrichmentPhases(),
            [],
        );

        self::assertFalse($plan->enabled);
        self::assertStringContainsString('big enough to be worth a second process', $plan->reason);
    }

    // The two-workstream gate

    /**
     *  The case the old mediainfo-only gate got wrong in the other direction: a big
     * satellite scope with a small media-info backlog. Two lanes are still two
     * independent workstreams, and running them at once is still the win.
     */
    public function testABigSatelliteScopeParallelizesEvenWithFewPendingFiles(): void
    {
        $scope = [];
        for ($i = 0; $i < SettingsRegistry::SCAN_PARALLEL_MIN_QUICK_TITLES; $i++) {
            $scope[] = '/media/Series/Show ' . $i;
        }

        $plan = $this->makeCoordinator()->plan(
            ScanGates::scan(),
            $scope,
            $this->pendingFiles(10),
            $this->allEnrichmentPhases(),
            ['/media/Series'],
        );

        self::assertTrue($plan->enabled, 'reason was: ' . $plan->reason);
        self::assertFalse($plan->servarrForce);
    }

    public function testASmallScanStaysSequential(): void
    {
        $plan = $this->makeCoordinator()->plan(
            ScanGates::scan(),
            ['/media/Series/Show'],
            $this->pendingFiles(SettingsRegistry::SCAN_PARALLEL_MIN_MEDIAINFO_FILES - 1),
            $this->allEnrichmentPhases(),
            ['/media/Series'],
        );

        self::assertFalse($plan->enabled);
        self::assertStringContainsString('big enough to be worth a second process', $plan->reason);
    }

    /**
     * A big media-info backlog alone is one workstream. Spawning for it would pay two
     * process bootstraps to run a satellite pass over three titles.
     */
    public function testABigMediaInfoBacklogWithATinyScopeStaysSequential(): void
    {
        $plan = $this->makeCoordinator()->plan(
            ScanGates::scan(),
            ['/media/Series/Show'],
            $this->pendingFiles(50_000),
            $this->allEnrichmentPhases(),
            ['/media/Series'],
        );

        self::assertFalse($plan->enabled);
        self::assertStringContainsString('only one workstream was big enough', $plan->reason);
    }

    public function testTheOwnerCanSwitchItOff(): void
    {
        $plan = $this->makeCoordinator(settingEnabled: false)->plan(
            ScanGates::scan(),
            ['/media/Series/Show'],
            $this->pendingFiles(50_000),
            $this->allEnrichmentPhases(),
            ['/media/Series'],
        );

        self::assertFalse($plan->enabled);
        self::assertSame('disabled by setting', $plan->reason);
    }

    public function testNoSatellitePhaseMeansNothingToOverlap(): void
    {
        $plan = $this->makeCoordinator()->plan(
            ScanGates::scan(),
            ['/media/Series/Show'],
            $this->pendingFiles(50_000),
            [ScanPhase::mediaInfo()],
            ['/media/Series'],
        );

        self::assertFalse($plan->enabled);
        self::assertSame('no satellite phase in the plan', $plan->reason);
    }

    public function testOnlyTheConnectedProvidersGetALane(): void
    {
        $plan = $this->makeCoordinator()->plan(
            ScanGates::scanAndUpdate(),
            ['/media/Series/Show'],
            $this->pendingFiles(50_000),
            [ScanPhase::mediaInfo(), ScanPhases::of('plex')],
            ['/media/Series'],
        );

        self::assertTrue($plan->enabled, 'reason was: ' . $plan->reason);
        self::assertSame([ScanPhases::lane('plex')], $plan->lanes);
    }

    /** @return iterable<string, array{bool}> */
    public static function bulkLookupChoices(): iterable
    {
        yield 'bulk' => [true];
        yield 'targeted' => [false];
    }

    /**
     * Each provider's lane gets only the holds that concern it: the deferred albums go to the
     * Lidarr lane, which alone syncs albums, and the music-section hold to the media-server
     * lanes.
     */
    #[DataProvider('bulkLookupChoices')]
    public function testEachLaneScopeCarriesOnlyTheHoldsThatConcernItsProvider(bool $bulk): void
    {
        $base = $this->createTemporaryDirectory('coordinator-start');
        mkdir($base . '/app/bin', 0777, true);
        mkdir($base . '/tmp', 0777, true);
        file_put_contents($base . '/app/bin/scan-enrich.php', "<?php\nexit(0);\n");
        $config = self::createStub(Config::class);
        $config->method('getAppDir')->willReturn($base . '/app');
        $config->method('getTempDir')->willReturn($base . '/tmp');
        // Two at once, so the queue is in the path: a held lane's scope is written up front
        // like the others, and every lane still runs.
        $config->method('scanLanesAtOnce')->willReturn([2, 'held for the test']);
        $logger = self::createStub(LoggerInterface::class);
        $factory = self::createStub(LaneSupervisorFactory::class);
        $factory->method('create')->willReturn(new LaneSupervisor(new \App\Core\Utils\SystemMonotonicClock(), $config, $logger));
        $coordinator = new ParallelEnrichmentCoordinator(
            $config,
            self::createStub(MediaIdentityRepository::class),
            $factory,
            $logger,
            new ResultHandler($logger),
        );
        $plan = ParallelEnrichmentPlan::parallel(
            [],
            ['/media/Music/Artist/Album'],
            [5],
            [ScanPhases::lane('sonarr'), ScanPhases::lane('radarr'), ScanPhases::lane('lidarr'), ScanPhases::lane('jellyfin')],
            servarrForce: true,
            mediaServerForce: true,
            fullMediaServerWalk: true,
            preferBulkServarrLookup: $bulk,
        );

        $supervisor = $coordinator->start($plan, ['/media'], 0);
        self::assertNotNull($supervisor);
        self::assertSame(
            '2 of the 4 lanes run at once and the rest start as those finish (held for the test).',
            $supervisor->limitNote(),
        );
        $scopes = [];
        foreach (glob($base . '/tmp/scan-enrich-lanes-*/lane_*_scope.json') ?: [] as $file) {
            $scope = LaneScope::decode((string) file_get_contents($file))->getValue();
            $scopes[$scope->lane->value] = $scope;
        }
        $supervisor->join(static function (): void {});
        $supervisor->shutdown();

        ksort($scopes);
        self::assertSame(['jellyfin', 'lidarr', 'radarr', 'sonarr'], array_keys($scopes));
        foreach (['sonarr', 'radarr', 'lidarr'] as $type) {
            self::assertSame($bulk, self::scopeOf($scopes, $type)->preferBulkPathLookup);
        }
        self::assertSame([], self::scopeOf($scopes, 'sonarr')->skipTitleIds);
        self::assertSame([5], self::scopeOf($scopes, 'lidarr')->skipTitleIds);
        self::assertFalse(self::scopeOf($scopes, 'lidarr')->skipMusicSections);
        self::assertFalse(self::scopeOf($scopes, 'lidarr')->fullWalk);
        self::assertTrue(self::scopeOf($scopes, 'jellyfin')->skipMusicSections);
        self::assertTrue(self::scopeOf($scopes, 'jellyfin')->fullWalk);
    }

    /**
     * A plain scan runs each metadata provider as a lane of its own beside the media managers and
     * media servers, with the pass its gates give it.
     */
    public function testAPlainScanRunsEachMetadataProviderAsALaneWithItsPass(): void
    {
        $plan = $this->makeCoordinator()->plan(
            ScanGates::scan(),
            $this->bigVideoScope(),
            $this->pendingFiles(SettingsRegistry::SCAN_PARALLEL_MIN_MEDIAINFO_FILES),
            [...$this->allEnrichmentPhases(), ScanPhases::of('thetvdb'), ScanPhases::of('themoviedb')],
        );

        self::assertTrue($plan->enabled, 'reason was: ' . $plan->reason);
        self::assertContains(ScanPhases::lane('thetvdb'), $plan->lanes);
        self::assertContains(ScanPhases::lane('themoviedb'), $plan->lanes);
        self::assertSame(['thetvdb' => 'changed', 'themoviedb' => 'changed'], $plan->providerPasses);
    }

    /** A provider's lane is a workstream of its own, so it and media info make a plan parallel. */
    public function testAProviderLaneAndMediaInfoAreTwoWorkstreams(): void
    {
        $plan = $this->makeCoordinator()->plan(
            ScanGates::scanAndUpdate(),
            ['/media/Series/Show'],
            $this->pendingFiles(SettingsRegistry::SCAN_PARALLEL_MIN_MEDIAINFO_FILES),
            [ScanPhase::mediaInfo(), ScanPhases::of('thetvdb')],
            [],
        );

        self::assertTrue($plan->enabled, 'reason was: ' . $plan->reason);
        self::assertSame([ScanPhases::lane('thetvdb')], $plan->lanes);
        self::assertSame(['thetvdb' => 'missing'], $plan->providerPasses);
    }

    /** The daily refresh reads the change feed, not what a scan's sources write, so it is never a lane. */
    public function testTheRefreshAndTheOwedPassAreNeverLanes(): void
    {
        foreach ([ScanGates::refreshMetadataProviders(), ScanGates::fetchOwedMetadataProvider('thetvdb')] as $gates) {
            $plan = $this->makeCoordinator()->plan(
                $gates,
                [],
                [],
                [ScanPhases::of('thetvdb'), ScanPhases::of('themoviedb')],
                [],
            );

            self::assertFalse($plan->enabled);
            self::assertSame([], $plan->lanes);
        }
    }

    /** A provider lane's scope carries its pass, the library cover, and an inbox, and no media server's flags. */
    public function testAProviderLanesScopeCarriesItsPassAndInbox(): void
    {
        $base = $this->createTemporaryDirectory('coordinator-provider');
        mkdir($base . '/app/bin', 0777, true);
        mkdir($base . '/tmp', 0777, true);
        file_put_contents($base . '/app/bin/scan-enrich.php', "<?php\nexit(0);\n");
        $config = self::createStub(Config::class);
        $config->method('getAppDir')->willReturn($base . '/app');
        $config->method('getTempDir')->willReturn($base . '/tmp');
        $config->method('scanLanesAtOnce')->willReturn([1, 'held for the test']);
        $logger = self::createStub(LoggerInterface::class);
        $factory = self::createStub(LaneSupervisorFactory::class);
        $factory->method('create')->willReturn(new LaneSupervisor(new \App\Core\Utils\SystemMonotonicClock(), $config, $logger));
        $coordinator = new ParallelEnrichmentCoordinator($config, self::createStub(MediaIdentityRepository::class), $factory, $logger, new ResultHandler($logger));
        $plan = ParallelEnrichmentPlan::parallel(
            ['/media/Series/Show'],
            ['/media/Music/Artist/Album'],
            [5],
            [ScanPhases::lane('sonarr'), ScanPhases::lane('jellyfin'), ScanPhases::lane('thetvdb')],
            mediaServerForce: true,
            fullMediaServerWalk: true,
            providerPasses: ['thetvdb' => 'changed'],
        );

        $supervisor = $coordinator->start($plan, ['/media'], 0, true);
        self::assertNotNull($supervisor);
        self::assertSame(2, $supervisor->runningCount(), 'The provider lane starts beside the one the limit lets run.');
        $scopes = [];
        foreach (glob($base . '/tmp/scan-enrich-lanes-*/lane_*_scope.json') ?: [] as $file) {
            $scope = LaneScope::decode((string) file_get_contents($file))->getValue();
            $scopes[$scope->lane->value] = $scope;
        }
        $supervisor->join(static function (): void {});
        $supervisor->shutdown();

        $provider = self::scopeOf($scopes, 'thetvdb');
        self::assertSame('changed', $provider->providerPass);
        self::assertTrue($provider->coversEveryLibrary);
        self::assertStringEndsWith('lane_thetvdb_inbox.ndjson', $provider->inboxFile);
        self::assertSame(['/media/Series/Show'], $provider->titlePaths);
        self::assertFalse($provider->force);
        self::assertFalse($provider->fullWalk);
        self::assertFalse($provider->skipMusicSections);
        self::assertSame('', self::scopeOf($scopes, 'jellyfin')->inboxFile);
        self::assertTrue(self::scopeOf($scopes, 'jellyfin')->skipMusicSections);
    }

    /**
     * The lane limit is asked with the number of provider lanes the plan starts, because
     * those start at once whatever the limit is and the memory they hold is not there for
     * the lanes the limit counts, and with the number of files the scan walked, which the
     * scanning process grows with.
     */
    public function testTheLaneLimitIsAskedWithHowManyProviderLanesStart(): void
    {
        $base = $this->createTemporaryDirectory('coordinator-provider-count');
        mkdir($base . '/app/bin', 0777, true);
        mkdir($base . '/tmp', 0777, true);
        file_put_contents($base . '/app/bin/scan-enrich.php', "<?php\nexit(0);\n");
        $config = $this->createMock(Config::class);
        $config->method('getAppDir')->willReturn($base . '/app');
        $config->method('getTempDir')->willReturn($base . '/tmp');
        $config->expects(self::once())->method('scanLanesAtOnce')->with(2, 69887)->willReturn([1, 'held for the test']);
        $logger = self::createStub(LoggerInterface::class);
        $factory = self::createStub(LaneSupervisorFactory::class);
        $factory->method('create')->willReturn(new LaneSupervisor(new \App\Core\Utils\SystemMonotonicClock(), $config, $logger));
        $coordinator = new ParallelEnrichmentCoordinator($config, self::createStub(MediaIdentityRepository::class), $factory, $logger, new ResultHandler($logger));
        $plan = ParallelEnrichmentPlan::parallel(
            ['/media/Series/Show'],
            [],
            [],
            [ScanPhases::lane('sonarr'), ScanPhases::lane('plex'), ScanPhases::lane('thetvdb'), ScanPhases::lane('themoviedb')],
            mediaServerForce: true,
            providerPasses: ['thetvdb' => 'missing', 'themoviedb' => 'missing'],
        );

        $supervisor = $coordinator->start($plan, ['/media'], 0, true, [], 69887);
        self::assertNotNull($supervisor);
        $supervisor->join(static function (): void {});
        $supervisor->shutdown();
    }

    /** @param array<string, LaneScope> $scopes */
    private static function scopeOf(array $scopes, string $lane): LaneScope
    {
        self::assertArrayHasKey($lane, $scopes);

        return $scopes[$lane];
    }

    public function testAPartitionFailureFallsBackToSequentialRatherThanGuessing(): void
    {
        $config = self::createStub(Config::class);
        $config->method('settingBool')->willReturn(true);

        $repository = self::createStub(MediaIdentityRepository::class);
        $repository->method('findMusicTitlesForFileIds')->willReturn(Result::databaseFailure('busy'));

        $logger = self::createStub(LoggerInterface::class);
        $coordinator = new ParallelEnrichmentCoordinator(
            $config,
            $repository,
            self::createStub(LaneSupervisorFactory::class),
            $logger,
            new ResultHandler($logger),
        );

        $plan = $coordinator->plan(
            ScanGates::scan(),
            ['/media/Music/Album'],
            $this->pendingFiles(50_000),
            $this->allEnrichmentPhases(),
            ['/media'],
        );

        // Guessing here would mean guessing which albums are unsettled, and guessing
        // wrong in the "it is settled" direction is the permanent-probe-row failure.
        self::assertFalse($plan->enabled);
        self::assertStringContainsString('partition', $plan->reason);
    }
}
