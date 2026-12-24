<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner;

use App\Core\Logging\LoggerInterface;
use App\Library\Scanner\Progress\MediaInfoReadCosts;
use App\Library\Scanner\Progress\MediaInfoStep;
use App\Library\Scanner\Progress\MergeStep;
use App\Library\Scanner\Progress\MetadataProviderStep;
use App\Library\Scanner\Progress\ScanStepCatalog;
use App\Library\Scanner\ScanProgressReporter;
use App\Library\ValueObjects\ScanGates;
use App\Library\ValueObjects\ScanPhase;
use App\Library\ValueObjects\ScanPlan;
use App\Library\ValueObjects\ScanWorkload;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\RecordingScanProgressListener;
use Tests\Support\Scanner\ScanPhases;

/**
 * Replays Scan & Update and a deep scan through the real reporter, whose media managers, media
 * servers, and metadata providers read every title in scope.
 *
 * The first replay is a large library's Scan & Update of its series library, from the scan's own job
 * row and log. The others are Scan & Update and a deep scan after a purge, which production has
 * not run: their walk and media info are a large library's first scan after its fourth purge, the
 * forced lanes read at the rates the Scan & Update measured, and wave 2, the providers, and the
 * merge take that first scan's times, because after a purge each owes every title. With the
 * weights, the walk of such a scan owned 2 points of the bar or fewer and held it near 1% for
 * five hours.
 */
final class ScanProgressReporterScanAndUpdateReplayTest extends TestCase
{
    private const string UPDATE = __DIR__ . '/../../../Fixtures/ScanTimeline/production-scan-and-update.csv';

    private const string PURGE = __DIR__ . '/../../../Fixtures/ScanTimeline/production-sliced-first-scan.csv';

    private const array SERVARR_AND_SERVERS = ['radarr', 'sonarr', 'lidarr', 'plex', 'jellyfin', 'emby'];

    private const array PROVIDERS = ['themoviedb', 'thetvdb'];

    /** The purge's titles, as its first scan found them. */
    private const float MUSIC_TITLES_PER_FILE = 22_262 / 287_409;

    private const float OTHER_TITLES_PER_FILE = 46_603 / 363_600;

    private const int OTHER_TITLES = 46_603;

    private const float SERIES_SHARE = 10_873 / 46_605;

    private const int HELD_ALBUMS = 22_166;

    /** The minute the purge's walk ended and the minute its media info read its first file. */
    private const float WALK_END_MINUTE = 314.8;

    private const float MEDIA_INFO_START_MINUTE = 316.0;

    /** Radarr's forced pass per movie, from a large library's Scan & Update split, which the series library did not run. */
    private const float RADARR_SECONDS_PER_MOVIE = 0.064;

    private SettableMonotonicClock $clock;

    private RecordingScanProgressListener $listener;

    private ScanProgressReporter $reporter;

    private float $startedAt;

    /** @var list<array{float, int}> elapsed seconds and the bar at that moment */
    private array $samples = [];

    private int $atWalkEnd = 0;

    /**
     * A large library's Scan & Update of its series library: a walk of known files, a few new ones,
     * and Sonarr and three media servers reading every title and file in scope for 4 minutes.
     * Its providers here fetch the walk's new series and pass every other title by, as a pass
     * that fetches only what is due does, and the bar keeps within 5 points of the time.
     */
    public function testAScanAndUpdateKeepsToItsElapsedTime(): void
    {
        $this->replayUpdate(everySeriesDue: false);

        [$lead, $lag] = $this->worst($this->clock->now - $this->startedAt);
        self::assertLessThanOrEqual(5.0, $lead, sprintf('The bar ran %.1f points ahead of the elapsed time.', $lead));
        self::assertLessThanOrEqual(5.0, $lag, sprintf('The bar ran %.1f points behind the elapsed time.', $lag));
        self::assertSame(100, $this->listener->last()[1]);
    }

