<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner\Progress;

use App\Core\Logging\LoggerInterface;
use App\Library\Scanner\NullScanProgressListener;
use App\Library\Scanner\Progress\MediaInfoReadCosts;
use App\Library\Scanner\Progress\MediaInfoStep;
use App\Library\Scanner\Progress\MediaServerStep;
use App\Library\Scanner\Progress\MergeStep;
use App\Library\Scanner\Progress\MetadataProviderStep;
use App\Library\Scanner\Progress\ScanStepCatalog;
use App\Library\Scanner\Progress\WalkStep;
use App\Library\Scanner\ScanProgressReporter;
use App\Library\ValueObjects\ScanGates;
use App\Library\ValueObjects\ScanPhase;
use App\Library\ValueObjects\ScanPlan;
use App\Library\ValueObjects\ScanWorkload;
use App\MediaInfo\MediaInfoParseSpeed;
use App\MediaManager\MediaManagerReadPace;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Scanner\ScanPhases;
use Tests\Support\Scanner\ScanStepFeeds;

/**
 * What each scan step costs in seconds, from the costs it declares, as the progress bar sizes it.
 */
final class ScanStepCostsTest extends TestCase
{
    public function testAFilesClassFollowsItsExtension(): void
    {
        self::assertSame(WalkStep::AUDIO, WalkStep::fileClass('/lib/Music/Album/01.FLAC'));
        self::assertSame(WalkStep::VIDEO, WalkStep::fileClass('/lib/Movies/Film (2001)/Film.mkv'));
        self::assertSame(WalkStep::OTHER, WalkStep::fileClass('/lib/Movies/Film (2001)/Film.en.srt'));
        self::assertSame(WalkStep::OTHER, WalkStep::fileClass('/lib/Movies/Film (2001)/README'));
        self::assertTrue(WalkStep::isAudio('/lib/Music/Album/01.mp3'));
        self::assertFalse(WalkStep::isAudio('/lib/Movies/Film.mp4'));
    }

    public function testMediaInfoCostsScaleWithTheWorkers(): void
    {
        self::assertEqualsWithDelta(0.0474, (new MediaInfoReadCosts(8))->fileSeconds(false), 1e-9);
        self::assertEqualsWithDelta(0.0188, (new MediaInfoReadCosts(8))->fileSeconds(true), 1e-9);
        self::assertEqualsWithDelta(0.0237, (new MediaInfoReadCosts(16))->fileSeconds(false), 1e-9);
        self::assertEqualsWithDelta(0.0474 * 8, (new MediaInfoReadCosts(0))->fileSeconds(false), 1e-9, 'No workers reads as one.');
    }

    /** The lab's media info phase was about 9 times shorter at Fast. */
    public function testFastParseSpeedDividesMediaInfosCosts(): void
    {
        self::assertEqualsWithDelta(0.0474 / 9, (new MediaInfoReadCosts(8, MediaInfoParseSpeed::Fast))->fileSeconds(false), 1e-9);
        self::assertEqualsWithDelta(0.0188 / 9, (new MediaInfoReadCosts(8, MediaInfoParseSpeed::Fast))->fileSeconds(true), 1e-9);
        self::assertEqualsWithDelta(0.0474 / 2 / 9, (new MediaInfoReadCosts(16, MediaInfoParseSpeed::Fast))->fileSeconds(false), 1e-9);
        self::assertEqualsWithDelta(0.0474, (new MediaInfoReadCosts(8, MediaInfoParseSpeed::Standard))->fileSeconds(false), 1e-9);
    }

    /** A slice's files earn exactly the slice's reconcile time between them. */
    /** A walk slower than its estimate slows media info's costs, and the slowdown outlasts a change of workers or detail. */
    public function testASlowdownMultipliesMediaInfosCostsAndOutlastsOtherChanges(): void
    {
        $slowed = (new MediaInfoReadCosts(8))->withSlowdown(4.0);

        self::assertEqualsWithDelta(0.0474 * 4, $slowed->fileSeconds(false), 1e-9);
        self::assertEqualsWithDelta(0.0237 * 4, $slowed->withWorkers(16)->fileSeconds(false), 1e-9);
        self::assertSame(4.0, $slowed->readingInDetail(true)->slowdown());
        self::assertSame(1.0, (new MediaInfoReadCosts(8))->withSlowdown(0.5)->slowdown(), 'A slowdown under 1 reads as none.');
    }

