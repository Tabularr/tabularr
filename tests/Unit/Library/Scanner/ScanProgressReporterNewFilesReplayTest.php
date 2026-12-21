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
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\RecordingScanProgressListener;
use Tests\Support\Scanner\ScanPhases;
use Tests\Support\Scanner\ScanStepFeeds;

/**
 * Replays a large library's plain scan that found new files through the real reporter and checks
 * the bar against the elapsed time. Every library count here and in the fixture is scaled by one
 * factor.
 *
 * The scan took 180 s and found 202 new files and 10 changed. The fixture holds each slice's
 * walk. The rest is that scan's own step times: media info read 211 video files in 41.9 s beside
 * six lanes over 70 titles, Lidarr's owed read of 14 albums took 22.3 s of wave 2, and the
 * unlisted check and the two providers took 10.6 s over a few hundred titles. The bar read 93%
 * at 54% of the time.
 */
final class ScanProgressReporterNewFilesReplayTest extends TestCase
{
    private const string TIMELINE = __DIR__ . '/../../../Fixtures/ScanTimeline/production-repeat-scan-new-files.csv';

    private const array TYPES = ['radarr', 'sonarr', 'lidarr', 'plex', 'jellyfin', 'emby', 'themoviedb', 'thetvdb'];


    private const float RECONCILE_SECONDS = 97.79;

    private const float GROUP_STARTS_AT = 104.04;

    private const int LANE_TITLES = 70;

    private const int MEDIA_INFO_FILES = 211;

    private const float MEDIA_INFO_SECONDS = 41.86;

    /** The seconds into the group at which each lane's first pass ended. */
    private const array FIRST_PASS_ENDS = ['lidarr' => 2.73, 'radarr' => 4.40, 'sonarr' => 8.24, 'plex' => 9.72, 'emby' => 17.25, 'jellyfin' => 25.56];

    /** Each media manager's owed titles and when its wave-2 pass ended, in seconds into the group. */
    private const array OWED_READS = ['radarr' => [7, 42.01], 'sonarr' => [0, 42.01], 'lidarr' => [14, 64.27]];

    /**
     * What an owed read cost an album in the recorded scan, where today's cost differs. The
     * recorded scan's Lidarr owed read fetched the artist list, which today's read skips, so it
     * cost 1,593 ms an album where today's costs 139 ms, and the replay prices it at what the
     * recorded scan paid.
     */
    private const array RECORDED_OWED_READ_MICROSECONDS = ['lidarr' => 1_593_000];

    private const float GROUP_SECONDS = 64.31;

    private SettableMonotonicClock $clock;

    private RecordingScanProgressListener $listener;

    private ScanProgressReporter $reporter;

    /** @var list<array{float, int}> elapsed seconds and the bar at that moment */
    private array $samples = [];

    /**
     * The bar leads by at most 12 points, at the walk's end. The walk compared its known files
     * more slowly than their cost, the pace another plain scan measured, so it took 97.8 s for
     * about 80 s. The providers' estimate of 14.6 s for their 7.0 s, at a movie's cost,
     * covers less of that than 17.3 s did.
     */
    public function testTheBarFollowsTheElapsedTimeOfARepeatScanThatReadsNewFiles(): void
    {
        $total = $this->replay(priced: true);

        [$lead, $lag] = $this->worst($total);
        self::assertLessThanOrEqual(12.0, $lead, sprintf('The bar ran %.1f points ahead of the elapsed time.', $lead));
        self::assertLessThanOrEqual(5.0, $lag, sprintf('The bar ran %.1f points behind the elapsed time.', $lag));
        self::assertSame(100, $this->listener->last()[1]);
    }

    /**
     * Without Lidarr's owed reads and the lanes' slowdown inside wave 1 the bar reads 94% for
     * the last 20 s of the group.
     */
    public function testWithoutTheLanesAndTheOwedReadsTheBarRunsFarAhead(): void
    {
        $total = $this->replay(priced: false);

        [$lead] = $this->worst($total);
        self::assertGreaterThan(18.0, $lead);
    }