    /**
     * The same scan's providers fetched every series for 11 minutes, because every row was due
     * that day. The scan counts each provider's due rows before its pass, so the bar keeps within
     * 5 points of the time and never rewinds. Sized by the walk's new titles, it ran 64.6 points
     * ahead and waited near its end while they ran.
     */
    public function testProvidersThatFindEveryTitleDueHoldTheBarWithoutRewinding(): void
    {
        $this->replayUpdate(everySeriesDue: true);

        [$lead, $lag] = $this->worst($this->clock->now - $this->startedAt);
        self::assertLessThanOrEqual(5.0, $lead, sprintf('The bar ran %.1f points ahead of the elapsed time.', $lead));
        self::assertLessThanOrEqual(5.0, $lag, sprintf('The bar ran %.1f points behind the elapsed time.', $lag));
        $shown = 0;
        foreach ($this->samples as [, $percent]) {
            self::assertGreaterThanOrEqual($shown, $percent, 'The bar never rewinds.');
            $shown = $percent;
        }
        self::assertSame(100, $this->listener->last()[1]);
    }

    private function replayUpdate(bool $everySeriesDue): void
    {
        $update = self::update();
        $this->start(ScanGates::scanAndUpdate(), ['sonarr', 'plex', 'jellyfin', 'emby', ...self::PROVIDERS]);
        $reporter = $this->reporter;
        self::assertSame(11, $reporter->plan()->phaseCount());

        $reporter->beginPhase(ScanPhase::reconcile(), 0, 'building file list…');
        $reporter->expectTitles(['series' => $update['scope']['series']]);
        $newTitles = $update['steps']['companions'][1];
        $reporter->sizeWorkload(new ScanWorkload(knownOtherFiles: $update['scope']['files'], newVideoFiles: $update['scope']['new'], newOtherTitles: $newTitles, newSeriesTitles: $newTitles));
        [$seconds, $files] = $update['steps']['reconcile'];
        $counted = 0;
        $this->walk($seconds, function (float $share) use ($files, &$counted): void {
            for ($target = (int) round($share * $files); $counted < $target; $counted++) {
                $this->reporter->countFile(false);
            }
            $this->reporter->advance($counted, $files);
        });
        $this->atWalkEnd = $this->listener->last()[1];
        $reporter->endPhase();
        $this->step(ScanPhase::companions(), ...$update['steps']['companions']);

        // The scan counts each provider's fetches as enrichment starts: the new series, or every
        // series on the day every row was due.
        $series = $update['scope']['series'];
        foreach (self::PROVIDERS as $provider) {
            $due = $everySeriesDue ? $series : $newTitles;
            MetadataProviderStep::in($reporter, ScanPhases::of($provider))?->expectFetches($series, $due, $due);
        }
        $reporter->beginConcurrentGroup($reporter->plan()->enrichmentPhases(), ScanPhase::mediaInfo(), 'starting');
        MediaInfoStep::in($reporter)?->sizeServerLanes($newTitles);
        [$mediaInfoSeconds, $mediaInfoFiles] = $update['steps']['mediainfo'];
        MediaInfoStep::in($reporter)?->size(0, $mediaInfoFiles);
        $this->replayLanes($update['lanes'], $mediaInfoSeconds, $mediaInfoFiles);
        $reporter->endConcurrentGroup();

        $this->step(ScanPhase::unlisted(), ...$update['steps']['unlisted']);
        // A pass that fetches only what is due opens with its fixed reads, fetches the new series,
        // and passes every other title by.
        $passedBy = $update['scope']['series'] - $newTitles;
        $due = ['thetvdb' => 3.5 + $newTitles * 0.123 + $passedBy * 0.00022, 'themoviedb' => 3.5 + $newTitles * 0.174 + $passedBy * 0.00022];
        foreach (ScanPhase::metadataProviders() as $provider) {
            if ($reporter->plan()->includes($provider)) {
                [$seconds, $titles] = $update['steps'][$provider->value];
                $this->step($provider, $everySeriesDue ? $seconds : $due[$provider->value], $titles);
            }
        }
        $this->step(ScanPhase::merge(), ...$update['steps']['merge']);
    }