    /**
     * After a slow walk the reads are round trips over the share, which Fast does not save, so
     * the slowdown scales the Standard price: 47.4 ms for 8 reads at once, 189.6 ms for 2, and 4
     * times that, 758 ms, where Fast's ninth of it priced a read at 84 ms on the lab guest. A fast
     * disk keeps Fast's price.
     */
    public function testASlowdownPricesFastReadsFromTheirStandardCost(): void
    {
        $fast = new MediaInfoReadCosts(2, MediaInfoParseSpeed::Fast);

        self::assertEqualsWithDelta(0.0474 * 4 / 9, $fast->fileSeconds(false), 1e-9);
        self::assertEqualsWithDelta(0.0474 * 4 * 4, $fast->withSlowdown(4.0)->fileSeconds(false), 1e-9);
        self::assertEqualsWithDelta(0.0474 * 4 / 9, $fast->withSlowdown(4.0)->withSlowdown(1.0)->fileSeconds(false), 1e-9);
        self::assertEqualsWithDelta(4.0 * 9, $fast->slowdownScale(4.0, 303), 1e-9);
        $detailedUpTo100 = new MediaInfoReadCosts(2, MediaInfoParseSpeed::Fast, detailedUpTo: 100);
        self::assertEqualsWithDelta(4.0, $detailedUpTo100->slowdownScale(4.0, 50), 1e-9, 'Files read in detail are priced at Standard already.');
        self::assertEqualsWithDelta(4.0 * 9, $detailedUpTo100->slowdownScale(4.0, 303), 1e-9);
    }

    public function testTheReconcileFileCostsAverageNewAndKnownFiles(): void
    {
        $slice = new ScanWorkload(knownAudioFiles: 30, knownOtherFiles: 50, newAudioFiles: 10, newVideoFiles: 20, newOtherFiles: 5);

        [$audio, $other] = WalkStep::fileSeconds($slice);

        self::assertEqualsWithDelta((10 * 0.0173 + 30 * 0.000107) / 40, $audio, 1e-12);
        self::assertEqualsWithDelta((25 * 0.0356 + 50 * 0.000107) / 75, $other, 1e-12);
        self::assertEqualsWithDelta(WalkStep::workloadSeconds($slice), 40 * $audio + 75 * $other, 1e-9);
        self::assertSame([0.0, 0.0], WalkStep::fileSeconds(new ScanWorkload()));
    }

    public function testTheUnwalkedSlicesCountAsKnownFiles(): void
    {
        self::assertEqualsWithDelta(1_000 * 0.000107, WalkStep::workloadSeconds(new ScanWorkload(unwalkedFiles: 1_000)), 1e-9);
    }

    /**
     * A first scan: a provider owes every new title that is not music, a series at its series
     * cost, a media manager or server walks the new albums, and media info reads the new audio
     * and video.
     */
    public function testEachPhaseIsSizedByTheWorkItOwes(): void
    {
        $plan = ScanPlan::fromGates(ScanGates::scan(), ['lidarr', 'plex', 'themoviedb', 'thetvdb']);
        $workload = new ScanWorkload(
            newAudioFiles: 59_259,
            newVideoFiles: 74_732,
            newOtherFiles: 4_336,
            newMusicTitles: 4_590,
            newOtherTitles: 9_338,
            newSeriesTitles: 2_175,
        );

        $estimates = self::estimates($plan, $workload, new MediaInfoReadCosts(8));

        self::assertEqualsWithDelta(59_259 * 0.0173 + 79_068 * 0.0356, $estimates[ScanPhase::reconcile()->value], 1e-6);
        // Plex's lane runs its first pass over the new titles beside media info, at a quarter of its pace.
        self::assertEqualsWithDelta(59_259 * 0.0188 + 74_732 * 0.0474 + (20 + 13_928 * 0.03) * 0.75, $estimates[ScanPhase::mediaInfo()->value], 1e-6);
        self::assertEqualsWithDelta(4_590 * 0.072, $estimates[ScanPhases::of('lidarr')->value], 1e-6);
        self::assertEqualsWithDelta(2_175 * 0.174 + 7_163 * 0.045 + 3.5, $estimates[ScanPhases::of('themoviedb')->value], 1e-6);
        self::assertEqualsWithDelta(2_175 * 0.123 + 7_163 * 0.063 + 3.5, $estimates[ScanPhases::of('thetvdb')->value], 1e-6);
        // Plex's stretch of the unlisted check opens with its reads.
        self::assertEqualsWithDelta(138_327 * 0.000056 + 1.23, $estimates[ScanPhase::unlisted()->value], 1e-9);
        self::assertEqualsWithDelta(13_928 * 0.00113, $estimates[ScanPhase::merge()->value], 1e-6);
        self::assertEqualsWithDelta(13_928 * 0.000018, $estimates[ScanPhase::companions()->value], 1e-9);
    }

