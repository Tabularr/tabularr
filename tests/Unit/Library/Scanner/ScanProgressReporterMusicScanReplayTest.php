<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner;

use App\Core\Logging\LoggerInterface;
use App\Library\Scanner\Progress\MediaInfoReadCosts;
use App\Library\Scanner\Progress\MediaInfoStep;
use App\Library\Scanner\Progress\ScanStepCatalog;
use App\Library\Scanner\ScanProgressReporter;
use App\Library\ValueObjects\ScanGates;
use App\Library\ValueObjects\ScanPhase;
use App\Library\ValueObjects\ScanPlan;
use App\Library\ValueObjects\ScanWorkload;
use App\MediaManager\MediaManagerReadPace;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\RecordingScanProgressListener;
use Tests\Support\Scanner\ScanPhases;
use Tests\Support\Scanner\ScanStepFeeds;

/**
 * Replays guest 949's scan of a Music library with Lidarr and no media server through the real
 * reporter, from the scan's own debug lines of 2026-12-05 (verify/scan-and-update-speed-2026-12-05,
 * runs/lidarr-949/lidarr-after2-2.txt): a walk of 1,990 files that found 629 new tracks and 46
 * new cover images in 46 albums of 4 artists, media info over the new tracks with two reads at
 * once, Lidarr's read of the new albums at its own pace, and the unlisted check, which took 5 ms.
 * Priced at one fixed 3.7 s, that check held the bar 45 points behind the time once media info ended.
 * The walk and media info of so small a library are priced at a large library's costs a file, which
 * this replay does not judge, so it reads the bar from the moment Lidarr is done.
 */
final class ScanProgressReporterMusicScanReplayTest extends TestCase
{
    private SettableMonotonicClock $clock;

    private RecordingScanProgressListener $listener;

    private ScanProgressReporter $reporter;

    public function testTheUnlistedCheckOfAScanWithNoMediaServerHoldsTheBarForNoTime(): void
    {
        $this->clock = new SettableMonotonicClock();
        $this->listener = new RecordingScanProgressListener();
        $this->reporter = new ScanProgressReporter(
            ScanPlan::fromGates(ScanGates::scan(), ['lidarr']),
            $this->listener,
            $this->clock,
            self::createStub(LoggerInterface::class),
            new ScanStepCatalog(new MediaInfoReadCosts(2)),
        );
        $reporter = $this->reporter;
        $lidarr = ScanPhases::of('lidarr');
        self::assertSame(6, $reporter->plan()->phaseCount());

        // The pace guest 949's first scan measured: 15.0 ms an artist, 8.2 ms an album, 34.0 ms the list.
        ScanStepFeeds::readAt($reporter, [$lidarr->value => new MediaManagerReadPace(15_000, 8_200, 34_000)]);
        $reporter->beginPhase(ScanPhase::reconcile(), 0, 'building file list…');
        $reporter->sizeWorkload(new ScanWorkload(knownAudioFiles: 1_315, newAudioFiles: 629, newOtherFiles: 46, newMusicTitles: 46, newMusicArtists: 4));
        // The walk counts each file it compares, the tracks as audio and the cover images as other.
        $walked = 0;
        $this->walk(1.776, static function (float $share) use ($reporter, &$walked): void {
            for ($target = (int) round($share * 1_990); $walked < $target; $walked++) {
                $reporter->countFile($walked % 43 !== 0);
            }
            $reporter->advance($walked, 1_990);
        });
        $reporter->endPhase();
        $this->step(ScanPhase::companions(), 0.001, 46);

        $reporter->beginPhase(ScanPhase::mediaInfo());
        MediaInfoStep::in($reporter)?->size(629, 0);
        $read = 0;
        $this->walk(3.766, static function (float $share) use ($reporter, &$read): void {
            for ($target = (int) round($share * 629); $read < $target; $read++) {
                $reporter->countFile(true);
            }
            $reporter->advance($read, 629);
        });
        $reporter->endPhase();
        $this->step($lidarr, 0.47, 46);
        $before = $this->listener->last()[1];
        $this->step(ScanPhase::unlisted(), 0.005, 675);
        $after = $this->listener->last()[1];
        $this->step(ScanPhase::merge(), 0.02, 46);

        // The unlisted check and the merge are 0.4% of the scan, so the bar stands near its end
        // once Lidarr is done and the check moves it by little.
        self::assertGreaterThanOrEqual(85, $before, sprintf('The bar read %d%% when the unlisted check began.', $before));
        self::assertLessThanOrEqual(5, $after - $before, sprintf('The unlisted check moved the bar from %d%% to %d%%.', $before, $after));
        self::assertSame(100, $this->listener->last()[1]);
    }

    /** A sequential step that counts `$units` evenly over `$seconds`. */
    private function step(ScanPhase $phase, float $seconds, int $units): void
    {
        $reporter = $this->reporter;
        $reporter->beginPhase($phase);
        $this->walk($seconds, static fn(float $share) => $reporter->advance((int) round($share * $units), $units));
        $reporter->endPhase();
    }

    /** Moves the clock over `$seconds` in 20 even steps, reporting each step's share. */
    private function walk(float $seconds, \Closure $report): void
    {
        $start = $this->clock->now;
        for ($step = 1; $step <= 20; $step++) {
            $this->clock->now = $start + $seconds * $step / 20;
            $report($step / 20);
        }
    }
}