    /**
     * After a purge a forced scan walks every file again, five hours here, and media info reads
     * them all for six more. With the media servers' count the bar keeps within 5 points of the
     * time throughout. Without it the slices left are sized by the walk's own rate, as a plain
     * scan's are, and the bar leads by up to 7 points before the music slice.
     */
    #[DataProvider('forcedScans')]
    public function testAForcedScanAfterAPurgeKeepsToItsElapsedTime(ScanGates $gates, bool $counted): void
    {
        $this->replayPurge($gates, $counted);

        self::assertGreaterThanOrEqual(25, $this->atWalkEnd, 'The walk is about a third of the scan.');
        self::assertLessThanOrEqual(45, $this->atWalkEnd, 'The walk is about a third of the scan.');
        [$lead, $lag] = $this->worst($this->clock->now - $this->startedAt);
        // With no count the walk's own rate sizes the slices left, which cannot foresee the music slice.
        self::assertLessThanOrEqual($counted ? 5.0 : 7.0, $lead, sprintf('The bar ran %.1f points ahead of the elapsed time.', $lead));
        self::assertLessThanOrEqual(5.0, $lag, sprintf('The bar ran %.1f points behind the elapsed time.', $lag));
        self::assertLessThanOrEqual($counted ? 3_600.0 : 4_500.0, $this->longestHold(), 'No percent holds for an hour while the scan works.');
        self::assertSame(100, $this->listener->last()[1]);
    }

    /** @return iterable<string, array{ScanGates, bool}> */
    public static function forcedScans(): iterable
    {
        yield 'Scan & Update, the media servers count the files' => [ScanGates::scanAndUpdate(), true];
        yield 'Scan & Update, no count' => [ScanGates::scanAndUpdate(), false];
        yield 'deep scan, the media servers count the files' => [ScanGates::deepScanAndUpdate(), true];
    }

    private function replayPurge(ScanGates $gates, bool $counted): void
    {
        $this->start($gates, [...self::SERVARR_AND_SERVERS, ...self::PROVIDERS]);
        $reporter = $this->reporter;
        self::assertSame(13, $reporter->plan()->phaseCount());
        $timeline = self::purge();
        $walked = array_sum(array_map(static fn(array $slice): int => array_sum($slice), $timeline['slice']));
        $media = array_sum(array_map(static fn(array $slice): int => $slice[0] + $slice[1], $timeline['slice']));
        $audio = array_sum(array_column($timeline['slice'], 0));

        $reporter->beginPhase(ScanPhase::reconcile(), 0, 'building file list…');
        // The purge left the database without a title.
        $reporter->expectTitles([]);
        if ($counted) {
            $reporter->expectWalk($media, $audio);
        }
        $this->replaySlicedWalk($timeline['slice'], $timeline['reconcile'], $counted ? $media : 0);
        $this->moveTo($this->startedAt + self::WALK_END_MINUTE * 60);
        $reporter->advance($walked, $walked, 'removing files that vanished from disk');
        $this->atWalkEnd = $this->listener->last()[1];
        $reporter->endPhase();
        $this->step(ScanPhase::companions(), 60.0, (int) round($walked * self::OTHER_TITLES_PER_FILE));

        $this->moveTo($this->startedAt + self::MEDIA_INFO_START_MINUTE * 60);
        $update = self::update();
        $series = (int) round(self::OTHER_TITLES * self::SERIES_SHARE);
        $videoFiles = $media - $audio + ($walked - $media);
        $lanes = [
            'sonarr' => [$series * $update['lanes']['sonarr'][0] / $update['lanes']['sonarr'][1], $series],
            'radarr' => [(self::OTHER_TITLES - $series) * self::RADARR_SECONDS_PER_MOVIE, self::OTHER_TITLES - $series],
            'lidarr' => [0.0, 0],
        ];
        foreach (['plex', 'jellyfin', 'emby'] as $server) {
            $lanes[$server] = [$videoFiles * $update['lanes'][$server][0] / $update['scope']['files'], 0];
        }
        $this->replayPurgeGroup($timeline['mediainfo'], $lanes);

        $this->step(ScanPhase::unlisted(), 39.0, $walked);
        $seconds = ['themoviedb' => 3_503.7, 'thetvdb' => 3_587.2];
        foreach (ScanPhase::metadataProviders() as $provider) {
            if ($reporter->plan()->includes($provider)) {
                $this->step($provider, $seconds[$provider->value], self::OTHER_TITLES);
            }
        }
        $this->step(ScanPhase::merge(), 78.3, self::OTHER_TITLES);
    }