    /**
     * Guest 949's scan found 46 new albums of 4 artists none had stored, and its Lidarr read
     * them in 0.45 s, where Lidarr's constant priced the 46 albums at 3.31 s. The pace its first
     * scan measured, about 17 ms an artist, 8 ms an album, and 24 ms for the artist list, prices
     * the step at its own time, and a media manager with no pace keeps its constant.
     */
    public function testANewAlbumIsPricedAtItsConnectionsOwnPace(): void
    {
        $plan = ScanPlan::fromGates(ScanGates::scan(), ['lidarr', 'plex']);
        $workload = new ScanWorkload(knownAudioFiles: 1_315, newAudioFiles: 629, newOtherFiles: 46, newMusicTitles: 46, newMusicArtists: 4);
        $paces = [ScanPhases::of('lidarr')->value => new MediaManagerReadPace(16_636, 8_204, 24_256)];

        $paced = self::estimates($plan, $workload, new MediaInfoReadCosts(4), [], $paces);
        $constant = self::estimates($plan, $workload, new MediaInfoReadCosts(4));

        self::assertEqualsWithDelta(4 * 0.016636 + 46 * 0.008204 + 0.024256, $paced[ScanPhases::of('lidarr')->value], 1e-6);
        self::assertEqualsWithDelta(46 * 0.072, $constant[ScanPhases::of('lidarr')->value], 1e-6);
        self::assertEqualsWithDelta($constant[ScanPhases::of('plex')->value], $paced[ScanPhases::of('plex')->value], 1e-9, 'A media server keeps its held album cost.');
    }

    /** A pace that never read the artist list prices the list at the type's constant. */
    public function testANewAlbumsPaceWithNoListKeepsTheListsConstant(): void
    {
        $plan = ScanPlan::fromGates(ScanGates::scan(), ['lidarr']);
        $workload = new ScanWorkload(newAudioFiles: 13, newMusicTitles: 1, newMusicArtists: 1);
        $paces = [ScanPhases::of('lidarr')->value => new MediaManagerReadPace(20_000, 10_000, 0)];

        $estimates = self::estimates($plan, $workload, new MediaInfoReadCosts(4), [], $paces);

        self::assertEqualsWithDelta(0.02 + 0.01 + 1.45, $estimates[ScanPhases::of('lidarr')->value], 1e-6);
    }

    /**
     * Scan & Update reads every title in scope. A media manager reads the titles of its kind
     * the database holds and the walk found, the new music left for wave 2, and a media server
     * every file at its walk cost. A provider owes the new titles, as on a plain scan.
     */
    public function testAForcedPassIsSizedByEveryTitleInScope(): void
    {
        $plan = ScanPlan::fromGates(ScanGates::scanAndUpdate(), ['sonarr', 'radarr', 'lidarr', 'plex', 'jellyfin', 'themoviedb']);
        $workload = new ScanWorkload(knownAudioFiles: 40_000, knownOtherFiles: 60_000, newVideoFiles: 30, newOtherTitles: 4, newSeriesTitles: 3);
        $known = ['series' => 2_000, 'movie' => 7_000, 'music' => 4_500];
        $firstPasses = self::firstPasses($plan, $workload, $known);

        self::assertEqualsWithDelta(2_003 * 0.098, $firstPasses['sonarr'], 1e-9);
        self::assertEqualsWithDelta(7_001 * 0.064, $firstPasses['radarr'], 1e-9);
        self::assertEqualsWithDelta(4_500 * 0.146, $firstPasses['lidarr'], 1e-9);
        self::assertEqualsWithDelta(100_030 * 0.00194, $firstPasses['plex'], 1e-9);
        self::assertEqualsWithDelta(100_030 * 0.00534, $firstPasses['jellyfin'], 1e-9);
        self::assertArrayNotHasKey('themoviedb', $firstPasses, 'A provider runs after the group.');

        $estimates = self::estimates($plan, $workload, new MediaInfoReadCosts(8), $known);
        self::assertEqualsWithDelta(3 * 0.174 + 1 * 0.045 + 3.5, $estimates[ScanPhases::of('themoviedb')->value], 1e-6);
        // Media info reads its 30 files beside the media servers' forced passes, which outlast it.
        self::assertEqualsWithDelta(30 * 0.0474 * 4, $estimates[ScanPhase::mediaInfo()->value], 1e-9);
        self::assertSame([], self::firstPasses(ScanPlan::fromGates(ScanGates::scan(), ['sonarr', 'plex']), $workload, $known), 'A plain scan forces nothing.');
    }

