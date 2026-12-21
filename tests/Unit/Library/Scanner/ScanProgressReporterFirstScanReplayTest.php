<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner;

use App\Config\SettingsRegistry;
use App\Core\Logging\LoggerInterface;
use App\Library\Scanner\Progress\MediaInfoReadCosts;
use App\Library\Scanner\Progress\MediaInfoStep;
use App\Library\Scanner\Progress\MetadataProviderStep;
use App\Library\Scanner\Progress\ScanStepCatalog;
use App\Library\Scanner\ScanProgressReporter;
use App\Library\ValueObjects\ScanGates;
use App\Library\ValueObjects\ScanPhase;
use App\Library\ValueObjects\ScanPlan;
use App\Library\ValueObjects\ScanWorkload;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\RecordingScanProgressListener;
use Tests\Support\Scanner\ScanPhases;

/**
 * Replays a large library's first scan through the real reporter and checks the bar against the
 * elapsed time, minute by minute.
 *
 * The fixture holds the files reconcile and media info finished in each minute, read from the
 * database after the scan, and the rest is that scan's own step times. Every count here and in
 * the fixture is scaled by one factor, which leaves each step's share as it was. The lanes'
 * first passes end within 58 minutes of media info's start. Wave 2 takes Radarr and Sonarr
 * 5 s, Lidarr 32.9 min, Plex 4.7 min, Jellyfin 32.3 min and Emby 41.7 min. TheTVDB and TMDB
 * take 59 min 47 s and 58 min 24 s over every movie and series, and the merge 78 s over every title.
 */
final class ScanProgressReporterFirstScanReplayTest extends TestCase
{
    private const string TIMELINE = __DIR__ . '/../../../Fixtures/ScanTimeline/production-first-scan.csv';

    private const array SERVARR_AND_SERVERS = ['radarr', 'sonarr', 'lidarr', 'plex', 'jellyfin', 'emby'];

    private const int RECONCILE_SECONDS = 19_032;

    private const int MEDIA_INFO_SECONDS = 23_073;

    private const int MUSIC_TITLES = 22_262;

    private const int OTHER_TITLES = 45_152;

    /** The series among the titles that are not music, which a provider fetches at a series' cost. */
    private const float SERIES_SHARE = 10_873 / 46_605;

    private const int HELD_ALBUMS = 22_166;

    private const int MEDIA_INFO_AUDIO = 287_409;

    private const int MEDIA_INFO_VIDEO = 361_808;

    /** The minute of media info in which each lane's first pass ended. */
    private const array FIRST_PASS_MINUTES = ['emby' => 11, 'sonarr' => 23, 'plex' => 23, 'jellyfin' => 23, 'lidarr' => 28, 'radarr' => 57];

    private SettableMonotonicClock $clock;

    private RecordingScanProgressListener $listener;

    private ScanProgressReporter $reporter;

    private float $startedAt;

    /** @var list<array{float, int}> elapsed seconds and the bar at that moment */
    private array $samples = [];

    public function testTheBarFollowsTheElapsedTimeWithoutTheMetadataProviders(): void
    {
        $total = $this->replay(withProviders: false);

        [$lead, $lag] = $this->worst($total);
        self::assertLessThanOrEqual(3.0, $lead, sprintf('The bar ran %.1f points ahead of the elapsed time.', $lead));
        self::assertLessThanOrEqual(3.0, $lag, sprintf('The bar ran %.1f points behind the elapsed time.', $lag));
        self::assertSame(100, $this->listener->last()[1]);
    }

    public function testTheBarFollowsTheElapsedTimeWithTheMetadataProviders(): void
    {
        $total = $this->replay(withProviders: true);

        [$lead, $lag] = $this->worst($total);
        self::assertLessThanOrEqual(3.0, $lead, sprintf('The bar ran %.1f points ahead of the elapsed time.', $lead));
        self::assertLessThanOrEqual(3.0, $lag, sprintf('The bar ran %.1f points behind the elapsed time.', $lag));
        self::assertSame(100, $this->listener->last()[1]);
    }