    /**
     * A deep scan of a library nothing changed in, as the lab's guest ran it over the large copy's
     * movies and over its series on 2026-12-04: the walk finds nothing new, and the TMDB and
     * TheTVDB lanes ask about every title again side by side, one request a movie and three to
     * four a series at the limiter's 20 a second. The bar keeps within 10 points of the time.
     * Priced by the walk's new titles, of which there are none, the movies' bar read 48% when the
     * walk ended and crept to 98% while the lanes ran. Every count and time here is the guest's
     * divided by five.
     *
     * @param array<string, float> $laneSeconds Each provider lane's time, from the guest's run.
     */
    #[DataProvider('deepScansOfAnUnchangedLibrary')]
    public function testADeepScanOfAnUnchangedLibraryKeepsToItsElapsedTime(string $kind, int $files, int $titles, float $walkSeconds, array $laneSeconds, float $mergeSeconds): void
    {
        $this->start(ScanGates::deepScanAndUpdate(), self::PROVIDERS);
        $reporter = $this->reporter;
        $providers = array_map(static fn(string $type): ScanPhase => ScanPhases::of($type), self::PROVIDERS);
        MetadataProviderStep::runAsLanes($reporter, $providers);

        $reporter->beginPhase(ScanPhase::reconcile(), 0, 'building file list…');
        $reporter->expectTitles([$kind => $titles]);
        $reporter->sizeWorkload(new ScanWorkload(knownOtherFiles: $files));
        $this->walk($walkSeconds, static fn(float $share) => $reporter->advance((int) round($share * $files), $files));
        $this->atWalkEnd = $this->listener->last()[1];
        $reporter->endPhase();
        foreach ([ScanPhase::companions(), ScanPhase::nfo()] as $phase) {
            if ($reporter->plan()->includes($phase)) {
                $this->step($phase, 10.0, $titles);
            }
        }
        foreach ($providers as $provider) {
            MetadataProviderStep::in($reporter, $provider)?->expectFetches($titles, $titles, $kind === 'series' ? $titles : 0);
        }

        // The lanes start with the group, which has no file to read, and run on into their stages.
        $lanesStart = $this->clock->now;
        $reporter->beginConcurrentGroup($reporter->plan()->enrichmentPhases(), ScanPhase::mediaInfo(), 'starting');
        MediaInfoStep::in($reporter)?->size(0, 0);
        $this->moveTo($lanesStart + 1.0);
        $reporter->endConcurrentGroup();
        $lanesDone = static fn(ScanPhase $phase, float $now): int => (int) round(min(1.0, ($now - $lanesStart) / $laneSeconds[$phase->value]) * $titles);
        foreach ($reporter->plan()->phases as $stage) {
            if ($stage->metadataProviderType() === null) {
                continue;
            }
            $reporter->beginPhase($stage, 0, 'finishing the titles the sources answered last');
            $end = max($this->clock->now, $lanesStart + $laneSeconds[$stage->value]);
            while ($this->clock->now < $end) {
                $this->moveTo(min($end, $this->clock->now + 30.0));
                foreach ($providers as $provider) {
                    if ($provider === $stage) {
                        $reporter->advance($lanesDone($provider, $this->clock->now), $titles);
                    } else {
                        MetadataProviderStep::in($reporter, $provider)?->advanceLane($lanesDone($provider, $this->clock->now), $titles);
                    }
                }
            }
            $reporter->endPhase();
        }
        $this->step(ScanPhase::merge(), $mergeSeconds, $titles);

        [$lead, $lag] = $this->worst($this->clock->now - $this->startedAt);
        self::assertLessThanOrEqual(10.0, $lead, sprintf('The bar ran %.1f points ahead of the elapsed time, and read %d%% when the walk ended.', $lead, $this->atWalkEnd));
        self::assertLessThanOrEqual(10.0, $lag, sprintf('The bar ran %.1f points behind the elapsed time.', $lag));
        self::assertSame(100, $this->listener->last()[1]);
    }