    private function replay(bool $priced): float
    {
        $this->clock = new SettableMonotonicClock();
        $startedAt = $this->clock->now;
        $this->listener = new RecordingScanProgressListener();
        $this->samples = [];
        $this->reporter = new ScanProgressReporter(
            ScanPlan::fromGates(ScanGates::scan(), self::TYPES),
            $this->listener,
            $this->clock,
            self::createStub(LoggerInterface::class),
            new ScanStepCatalog(new MediaInfoReadCosts(8)),
        );
        $reporter = $this->reporter;

        $reporter->beginPhase(ScanPhase::reconcile(), 0, 'building file list…');
        if ($priced) {
            ScanStepFeeds::owe($reporter, self::owedReadSeconds());
        }
        $this->replayReconcile($startedAt);
        $reporter->endPhase();
        $this->step(ScanPhase::companions(), 0.003, 70, $startedAt);
        $this->moveTo($startedAt + self::GROUP_STARTS_AT, $startedAt);

        $this->replayGroup($startedAt, $priced);

        $this->step(ScanPhase::unlisted(), 3.66, 213, $startedAt);
        // The providers run in the plan's order, TheTVDB first.
        $steps = ['themoviedb' => [2.69, 130], 'thetvdb' => [4.28, 108]];
        foreach (ScanPhase::metadataProviders() as $provider) {
            if ($reporter->plan()->includes($provider)) {
                $this->step($provider, $steps[$provider->value][0], $steps[$provider->value][1], $startedAt);
            }
        }
        $this->step(ScanPhase::merge(), 0.48, 95, $startedAt);

        return $this->clock->now - $startedAt;
    }

    /** Each slice is sized as its walk returns and compared evenly until the next one returns. */
    private function replayReconcile(float $startedAt): void
    {
        $slices = self::timeline();
        // The database held the files of every slice, the ones the walk found new included.
        $liveFiles = array_sum(array_column($slices, 1));
        $walked = 0;
        $compared = 0;
        foreach ($slices as $index => [$returnedAt, $files, $known]) {
            $this->moveTo($startedAt + $returnedAt, $startedAt);
            $walked += $files;
            $this->reporter->sizeWorkload(new ScanWorkload(
                knownOtherFiles: min($files, $known),
                newVideoFiles: max(0, $files - $known),
                newOtherTitles: $index === 0 ? self::LANE_TITLES : 0,
                unwalkedFiles: max(0, $liveFiles - $walked),
            ));
            $comparedBy = $slices[$index + 1][0] ?? self::RECONCILE_SECONDS;
            $counted = 0;
            $this->walk($comparedBy - $returnedAt, $startedAt, function (float $share) use ($files, $compared, $walked, &$counted): void {
                for ($target = (int) round($share * $files); $counted < $target; $counted++) {
                    $this->reporter->countFile(false);
                }
                $this->reporter->advance($compared + $counted, $walked);
            }, 1.0);
            $compared += $files;
        }
    }