    /**
     * The same scan with each provider as a lane beside media info. Each lane fetches the series
     * once Sonarr and the media servers have answered, in minute 23, and the movies once Radarr has,
     * in minute 57, at the pace the providers fetched at after the scan. Its stage after the
     * unlisted check is the last round, a minute each. Counted as stages still to come, the
     * providers held the bar 12.1 points behind the elapsed time. In the scan's last minutes the
     * steps still to come hold a point each, {@see ScanPlan::timeShareCeiling()}, so the bar may
     * trail by two of those points too, 4.6 points in all here.
     */
    public function testTheBarFollowsTheElapsedTimeWithTheProvidersAsLanes(): void
    {
        $total = $this->replay(withProviders: true, lanes: true);

        [$lead, $lag] = $this->worst($total);
        self::assertLessThanOrEqual(3.0, $lead, sprintf('The bar ran %.1f points ahead of the elapsed time.', $lead));
        self::assertLessThanOrEqual(3.0 + 2 * SettingsRegistry::SCAN_STEP_RESERVE_PERCENT, $lag, sprintf('The bar ran %.1f points behind the elapsed time.', $lag));
        self::assertSame(100, $this->listener->last()[1]);
    }

    /**
     * The lab's first scan: 5,171 files reconciled in 95 s, then media info on 2 workers. The
     * old weights gave reconcile 36 of 100 and read 54% at 1 min 33 s.
     */
    public function testTheLabsFirstScanReadsItsElapsedTimeAtAMinuteAndAHalf(): void
    {
        $this->start(self::SERVARR_AND_SERVERS, 2);
        $reporter = $this->reporter;
        $reporter->beginPhase(ScanPhase::reconcile(), 0, 'building file list…');
        $this->clock->advance(2.0);
        $reporter->sizeWorkload(new ScanWorkload(newAudioFiles: 1_800, newVideoFiles: 3_146, newOtherFiles: 225, newMusicTitles: 141, newOtherTitles: 1_144));
        foreach ([1_800 => true, 3_371 => false] as $files => $audio) {
            for ($file = 0; $file < $files; $file++) {
                $reporter->countFile($audio);
            }
        }
        $this->clock->advance(91.0);
        $reporter->advance(5_171, 5_171);

        self::assertLessThan(15, $this->listener->last()[1], 'Reconcile is a few percent of the lab\'s scan, which media info on 2 workers dominates.');
    }

    /**
     * With no media manager or media server, media info runs as its own step and earns each
     * file at its class's cost, the same as wave 1 does. The merge keeps its point until it
     * begins, so the bar may trail by that point at the end.
     */
    public function testASequentialMediaInfoStepSpendsTheSameEstimates(): void
    {
        $this->start([]);
        $reporter = $this->reporter;
        $reporter->beginPhase(ScanPhase::reconcile(), 0, 'building file list…');
        $reporter->sizeWorkload(new ScanWorkload(newAudioFiles: 400, newVideoFiles: 600, newMusicTitles: 40, newOtherTitles: 60));
        $this->readAtCost(400, 0.0173, 600, 0.0356);
        $reporter->endPhase();
        $this->step(ScanPhase::companions(), 0.0018, 100);
        $reporter->beginPhase(ScanPhase::mediaInfo());
        MediaInfoStep::in($reporter)?->size(400, 600);
        $this->readAtCost(400, 0.0188, 600, 0.0474);
        $reporter->endPhase();
        $this->step(ScanPhase::unlisted(), 0.056, 1_000);
        $this->step(ScanPhase::merge(), 0.113, 100);

        [$lead, $lag] = $this->worst($this->clock->now - $this->startedAt);
        self::assertLessThanOrEqual(1.5, $lead, 'Within the whole points the bar rounds to.');
        self::assertLessThanOrEqual(1.5 + SettingsRegistry::SCAN_STEP_RESERVE_PERCENT, $lag, 'Within the whole points the bar rounds to, and the merge\'s point.');
        self::assertSame(100, $this->listener->last()[1]);
    }