    /**
     * Guest 941's Deep Scan & Update over two series folders on 2026-12-05, 938 series
     * and 34,923 files, from its log and its bar sampled every 10 s
     * (verify/scan-and-update-speed-2026-12-05, runs/deep/deep-after.*): a walk of 22.4 s, the NFO
     * files 2.5 s, the managers and servers about a second, the unlisted check 2.3 s, both provider
     * lanes 179.2 s, each correcting every series it checked, and a merge of 89.4 s, the 938 series
     * in about 5.5 s and then the repayment of the merges a connection turned on owed, about 69,500
     * titles, as many as guest 951 counted on the same copy. The bar keeps within 10 points of the
     * time. Priced by its own titles alone, the merge held the bar at 99% for its 89 s, 29 points
     * ahead of the time.
     */
    public function testADeepScanThatRepaysOwedMergesKeepsToItsElapsedTime(): void
    {
        $titles = 938;
        $owed = 69_529;
        $this->start(ScanGates::deepScanAndUpdate(), ['sonarr', 'plex', 'jellyfin', 'emby', ...self::PROVIDERS]);
        $reporter = $this->reporter;
        $providers = array_map(static fn(string $type): ScanPhase => ScanPhases::of($type), self::PROVIDERS);
        MetadataProviderStep::runAsLanes($reporter, $providers);

        $reporter->beginPhase(ScanPhase::reconcile(), 0, 'building file list…');
        $reporter->expectTitles(['series' => $titles]);
        $reporter->sizeWorkload(new ScanWorkload(knownOtherFiles: 34_923));
        $this->walk(22.4, static fn(float $share) => $reporter->advance((int) round($share * 34_923), 34_923));
        $reporter->endPhase();
        MergeStep::in($reporter)?->expectOwed($owed);
        foreach ([ScanPhase::companions(), ScanPhase::nfo()] as $phase) {
            if ($reporter->plan()->includes($phase)) {
                $this->step($phase, $phase === ScanPhase::nfo() ? 2.5 : 0.001, $titles);
            }
        }
        foreach ($providers as $provider) {
            MetadataProviderStep::in($reporter, $provider)?->expectFetches($titles, $titles, $titles);
        }

        $lanesStart = $this->clock->now;
        $reporter->beginConcurrentGroup($reporter->plan()->enrichmentPhases(), ScanPhase::mediaInfo(), 'starting');
        MediaInfoStep::in($reporter)?->size(0, 0);
        $this->moveTo($lanesStart + 1.0);
        $reporter->endConcurrentGroup();
        $this->step(ScanPhase::unlisted(), 2.3, 0);
        $lanesDone = static fn(float $now): int => (int) round(min(1.0, ($now - $lanesStart) / 179.2) * $titles);
        foreach ($reporter->plan()->phases as $stage) {
            if ($stage->metadataProviderType() === null) {
                continue;
            }
            $reporter->beginPhase($stage, 0, 'finishing the titles the sources answered last');
            while ($this->clock->now < $lanesStart + 179.2) {
                $this->moveTo(min($lanesStart + 179.2, $this->clock->now + 10.0));
                $done = $lanesDone($this->clock->now);
                foreach ($providers as $provider) {
                    if ($provider === $stage) {
                        $reporter->advance($done, $titles);
                    } else {
                        MetadataProviderStep::in($reporter, $provider)?->advanceLane($done, $titles);
                    }
                    // Each series a provider checked, it corrected.
                    MetadataProviderStep::in($reporter, $provider)?->countChanges($done, $done);
                }
            }
            $reporter->endPhase();
        }

        MergeStep::in($reporter)?->expectChanged($titles);
        MergeStep::in($reporter)?->expectOwed($owed);
        $reporter->beginPhase(ScanPhase::merge(), 0, 'finding the titles to merge');
        $this->walk(5.5, static fn(float $share) => $reporter->advance((int) round($share * $titles), $titles));
        $this->walk(83.9, static fn(float $share) => MergeStep::in($reporter)?->advanceOwed((int) round($share * $owed)));
        $reporter->endPhase();
        $this->samples[] = [$this->clock->now - $this->startedAt, $this->listener->last()[1]];

        [$lead, $lag] = $this->worst($this->clock->now - $this->startedAt);
        self::assertLessThanOrEqual(10.0, $lead, sprintf('The bar ran %.1f points ahead of the elapsed time.', $lead));
        self::assertLessThanOrEqual(10.0, $lag, sprintf('The bar ran %.1f points behind the elapsed time.', $lag));
        self::assertSame(100, $this->listener->last()[1]);
    }