    /** After a purge the music is new, so a media server's forced first pass leaves every audio file for wave 2. */
    public function testAForcedServerPassLeavesNewMusicForWaveTwo(): void
    {
        $plan = ScanPlan::fromGates(ScanGates::deepScanAndUpdate(), ['plex', 'lidarr']);
        $workload = new ScanWorkload(newAudioFiles: 50_000, newVideoFiles: 60_000, newOtherFiles: 4_000, newMusicTitles: 4_400, newOtherTitles: 9_300);

        $firstPasses = self::firstPasses($plan, $workload, []);

        self::assertEqualsWithDelta(64_000 * 0.00194, $firstPasses['plex'], 1e-9);
        self::assertSame(0.0, $firstPasses['lidarr'], 'Every album is new and waits for wave 2.');
    }

    public function testOnlyACountedPhaseHasAUnitCost(): void
    {
        $reporter = self::reporter(ScanPlan::fromGates(ScanGates::scan(), ['lidarr', 'themoviedb']));

        self::assertNull($reporter->step(ScanPhase::reconcile())->unitSeconds());
        self::assertNull($reporter->step(ScanPhase::mediaInfo())->unitSeconds());
        self::assertNull($reporter->step(ScanPhases::of('lidarr'))->unitSeconds());
        self::assertEqualsWithDelta(0.045, $reporter->step(ScanPhases::of('themoviedb'))->unitSeconds(), 1e-12);
        self::assertEqualsWithDelta(0.00113, $reporter->step(ScanPhase::merge())->unitSeconds(), 1e-12);
    }

    /**
     * A provider counts every title it holds. On a repeat scan TheTVDB counted about 9,200 and
     * fetched a handful, so only the owed titles cost a fetch, a series at its series cost.
     */
    public function testAProviderFetchesOnlyTheTitlesItOwes(): void
    {
        $tvdb = MetadataProviderStep::in(self::reporter(ScanPlan::fromGates(ScanGates::scan(), ['thetvdb'])), ScanPhases::of('thetvdb'));
        self::assertNotNull($tvdb);

        self::assertEqualsWithDelta(20 * 0.063 + 9_193 * 0.00022 + 3.5, $tvdb->passSeconds(9_213, 20), 1e-9);
        self::assertEqualsWithDelta(9_304 * 0.063 + 3.5, $tvdb->passSeconds(9_304, 9_338), 1e-9, 'A first scan owes every title it counts.');
        self::assertEqualsWithDelta(2_000 * (0.25 * 0.123 + 0.75 * 0.063) + 3.5, $tvdb->passSeconds(2_000, 2_000, 0.25), 1e-9);
        self::assertSame(0.0, $tvdb->passSeconds(0, 20));
    }

    /**
     * The merge writes a title a source changed again with its files, which costs about five times a
     * title it leaves. Guest 941 merged 938 series whose provider data had all changed, 34,923
     * files, in about 5.5 s, and production merged titles few sources changed at 1.13 ms each.
     */
    public function testTheMergePricesAChangedTitleByItsFiles(): void
    {
        self::assertEqualsWithDelta(5.5, MergeStep::mergeSeconds(938, 938.0, 34_923 / 938), 0.1);
        self::assertEqualsWithDelta(78.5, MergeStep::mergeSeconds(69_499, 0.0, 1.0), 0.1);
        self::assertEqualsWithDelta(938 * 0.00113, MergeStep::mergeSeconds(938, 0.0, 37.2), 1e-9);
        self::assertSame(MergeStep::mergeSeconds(10, 10.0, 1.0), MergeStep::mergeSeconds(10, 25.0, 1.0), 'No more titles change than the merge takes.');
    }

    /**
     * The unlisted-file check opens what each media server read, and each provider opens with
     * reads that take seconds whatever they count. A large library's repeat scan of 2026-11-20 read
     * three media servers, spent 3.7 s on 213 unlisted files, and 7.0 s in two providers that
     * fetched 6 titles. Guest 949's check of a Music library with Lidarr alone took 5 ms.
     */
    public function testTheUnlistedCheckOpensEachMediaServerAndEachProviderOpensWithFixedReads(): void
    {
        $production = self::reporter(ScanPlan::fromGates(ScanGates::scan(), ['radarr', 'sonarr', 'lidarr', 'plex', 'jellyfin', 'emby', 'thetvdb']));
        $music = self::reporter(ScanPlan::fromGates(ScanGates::scan(), ['lidarr']));

        self::assertEqualsWithDelta(3.69, $production->step(ScanPhase::unlisted())->fixedSeconds(), 1e-12);
        self::assertSame(0.0, $music->step(ScanPhase::unlisted())->fixedSeconds());
        self::assertEqualsWithDelta(3.5, $production->step(ScanPhases::of('thetvdb'))->fixedSeconds(), 1e-12);
        self::assertSame(0.0, $production->step(ScanPhase::merge())->fixedSeconds());
        self::assertSame(0.0, $production->step(ScanPhase::mediaInfo())->fixedSeconds());
    }

