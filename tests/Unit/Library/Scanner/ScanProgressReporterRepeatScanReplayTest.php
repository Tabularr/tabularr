<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner;

use App\Config\SettingsRegistry;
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
 * Replays a large library's plain scan, the one after its first, through the real reporter and
 * checks the bar against the elapsed time. Every count here and in the fixture is scaled by one
 * factor.
 *
 * The fixture holds each slice's walk: when it returned, its files and the files the database
 * already held in its scope. The rest is that scan's own step times. An earlier scan, stopped
 * after its first write, left one library unsettled, so each media server's wave-2 pass walked
 * that library whole: Plex in 174.5 s, Jellyfin in 348.2 s, and Emby in 176.6 s, 11 of
 * the scan's 14 minutes.
 */
final class ScanProgressReporterRepeatScanReplayTest extends TestCase
{
    private const string TIMELINE = __DIR__ . '/../../../Fixtures/ScanTimeline/production-repeat-scan.csv';

    private const array TYPES = ['radarr', 'sonarr', 'lidarr', 'plex', 'jellyfin', 'emby', 'themoviedb', 'thetvdb'];


    private const float RECONCILE_SECONDS = 74.17;

    private const float GROUP_STARTS_AT = 79.66;

    private const int MEDIA_INFO_FILES = 40;

    /** The title paths in the lanes' scope. */
    private const int LANE_TITLES = 20;

    private const float MEDIA_INFO_SECONDS = 10.93;

    /** The seconds into the group at which each lane's first pass ended. */
    private const array FIRST_PASS_ENDS = ['lidarr' => 0.15, 'sonarr' => 3.9, 'plex' => 4.1, 'radarr' => 5.2, 'emby' => 6.5, 'jellyfin' => 11.5];

    /** Each media server's wave-2 walk of the unsettled library: seconds, files walked, files priced and libraries. */
    private const array FILL_WALKS = [
        'plex'     => [174.5, 87_339, 87_321, 3],
        'jellyfin' => [348.2, 63_210, 63_278, 1],
        'emby'     => [176.6, 63_208, 63_273, 1],
    ];

    private SettableMonotonicClock $clock;

    private RecordingScanProgressListener $listener;

    private ScanProgressReporter $reporter;

    /** @var list<array{float, int}> elapsed seconds and the bar at that moment */
    private array $samples = [];

    public function testTheBarFollowsTheElapsedTimeOfARepeatScanThatReadsAnUnsettledLibrary(): void
    {
        $total = $this->replay(withFill: true);

        [$lead, $lag] = $this->worst($total);
        self::assertLessThanOrEqual(3.0, $lead, sprintf('The bar ran %.1f points ahead of the elapsed time.', $lead));
        self::assertLessThanOrEqual(3.0, $lag, sprintf('The bar ran %.1f points behind the elapsed time.', $lag));
        self::assertSame(100, $this->listener->last()[1]);
    }

    /**
     * Without the unsettled library's walks the bar spent the scan before its media servers
     * started, which is how a large library's bar sat at 99% for 12 of its 14 minutes.
     */
    public function testWithoutTheFillTheBarRunsFarAheadOfTheMediaServerWalks(): void
    {
        $total = $this->replay(withFill: false);

        [$lead] = $this->worst($total);
        self::assertGreaterThan(50.0, $lead);
    }

    private function replay(bool $withFill): float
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
        if ($withFill) {
            ScanStepFeeds::owe($reporter, self::fillSeconds());
        }
        $this->replayReconcile($startedAt);
        $reporter->endPhase();
        $this->step(ScanPhase::companions(), 0.001, 20, $startedAt);
        $this->moveTo($startedAt + self::GROUP_STARTS_AT, $startedAt);

        $this->replayGroup($startedAt);

        $this->step(ScanPhase::unlisted(), 1.97, 20, $startedAt);
        // The providers run in the plan's order, TheTVDB first, and pass by the titles they hold.
        $steps = ['themoviedb' => [10.07, 44_673], 'thetvdb' => [3.06, 44_681]];
        foreach (ScanPhase::metadataProviders() as $provider) {
            if ($reporter->plan()->includes($provider)) {
                $this->step($provider, $steps[$provider->value][0], $steps[$provider->value][1], $startedAt);
            }
        }
        $this->step(ScanPhase::merge(), 4.22, 26_512, $startedAt);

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
                newOtherTitles: max(0, $files - $known),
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