    /**
     * A step that runs far past its estimate, as the sixth purge's media server reads did at
     * step 8 of 13 while its bar read 99 percent for an hour, leaves each step after it one
     * point of the bar, and each of those steps moves the bar as it runs.
     */
    public function testAStepFarPastItsEstimateLeavesEachLaterStepItsOwnPoint(): void
    {
        $this->start(['themoviedb', 'thetvdb']);
        $reporter = $this->reporter;
        self::assertSame(['reconcile', 'companions', 'mediainfo', 'thetvdb', 'themoviedb', 'merge'], array_map(static fn(ScanPhase $phase): string => $phase->value, $reporter->plan()->phases));
        $reporter->beginPhase(ScanPhase::reconcile(), 0, 'building file list…');
        $reporter->sizeWorkload(new ScanWorkload(newAudioFiles: 400, newVideoFiles: 600, newMusicTitles: 40, newOtherTitles: 60));
        $this->readAtCost(400, 0.0173, 600, 0.0356);
        $reporter->endPhase();
        $this->step(ScanPhase::companions(), 0.0018, 100);
        $reporter->beginPhase(ScanPhase::mediaInfo());
        MediaInfoStep::in($reporter)?->size(400, 600);
        // Media info reads at twenty times its cost.
        $this->readAtCost(400, 0.376, 600, 0.948);

        self::assertSame(96, $this->listener->last()[1], 'TheTVDB, TMDB, and the merge keep a point each.');
        $reporter->endPhase();
        $this->step(ScanPhases::of('thetvdb'), 5.0, 100);
        self::assertSame(97, $this->listener->last()[1], 'TheTVDB spends its point as it runs.');
        $this->step(ScanPhases::of('themoviedb'), 5.0, 100);
        self::assertSame(98, $this->listener->last()[1]);
        $this->step(ScanPhase::merge(), 0.113, 100);
        self::assertSame(100, $this->listener->last()[1]);
    }

    /**
     * Wave 1 is sized by media info alone, so a lane whose first pass has counted nothing yet
     * does not hold the bar while media info reads.
     */
    public function testALaneStillOnItsFirstPassDoesNotHoldWaveOne(): void
    {
        $this->start(['radarr']);
        $reporter = $this->reporter;
        $reporter->beginPhase(ScanPhase::reconcile(), 0, 'building file list…');
        $reporter->sizeWorkload(new ScanWorkload(newVideoFiles: 1_000, newOtherTitles: 100));
        $this->readAtCost(0, 0.0, 1_000, 0.0356);
        $reporter->endPhase();
        $this->step(ScanPhase::companions(), 0.0018, 100);
        $radarr = ScanPhases::of('radarr');
        $reporter->beginConcurrentGroup($reporter->plan()->enrichmentPhases(), ScanPhase::mediaInfo(), 'starting');
        MediaInfoStep::in($reporter)?->size(0, 1_000);
        $reporter->advanceLane($radarr, 0, 100);
        $groupStart = $this->listener->last()[1];

        $this->readAtCost(0, 0.0, 500, 0.0474);

        // Media info is 55% of the scan, and half of it is 27 points of the bar.
        self::assertGreaterThanOrEqual($groupStart + 26, $this->listener->last()[1]);
        // The unlisted check of a plan with no media server opens nothing, so the scan is the walk and media info.
        [$lead, $lag] = $this->worst(1_000 * (0.0356 + 0.0474));
        self::assertLessThanOrEqual(1.5, $lead);
        self::assertLessThanOrEqual(1.5, $lag);
    }

    /** @param list<string> $types */
    private function start(array $types, int $mediaInfoWorkers = 8): void
    {
        $this->clock = new SettableMonotonicClock();
        $this->startedAt = $this->clock->now;
        $this->listener = new RecordingScanProgressListener();
        $this->samples = [];
        $this->reporter = new ScanProgressReporter(
            ScanPlan::fromGates(ScanGates::scan(), $types),
            $this->listener,
            $this->clock,
            self::createStub(LoggerInterface::class),
            new ScanStepCatalog(new MediaInfoReadCosts($mediaInfoWorkers)),
        );
    }