    /**
     * A provider that changes the titles it checks makes the merge after it longer, because the
     * merge writes each changed title again, so a deep scan of 35,790 movies whose providers change
     * every one leaves more of the bar to its merge when the providers end than one whose providers
     * change none.
     */
    public function testWhatTheProvidersChangeLeavesMoreOfTheBarToTheMerge(): void
    {
        $atMerge = [];
        foreach ([0, 1] as $changedShare) {
            $this->start(ScanGates::deepScanAndUpdate(), self::PROVIDERS);
            $reporter = $this->reporter;
            $reporter->beginPhase(ScanPhase::reconcile(), 0, 'building file list…');
            $reporter->expectTitles(['movie' => 35_790]);
            $reporter->sizeWorkload(new ScanWorkload(knownOtherFiles: 71_705));
            $this->walk(10.0, static fn(float $share) => $reporter->advance((int) round($share * 71_705), 71_705));
            $reporter->endPhase();
            foreach ($reporter->plan()->phases as $phase) {
                if ($phase->metadataProviderType() === null) {
                    continue;
                }
                $reporter->beginPhase($phase);
                $this->walk(1_790.0, static function (float $share) use ($reporter, $phase, $changedShare): void {
                    $done = (int) round($share * 35_790);
                    $reporter->advance($done, 35_790);
                    MetadataProviderStep::in($reporter, $phase)?->countChanges($done * $changedShare, $done);
                });
                $reporter->endPhase();
            }
            $atMerge[$changedShare] = $this->listener->last()[1];
        }

        self::assertLessThanOrEqual($atMerge[0] - 3, $atMerge[1], sprintf('The bar read %d%% when the merge began after providers that changed every movie, against %d%% after providers that changed none.', $atMerge[1], $atMerge[0]));
    }

    /** @return iterable<string, array{string, int, int, float, array<string, float>, float}> */
    public static function deepScansOfAnUnchangedLibrary(): iterable
    {
        yield 'the movies, one request a title' => ['movie', 14_341, 7_158, 2.0, ['thetvdb' => 346.6, 'themoviedb' => 359.2], 11.6];
        yield 'the series, three to four requests a title' => ['series', 136_658, 2_152, 20.8, ['thetvdb' => 431.8, 'themoviedb' => 424.6], 3.8];
    }

    /** @param list<string> $types */
    private function start(ScanGates $gates, array $types): void
    {
        $this->clock = new SettableMonotonicClock();
        $this->startedAt = $this->clock->now;
        $this->listener = new RecordingScanProgressListener();
        $this->samples = [];
        $this->reporter = new ScanProgressReporter(
            ScanPlan::fromGates($gates, $types),
            $this->listener,
            $this->clock,
            self::createStub(LoggerInterface::class),
            new ScanStepCatalog(new MediaInfoReadCosts(8)),
        );
        self::assertTrue($this->reporter->plan()->spendsByTime);
    }

    /**
     * Media info reads its files, and each lane reads at an even pace and ends at its time.
     *
     * @param array<string, array{float, int}> $lanes
     */
    private function replayLanes(array $lanes, float $mediaInfoSeconds, int $mediaInfoFiles): void
    {
        $reporter = $this->reporter;
        $groupStart = $this->clock->now;
        $longest = max([0.0, ...array_column($lanes, 0)]);
        $read = 0;
        $open = $lanes;
        for ($at = 1.0; $at <= ceil($longest); $at += 1.0) {
            $this->moveTo($groupStart + min($at, $longest));
            $elapsed = $this->clock->now - $groupStart;
            if ($read < $mediaInfoFiles) {
                $target = min($mediaInfoFiles, (int) round($mediaInfoFiles * $elapsed / $mediaInfoSeconds));
                for (; $read < $target; $read++) {
                    $reporter->countFile(false);
                }
                $reporter->advance($read, $mediaInfoFiles);
                if ($read === $mediaInfoFiles) {
                    $reporter->endLane(ScanPhase::mediaInfo());
                }
            }
            foreach ($open as $type => [$seconds, $units]) {
                $lane = ScanPhases::of($type);
                if ($elapsed >= $seconds) {
                    $reporter->endLane($lane);
                    unset($open[$type]);
                    continue;
                }
                $reporter->advanceLane($lane, (int) floor(100 * $elapsed / $seconds), 100);
            }
        }
        foreach (array_keys($open) as $type) {
            $reporter->endLane(ScanPhases::of($type));
        }
    }