    private function replayGroup(float $startedAt): void
    {
        $reporter = $this->reporter;
        $groupStart = $this->clock->now;
        $reporter->beginConcurrentGroup($reporter->plan()->enrichmentPhases(), ScanPhase::mediaInfo(), 'starting');
        MediaInfoStep::in($reporter)?->sizeServerLanes(self::LANE_TITLES);
        MediaInfoStep::in($reporter)?->size(0, self::MEDIA_INFO_FILES);

        // Wave 1: media info reads its files evenly while each lane's first pass ends at its time.
        $ends = self::FIRST_PASS_ENDS;
        asort($ends);
        $read = 0;
        for ($tick = 1; $tick <= 120; $tick++) {
            $at = $tick * 0.1;
            $this->moveTo($groupStart + $at, $startedAt);
            $due = min(self::MEDIA_INFO_FILES, (int) floor(self::MEDIA_INFO_FILES * $at / self::MEDIA_INFO_SECONDS));
            for (; $read < $due; $read++) {
                $reporter->countFile(false);
            }
            if ($read < self::MEDIA_INFO_FILES || $at <= self::MEDIA_INFO_SECONDS + 0.1) {
                $reporter->advance($read, self::MEDIA_INFO_FILES);
            }
            if ($at > self::MEDIA_INFO_SECONDS && $at <= self::MEDIA_INFO_SECONDS + 0.1) {
                $reporter->endLane(ScanPhase::mediaInfo());
            }
            foreach ($ends as $type => $endsAt) {
                if ($endsAt <= $at && $endsAt > $at - 0.1) {
                    $reporter->advanceLane(ScanPhases::of($type), 1, 1);
                    $reporter->endLane(ScanPhases::of($type));
                }
            }
        }

        // Wave 2: the media managers' owed reads end 25.8 s into the group, and then each media
        // server walks the unsettled library.
        foreach (['radarr' => 13.0, 'sonarr' => 14.0, 'lidarr' => 25.8] as $type => $endsAt) {
            $reporter->setParentLane(ScanPhases::of($type), 'titles not yet answered');
            $this->moveTo($groupStart + $endsAt, $startedAt);
            $reporter->endLane(ScanPhases::of($type));
        }
        foreach (self::FILL_WALKS as $type => [$seconds, $files]) {
            $server = ScanPhases::of($type);
            $reporter->setParentLane($server, 'titles read during the scan');
            $this->walk($seconds, $startedAt, static fn(float $share) => $reporter->advance((int) round($share * $files), $files), 5.0);
            $reporter->endLane($server);
        }
        $reporter->endConcurrentGroup();
    }

    /**
     * What {@see \App\MediaServer\Sync\MediaServerFillEstimate} prices for the unsettled
     * library: each server walks its files at its walk cost and asks once per library.
     *
     * @return array<string, float>
     */
    private static function fillSeconds(): array
    {
        $costs = [
            'plex'     => [SettingsRegistry::PLEX_SCAN_WALK_FILE_COST_MICROSECONDS, SettingsRegistry::PLEX_TARGETED_ITEM_COST_MICROSECONDS],
            'jellyfin' => [SettingsRegistry::JELLYFIN_SCAN_WALK_FILE_COST_MICROSECONDS, SettingsRegistry::JELLYFIN_TARGETED_ITEM_COST_MICROSECONDS],
            'emby'     => [SettingsRegistry::EMBY_SCAN_WALK_FILE_COST_MICROSECONDS, SettingsRegistry::EMBY_TARGETED_ITEM_COST_MICROSECONDS],
        ];
        $seconds = [];
        foreach (self::FILL_WALKS as $type => [, , $files, $libraries]) {
            $seconds[$type] = ($files * $costs[$type][0] + $libraries * $costs[$type][1]) / 1_000_000;
        }

        return $seconds;
    }

    /** A sequential step that counts `$units` evenly over `$seconds`. */
    private function step(ScanPhase $phase, float $seconds, int $units, float $startedAt): void
    {
        $reporter = $this->reporter;
        $reporter->beginPhase($phase);
        $this->walk($seconds, $startedAt, static fn(float $share) => $reporter->advance((int) round($share * $units), $units), 1.0);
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