    /**
     * The media servers' lanes run their first pass beside media info for a fixed time and a
     * cost per title: 9.7 s to 25.6 s for 70 titles on a large library's repeat scan, 23.4 min for
     * 46,547 on its first. Media info reads four times slower beside them.
     */
    public function testTheMediaServersLanesSlowMediaInfoForTheirFirstPass(): void
    {
        self::assertEqualsWithDelta(22.1, MediaServerStep::laneFirstPassSeconds(70), 1e-9);
        self::assertEqualsWithDelta(1_416.41, MediaServerStep::laneFirstPassSeconds(46_547), 1e-9);
        self::assertSame(4, MediaInfoStep::BESIDE_SERVER_LANES_SLOWDOWN);
        // A large library's repeat scan: 211 video files that cost 10.0 s, beside lanes for 22.1 s.
        self::assertEqualsWithDelta(22.1 + 10.0 - 22.1 / 4, MediaInfoStep::besideServerLanes(10.0, 22.1), 1e-9);
        self::assertEqualsWithDelta(20.0, MediaInfoStep::besideServerLanes(5.0, 22.1), 1e-9, 'Work that ends inside the window takes four times its cost.');
    }

    /** A plan with no media server reads media info at its files' costs. */
    public function testMediaInfoWithNoMediaServerIsNotSlowed(): void
    {
        $estimates = self::estimates(
            ScanPlan::fromGates(ScanGates::scan(), ['radarr']),
            new ScanWorkload(newVideoFiles: 1_000, newOtherTitles: 100),
            new MediaInfoReadCosts(8),
        );

        self::assertEqualsWithDelta(1_000 * 0.0474, $estimates[ScanPhase::mediaInfo()->value], 1e-9);
    }

    /**
     * Each step's estimate once the scan has sized the walk `$workload`, keyed by phase value.
     *
     * @param array<string, int> $knownTitles
     * @param array<string, MediaManagerReadPace> $paces
     * @return array<string, float>
     */
    private static function estimates(ScanPlan $plan, ScanWorkload $workload, MediaInfoReadCosts $costs, array $knownTitles = [], array $paces = []): array
    {
        $reporter = self::sized($plan, $workload, $costs, $knownTitles, $paces);
        $estimates = [];
        foreach ($plan->phases as $phase) {
            $estimates[$phase->value] = $reporter->step($phase)->estimate();
        }

        return $estimates;
    }

    /**
     * Each forced lane's first pass once the scan has sized the walk `$workload`, keyed by phase value.
     *
     * @param array<string, int> $knownTitles
     * @return array<string, float>
     */
    private static function firstPasses(ScanPlan $plan, ScanWorkload $workload, array $knownTitles): array
    {
        $reporter = self::sized($plan, $workload, new MediaInfoReadCosts(8), $knownTitles);
        $firstPasses = [];
        foreach ($plan->phases as $phase) {
            $seconds = $reporter->step($phase)->firstPassSeconds();
            if ($seconds !== null) {
                $firstPasses[$phase->value] = $seconds;
            }
        }

        return $firstPasses;
    }

    /**
     * @param array<string, int> $knownTitles
     * @param array<string, MediaManagerReadPace> $paces
     */
    private static function sized(ScanPlan $plan, ScanWorkload $workload, MediaInfoReadCosts $costs, array $knownTitles = [], array $paces = []): ScanProgressReporter
    {
        $reporter = self::reporter($plan, $costs);
        $reporter->expectTitles($knownTitles);
        ScanStepFeeds::readAt($reporter, $paces);
        $reporter->sizeWorkload($workload);

        return $reporter;
    }

    private static function reporter(ScanPlan $plan, MediaInfoReadCosts $costs = new MediaInfoReadCosts()): ScanProgressReporter
    {
        return new ScanProgressReporter(
            $plan,
            new NullScanProgressListener(),
            new SettableMonotonicClock(),
            self::createStub(LoggerInterface::class),
            new ScanStepCatalog($costs),
        );
    }
}