    /**
     * Compares the files minute by minute, sizing each slice as the walk reaches it.
     *
     * @param list<array{int, int, int}> $slices
     * @param array<int, array{int, int}> $minutes
     */
    private function replaySlicedWalk(array $slices, array $minutes, int $countedFiles): void
    {
        $reporter = $this->reporter;
        $sliceEnd = 0;
        $next = 0;
        $done = 0;
        $walked = 0;
        foreach ($minutes as $minute => [$audio, $other]) {
            foreach ([[$audio, true], [$other, false]] as [$files, $isAudio]) {
                for ($file = 0; $file < $files; $file++) {
                    if ($done === $sliceEnd && $next < count($slices)) {
                        [$sliceAudio, $sliceVideo, $sliceWithout] = $slices[$next];
                        $sliceEnd += $sliceAudio + $sliceVideo + $sliceWithout;
                        $walked = $sliceEnd;
                        $next++;
                        $left = count($slices) - $next;
                        $otherTitles = ($sliceVideo + $sliceWithout) * self::OTHER_TITLES_PER_FILE;
                        $reporter->sizeWorkload(new ScanWorkload(
                            newAudioFiles: $sliceAudio,
                            newVideoFiles: $sliceVideo,
                            newOtherFiles: $sliceWithout,
                            newMusicTitles: (int) round($sliceAudio * self::MUSIC_TITLES_PER_FILE),
                            newOtherTitles: (int) round($otherTitles),
                            newSeriesTitles: (int) round($otherTitles * self::SERIES_SHARE),
                        ), $left, $left);
                    }
                    $reporter->countFile($isAudio);
                    $done++;
                }
            }
            $reporter->advance($done, max($walked, $done, $next < count($slices) ? $countedFiles : 0));
            $this->moveTo($this->startedAt + min(($minute + 1) * 60, self::WALK_END_MINUTE * 60));
        }
    }

    /**
     * Media info reads the purge's files minute by minute while the forced lanes read every title
     * and file in scope, the new music held for wave 2, which takes the first scan's times.
     *
     * @param array<int, array{int, int}> $mediaInfo
     * @param array<string, array{float, int}> $lanes
     */
    private function replayPurgeGroup(array $mediaInfo, array $lanes): void
    {
        $reporter = $this->reporter;
        $reporter->beginConcurrentGroup($reporter->plan()->enrichmentPhases(), ScanPhase::mediaInfo(), 'starting');
        foreach (self::SERVARR_AND_SERVERS as $type) {
            $reporter->holdLaneAt(ScanPhases::of($type), self::OTHER_TITLES / (self::OTHER_TITLES + self::HELD_ALBUMS), self::HELD_ALBUMS);
        }
        MediaInfoStep::in($reporter)?->sizeServerLanes(self::OTHER_TITLES);
        $audio = array_sum(array_column($mediaInfo, 0));
        $other = array_sum(array_column($mediaInfo, 1));
        MediaInfoStep::in($reporter)?->size($audio, $other);

        $read = 0;
        $groupStart = $this->clock->now;
        $open = $lanes;
        foreach ($mediaInfo as $minute => [$audioFiles, $otherFiles]) {
            for ($file = 0; $file < $audioFiles; $file++) {
                $reporter->countFile(true);
            }
            for ($file = 0; $file < $otherFiles; $file++) {
                $reporter->countFile(false);
            }
            $read += $audioFiles + $otherFiles;
            $reporter->advance($read, $audio + $other);
            $elapsed = ($minute + 1) * 60;
            foreach ($open as $type => [$seconds]) {
                $lane = ScanPhases::of($type);
                if ($elapsed >= $seconds) {
                    $reporter->endLane($lane);
                    unset($open[$type]);
                    continue;
                }
                $reporter->advanceLane($lane, (int) floor(100 * $elapsed / $seconds), 100);
            }
            $this->moveTo($groupStart + $elapsed);
        }
        $reporter->endLane(ScanPhase::mediaInfo());
        foreach (array_keys($open) as $type) {
            $reporter->endLane(ScanPhases::of($type));
        }

        foreach (['radarr' => 2.9, 'sonarr' => 1.6] as $type => $seconds) {
            $reporter->setParentLane(ScanPhases::of($type), 'never matched titles');
            $this->clock->advance($seconds);
            $reporter->endLane(ScanPhases::of($type));
        }
        $lidarr = ScanPhases::of('lidarr');
        $reporter->setParentLane($lidarr, 'held albums and new titles', 2, walksHeldWork: true);
        $this->walk(1_973.4, static fn(float $share) => $reporter->advance((int) round($share * self::HELD_ALBUMS), self::HELD_ALBUMS));
        $reporter->setParentLane($lidarr, 'never matched titles');
        $reporter->endLane($lidarr);
        foreach (['plex' => 280.2, 'jellyfin' => 1_935.8, 'emby' => 2_499.7] as $type => $seconds) {
            $server = ScanPhases::of($type);
            $reporter->setParentLane($server, 'music', 1, walksHeldWork: true);
            $reporter->advance(0, 1, 'Music');
            $this->walk($seconds, static fn(float $share) => $reporter->note('Music', $share));
            $reporter->endLane($server);
        }
        $reporter->endConcurrentGroup();
    }