    /**
     * Replays the whole scan and returns its length in seconds. With `$lanes` each provider runs
     * as a lane beside media info and its stage is its last round.
     */
    private function replay(bool $withProviders, bool $lanes = false): float
    {
        $this->start([...self::SERVARR_AND_SERVERS, ...($withProviders ? ['themoviedb', 'thetvdb'] : [])]);
        $reporter = $this->reporter;
        if ($lanes) {
            // As the reporter's factory does for a scan whose enrichment runs in lanes.
            MetadataProviderStep::runAsLanes($reporter, [ScanPhases::of('thetvdb'), ScanPhases::of('themoviedb')]);
        }
        $timeline = self::timeline();

        // The walk returns after 17 s, and the comparison runs music first.
        $reporter->beginPhase(ScanPhase::reconcile(), 0, 'building file list…');
        $this->clock->advance(17.4);
        $reporter->sizeWorkload(new ScanWorkload(
            newAudioFiles: self::MEDIA_INFO_AUDIO,
            newVideoFiles: self::MEDIA_INFO_VIDEO,
            newOtherFiles: 21_033,
            newMusicTitles: self::MUSIC_TITLES,
            newOtherTitles: self::OTHER_TITLES,
            newSeriesTitles: (int) round(self::OTHER_TITLES * self::SERIES_SHARE),
        ));
        $walked = array_sum(array_map('array_sum', $timeline['reconcile']));
        $done = 0;
        $stepStart = $this->startedAt;
        foreach ($timeline['reconcile'] as $minute => [$audio, $other]) {
            $done += $this->countFiles($audio, $other);
            $reporter->advance($done, $walked);
            $this->moveTo($stepStart + min(($minute + 1) * 60, self::RECONCILE_SECONDS));
        }
        $reporter->endPhase();
        $this->step(ScanPhase::companions(), 1.3, self::MUSIC_TITLES + self::OTHER_TITLES);

        // The providers run in the plan's order, TheTVDB first.
        $seconds = ['themoviedb' => 3_503.7, 'thetvdb' => 3_587.2];
        $this->replayGroup($timeline['mediainfo'], $lanes ? $seconds : []);

        $this->step(ScanPhase::unlisted(), 39.0, $walked);
        foreach (ScanPhase::metadataProviders() as $provider) {
            if (!$reporter->plan()->includes($provider)) {
                continue;
            }
            if (!$lanes) {
                $this->step($provider, $seconds[$provider->value], self::OTHER_TITLES);
                continue;
            }
            // The last round: the lane has fetched every title, and reads each one's anchors again.
            $reporter->beginPhase($provider);
            $reporter->advance(self::OTHER_TITLES - 500, self::OTHER_TITLES);
            $this->walk(60.0, static fn(float $share) => $reporter->advance(self::OTHER_TITLES - 500 + (int) round($share * 500), self::OTHER_TITLES));
            $reporter->endPhase();
        }
        $this->step(ScanPhase::merge(), 78.3, self::MUSIC_TITLES + self::OTHER_TITLES);

        return $this->clock->now - $this->startedAt;
    }