    private function replayGroup(float $startedAt, bool $priced): void
    {
        $reporter = $this->reporter;
        $groupStart = $this->clock->now;
        $reporter->beginConcurrentGroup($reporter->plan()->enrichmentPhases(), ScanPhase::mediaInfo(), 'starting');
        if ($priced) {
            MediaInfoStep::in($reporter)?->sizeServerLanes(self::LANE_TITLES);
        }
        MediaInfoStep::in($reporter)?->size(0, self::MEDIA_INFO_FILES);

        // Wave 1: media info reads its files evenly while each lane's first pass ends at its time.
        $read = 0;
        $ticks = (int) ceil(self::MEDIA_INFO_SECONDS * 10);
        for ($tick = 1; $tick <= $ticks; $tick++) {
            $at = $tick * 0.1;
            $this->moveTo($groupStart + $at, $startedAt);
            $due = min(self::MEDIA_INFO_FILES, (int) floor(self::MEDIA_INFO_FILES * $at / self::MEDIA_INFO_SECONDS));
            for (; $read < $due; $read++) {
                $reporter->countFile(false);
            }
            $reporter->advance($read, self::MEDIA_INFO_FILES);
            foreach (self::FIRST_PASS_ENDS as $type => $endsAt) {
                if ($endsAt <= $at && $endsAt > $at - 0.1) {
                    $reporter->advanceLane(ScanPhases::of($type), 1, 1);
                    $reporter->endLane(ScanPhases::of($type));
                }
            }
        }
        $reporter->endLane(ScanPhase::mediaInfo());

        // Wave 2: each media manager's owed read pass, then the media servers have nothing left.
        foreach (self::OWED_READS as $type => [$owed, $endsAt]) {
            $reporter->setParentLane(ScanPhases::of($type), 'titles not yet answered');
            $start = $this->clock->now;
            $seconds = max(0.0, $groupStart + $endsAt - $start);
            $this->walk($seconds, $startedAt, static fn(float $share) => $owed > 0 ? $reporter->advance((int) round($share * $owed), $owed) : null, 0.5);
            $reporter->endLane(ScanPhases::of($type));
        }
        foreach (['plex', 'jellyfin', 'emby'] as $type) {
            $reporter->endLane(ScanPhases::of($type));
        }
        $this->moveTo($groupStart + self::GROUP_SECONDS, $startedAt);
        $reporter->endConcurrentGroup();
    }

    /**
     * What {@see \App\Library\Scanner\ScanWorkloadCounter::fillSeconds()} prices for the owed
     * reads, at each media manager's cost per title, or at the recorded scan's cost where today's
     * differs.
     *
     * @return array<string, float>
     */
    private static function owedReadSeconds(): array
    {
        $seconds = [];
        foreach (self::OWED_READS as $type => [$owed]) {
            if ($owed > 0) {
                $cost = self::RECORDED_OWED_READ_MICROSECONDS[$type] ?? ScanPhases::of($type)->scanWeights()->owedReadMicroseconds;
                $seconds[$type] = $owed * $cost / 1_000_000;
            }
        }

        return $seconds;
    }

    /** A sequential step that counts `$units` evenly over `$seconds`. */
    private function step(ScanPhase $phase, float $seconds, int $units, float $startedAt): void
    {
        $reporter = $this->reporter;
        $reporter->beginPhase($phase);
        $this->walk($seconds, $startedAt, static fn(float $share) => $reporter->advance((int) round($share * $units), $units), 0.5);
        $reporter->endPhase();
    }

    /** Moves the clock over `$seconds` an interval at a time, reporting each interval's share. */
    private function walk(float $seconds, float $startedAt, \Closure $report, float $interval): void
    {
        $start = $this->clock->now;
        for ($at = $interval; $at < $seconds; $at += $interval) {
            $this->moveTo($start + $at, $startedAt);
            $report($at / $seconds);
        }
        $this->moveTo($start + max(0.0, $seconds), $startedAt);
        $report(1.0);
    }

    private function moveTo(float $now, float $startedAt): void
    {
        $this->clock->now = max($this->clock->now, $now);
        $this->samples[] = [$this->clock->now - $startedAt, $this->listener->last()[1]];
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

    /** @return list<array{float, int, int}> each slice's return time, files and known files */
    private static function timeline(): array
    {
        $slices = [];
        $lines = file(self::TIMELINE, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        self::assertIsArray($lines);
        foreach ($lines as $line) {
            if (str_starts_with($line, '#')) {
                continue;
            }
            [, $seconds, $files, $known] = explode(',', $line);
            $slices[] = [(float) $seconds, (int) $files, (int) $known];
        }

        return $slices;
    }
}