    /** A sequential step that counts `$units` evenly over `$seconds`. */
    private function step(ScanPhase $phase, float $seconds, int $units): void
    {
        $reporter = $this->reporter;
        $reporter->beginPhase($phase);
        $this->walk($seconds, static fn(float $share) => $reporter->advance((int) round($share * $units), $units));
        $reporter->endPhase();
        $this->samples[] = [$this->clock->now - $this->startedAt, $this->listener->last()[1]];
    }

    /** Moves the clock over `$seconds` in up to 60 even steps of at most a minute, reporting each step's share. */
    private function walk(float $seconds, \Closure $report): void
    {
        $start = $this->clock->now;
        $stride = min(60.0, max($seconds / 60, 0.001));
        for ($at = $stride; $at < $seconds; $at += $stride) {
            $this->moveTo($start + $at);
            $report($at / $seconds);
        }
        $this->moveTo($start + $seconds);
        $report(1.0);
    }

    private function moveTo(float $now): void
    {
        $this->clock->now = $now;
        $this->samples[] = [$now - $this->startedAt, $this->listener->last()[1]];
    }

    /**
     * The furthest the bar ran ahead of and behind the elapsed time, in points, over `$samples`
     * or every sample.
     *
     * @param list<array{float, int}>|null $samples
     * @return array{float, float}
     */
    private function worst(float $total, ?array $samples = null): array
    {
        $lead = 0.0;
        $lag = 0.0;
        foreach ($samples ?? $this->samples as [$elapsed, $percent]) {
            $gap = $percent - 100 * $elapsed / $total;
            $lead = max($lead, $gap);
            $lag = max($lag, -$gap);
        }

        return [$lead, $lag];
    }

    /** The longest time in seconds the bar showed one percent. */
    private function longestHold(): float
    {
        $longest = 0.0;
        $since = 0.0;
        $shown = -1;
        foreach ($this->samples as [$elapsed, $percent]) {
            if ($percent !== $shown) {
                $shown = $percent;
                $since = $elapsed;
            }
            $longest = max($longest, $elapsed - $since);
        }

        return $longest;
    }

    /**
     * The Scan & Update: its scope, each step's seconds and units, and each lane's seconds and units.
     *
     * @return array{scope: array<string, int>, lanes: array<string, array{float, int}>, steps: array<string, array{float, int}>}
     */
    private static function update(): array
    {
        $scope = [];
        $lanes = [];
        $steps = [];
        foreach (self::rows(self::UPDATE) as $fields) {
            [$kind, $name, $seconds, $units] = array_pad($fields, 4, '');
            if ($kind === 'scope') {
                $scope[$name] = (int) $units;
            } elseif ($kind === 'lane') {
                $lanes[$name] = [(float) $seconds, (int) $units];
            } else {
                $steps[$name] = [(float) $seconds, (int) $units];
            }
        }

        return ['scope' => $scope, 'lanes' => $lanes, 'steps' => $steps];
    }

    /** @return array{slice: list<array{int, int, int}>, reconcile: array<int, array{int, int}>, mediainfo: array<int, array{int, int}>} */
    private static function purge(): array
    {
        $timeline = ['slice' => [], 'reconcile' => [], 'mediainfo' => []];
        foreach (self::rows(self::PURGE) as $fields) {
            if ($fields[0] === 'slice') {
                $timeline['slice'][] = [(int) $fields[2], (int) $fields[3], (int) $fields[4]];
            } elseif ($fields[0] === 'reconcile') {
                $timeline['reconcile'][(int) $fields[1]] = [(int) $fields[2], (int) $fields[3]];
            } else {
                $timeline['mediainfo'][(int) $fields[1]] = [(int) $fields[2], (int) $fields[3]];
            }
        }

        return $timeline;
    }

    /** @return list<list<string>> */
    private static function rows(string $file): array
    {
        $lines = file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        self::assertIsArray($lines);

        return array_values(array_map(
            static fn(string $line): array => explode(',', $line),
            array_filter($lines, static fn(string $line): bool => !str_starts_with($line, '#')),
        ));
    }
}