    /**
     * @param array<int, array{int, int}> $mediaInfo
     * @param array<string, float> $providerLanes Each provider lane's fetching time, none without lanes.
     */
    private function replayGroup(array $mediaInfo, array $providerLanes = []): void
    {
        $reporter = $this->reporter;
        $plan = $reporter->plan();
        $lanes = array_map(ScanPhases::of(...), self::SERVARR_AND_SERVERS);
        $reporter->beginConcurrentGroup($plan->enrichmentPhases(), ScanPhase::mediaInfo(), 'starting');
        MetadataProviderStep::runAsLanes($reporter, array_map(ScanPhases::of(...), array_keys($providerLanes)));
        foreach ($lanes as $lane) {
            $reporter->holdLaneAt($lane, self::OTHER_TITLES / (self::OTHER_TITLES + self::HELD_ALBUMS), self::HELD_ALBUMS);
        }
        MediaInfoStep::in($reporter)?->sizeServerLanes(self::OTHER_TITLES);
        MediaInfoStep::in($reporter)?->size(self::MEDIA_INFO_AUDIO, self::MEDIA_INFO_VIDEO);

        // Wave 1: media info, with each lane's first pass ending in its own minute.
        $files = self::MEDIA_INFO_AUDIO + self::MEDIA_INFO_VIDEO;
        $read = 0;
        $groupStart = $this->clock->now;
        foreach ($mediaInfo as $minute => [$audio, $video]) {
            $read += $this->countFiles($audio, $video);
            $reporter->advance($read, $files);
            foreach (array_keys(self::FIRST_PASS_MINUTES, $minute, true) as $type) {
                $reporter->advanceLane(ScanPhases::of($type), 1, 1);
                $reporter->endLane(ScanPhases::of($type));
            }
            foreach ($providerLanes as $type => $seconds) {
                MetadataProviderStep::in($reporter, ScanPhases::of($type))?->advanceLane((int) round(self::providerLaneShare($minute, $seconds) * self::OTHER_TITLES), self::OTHER_TITLES);
            }
            $this->moveTo($groupStart + min(($minute + 1) * 60, self::MEDIA_INFO_SECONDS));
        }
        $reporter->endLane(ScanPhase::mediaInfo());

        // Wave 2, one lane at a time.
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

    /**
     * How much of its pass a provider lane has fetched by the end of a minute of media info: the
     * series from minute 23 and the movies from minute 57, each at the lane's pace.
     */
    private static function providerLaneShare(int $minute, float $seconds): float
    {
        $series = min(self::SERIES_SHARE, max(0.0, ($minute + 1 - self::FIRST_PASS_MINUTES['jellyfin']) * 60 / $seconds));
        $movies = min(1.0 - self::SERIES_SHARE, max(0.0, ($minute + 1 - self::FIRST_PASS_MINUTES['radarr']) * 60 / $seconds));

        return $series + $movies;
    }

    /** Reads the audio files and then the others at their costs, reporting every ten files. */
    private function readAtCost(int $audio, float $audioSeconds, int $other, float $otherSeconds): void
    {
        $total = $audio + $other;
        for ($done = 1; $done <= $total; $done++) {
            $isAudio = $done <= $audio;
            $this->reporter->countFile($isAudio);
            $this->clock->advance($isAudio ? $audioSeconds : $otherSeconds);
            if ($done % 10 === 0) {
                $this->reporter->advance($done, $total);
                $this->samples[] = [$this->clock->now - $this->startedAt, $this->listener->last()[1]];
            }
        }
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

    /** Moves the clock over `$seconds` a minute at a time, reporting each minute's share. */
    private function walk(float $seconds, \Closure $report): void
    {
        $start = $this->clock->now;
        for ($at = 60.0; $at < $seconds; $at += 60.0) {
            $this->moveTo($start + $at);
            $report($at / $seconds);
        }
        $this->moveTo($start + $seconds);
        $report(1.0);
    }

    private function countFiles(int $audio, int $other): int
    {
        for ($file = 0; $file < $audio; $file++) {
            $this->reporter->countFile(true);
        }
        for ($file = 0; $file < $other; $file++) {
            $this->reporter->countFile(false);
        }

        return $audio + $other;
    }

    private function moveTo(float $now): void
    {
        $this->clock->now = $now;
        $this->samples[] = [$now - $this->startedAt, $this->listener->last()[1]];
    }

    /**
     * The furthest the bar ran ahead of and behind the elapsed time, in points.
     *
     * @return array{float, float}
     */
    private function worst(float $total): array
    {
        $lead = 0.0;
        $lag = 0.0;
        foreach ($this->samples as [$elapsed, $percent]) {
            $gap = $percent - 100 * $elapsed / $total;
            $lead = max($lead, $gap);
            $lag = max($lag, -$gap);
        }

        return [$lead, $lag];
    }

    /** @return array{reconcile: array<int, array{int, int}>, mediainfo: array<int, array{int, int}>} */
    private static function timeline(): array
    {
        $timeline = ['reconcile' => [], 'mediainfo' => []];
        $lines = file(self::TIMELINE, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        self::assertIsArray($lines);
        foreach ($lines as $line) {
            if (str_starts_with($line, '#')) {
                continue;
            }
            [$step, $minute, $audio, $other] = explode(',', $line);
            self::assertContains($step, ['reconcile', 'mediainfo']);
            if ($step === 'reconcile') {
                $timeline['reconcile'][(int) $minute] = [(int) $audio, (int) $other];
            } else {
                $timeline['mediainfo'][(int) $minute] = [(int) $audio, (int) $other];
            }
        }

        return $timeline;
    }
}
