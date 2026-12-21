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
use App\MediaInfo\MediaInfoParseSpeed;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\RecordingScanProgressListener;

/**
 * A scan of new files on a slow share, where each MediaInfo read takes far longer than its cost
 * measured on a fast disk. On a lab guest at 2 Mbit/s a scan of 400 new files stood at 96% at 70%
 * of its 2,225 s and then at 96 to 98% while the reads took the rest. Once the reads have shown
 * their pace, the reads still to come are priced at it, so the bar follows the elapsed time.
 */
final class ScanProgressReporterSlowShareTest extends TestCase
{
    private const int FILES = 400;

    private const float WALK_SECONDS = 60.0;

    /** Each read's share of the step's time, 40 times the 47.4 ms a video file costs. */
    private const float READ_SECONDS = 1.9;

    private SettableMonotonicClock $clock;

    private RecordingScanProgressListener $listener;

    /** @var list<array{float, int}> elapsed seconds and the bar at that moment */
    private array $samples = [];

    /**
     * The walk still runs ahead, because nothing about the share is known before the reads start,
     * but once they have shown their pace the bar moves with them and reaches 96% only after three
     * quarters of the time, where reads priced at their cost alone have it read 96% at 62%.
     */
    public function testTheBarFollowsMediaInfoReadsSlowerThanTheirCost(): void
    {
        $total = $this->replay(self::READ_SECONDS);

        $reached = null;
        foreach ($this->samples as [$elapsed, $percent]) {
            if ($percent >= 96) {
                $reached = $elapsed;
                break;
            }
        }
        self::assertNotNull($reached);
        self::assertGreaterThanOrEqual(0.75, $reached / $total, sprintf('The bar read 96%% at %.0f%% of the time.', 100 * $reached / $total));
        self::assertSame(100, $this->listener->last()[1]);
    }

    /** Reads at their cost keep the bar they had, because a pace faster than the estimate is not used. */
    public function testReadsAtTheirCostKeepTheirEstimate(): void
    {
        $fast = $this->replay(0.0474);
        $samples = $this->samples;
        $atWalkEnd = array_values(array_filter($samples, static fn(array $sample): bool => $sample[0] >= self::WALK_SECONDS))[0][1];

        self::assertGreaterThan(0.0, $fast);
        self::assertSame(100, $this->listener->last()[1]);
        self::assertLessThan(100, $atWalkEnd);
    }

    /**
     * A scan with a connection reads media info beside the connection's first pass, in the first
     * group, and the reads still to come are priced at their pace there too, so the bar reaches
     * 96% only after three quarters of the time. Priced at their cost alone it read 96% at 66%.
     */
    public function testTheBarFollowsMediaInfoReadsSlowerThanTheirCostBesideTheConnections(): void
    {
        $total = $this->replay(self::READ_SECONDS, ['sonarr']);

        $reached = null;
        foreach ($this->samples as [$elapsed, $percent]) {
            if ($percent >= 96) {
                $reached = $elapsed;
                break;
            }
        }
        self::assertNotNull($reached);
        self::assertGreaterThanOrEqual(0.75, $reached / $total, sprintf('The bar read 96%% at %.0f%% of the time.', 100 * $reached / $total));
        self::assertSame(100, $this->listener->last()[1]);
    }

    /** Reads at their cost beside a connection keep the bar their estimate gives, which never moves back. */
    public function testReadsAtTheirCostBesideTheConnectionsKeepTheirEstimate(): void
    {
        $this->replay(0.0474, ['sonarr']);

        $previous = 0;
        foreach ($this->samples as [$elapsed, $percent]) {
            self::assertGreaterThanOrEqual($previous, $percent, sprintf('The bar moved back at %.1f s.', $elapsed));
            $previous = $percent;
        }
        self::assertSame(100, $this->listener->last()[1]);
    }

    /**
     * The first scan the files-and-shares review timed on a lab guest, 300 new files on a Samba
     * share with 20 ms added each way: the walk took 47.6 s and MediaInfo 176.8 s. The walk is
     * priced at 10.7 s, so it ran 4.5 times slower than its estimate, and the reads that follow
     * from the same share are priced at 4 times their cost, the most a walk may scale them by.
     * Priced at their cost alone the bar read 88% on the guest and 77% in this replay when the
     * walk ended at 21% of the scan's time, and scaled it reads 46%.
     */
    public function testAWalkSlowerThanItsEstimateScalesTheReadsAfterIt(): void
    {
        $total = $this->replay(176.8 / 300, [], 300, 47.6);

        $atWalkEnd = $this->percentAt(47.6);
        self::assertLessThanOrEqual(50, $atWalkEnd, sprintf('The bar read %d%% when the walk ended at %.0f%% of the time.', $atWalkEnd, 100 * 47.6 / $total));
        $previous = 0;
        foreach ($this->samples as [$elapsed, $percent]) {
            self::assertGreaterThanOrEqual($previous, $percent, sprintf('The bar moved back at %.1f s.', $elapsed));
            $previous = $percent;
        }
        self::assertSame(100, $this->listener->last()[1]);
    }

    /**
     * SCAN-BAR-AND-BADGE-HINT's first scan on a lab guest, 303 new files on a Samba share with
     * 20 ms added each way, read 2 at a time at Fast because Detailed MediaInfo is Automatic and
     * the scan finds more than 100 files: the walk took 53.0 s and MediaInfo 177.3 s. Priced at
     * Fast the bar read 68%, 80%, and 88% at a quarter, half, and 70% of the time on the guest.
     * Priced from the Standard cost after the slow walk, it stays behind the time and ends at 100%.
     */
    public function testAfterASlowWalkFastReadsArePricedFromTheirStandardCost(): void
    {
        $total = $this->replay(177.3 / 303, [], 303, 53.0, new MediaInfoReadCosts(2, MediaInfoParseSpeed::Fast, detailedUpTo: 100));

        foreach ([0.25, 0.5, 0.7] as $share) {
            $bar = $this->percentAt($share * $total);
            self::assertLessThanOrEqual((int) round(100 * $share), $bar, sprintf('The bar read %d%% at %d%% of the time.', $bar, 100 * $share));
        }
        self::assertSame(100, $this->listener->last()[1]);
    }

    /**
     * A walk at its estimate leaves Fast reads at Fast's price, so a fast disk's bar is as it was:
     * 63% when the walk ends, the walk's share of a scan whose 303 reads take 21 ms each.
     */
    public function testAfterAWalkAtItsEstimateFastReadsKeepFastsPrice(): void
    {
        $this->replay(0.0474 * 4 / 9, [], 303, 303 * 0.0356, new MediaInfoReadCosts(2, MediaInfoParseSpeed::Fast, detailedUpTo: 100));

        self::assertSame(63, $this->percentAt(303 * 0.0356));
    }

    /**
     * A walk that keeps to its estimate, or one of 9 s, too short to say anything about the share,
     * leaves the reads at their cost, so the bar at the walk's end is the walk's share of a scan
     * whose reads take their cost, 43% and 37%, as it was before a walk scaled them.
     */
    public function testAWalkAtItsEstimateOrTooShortLeavesTheReadsAtTheirCost(): void
    {
        $this->replay(0.0474, [], 300, 300 * 0.0356);
        $atItsEstimate = $this->percentAt(300 * 0.0356);
        $this->replay(0.0474, [], 300, 9.0);
        $short = $this->percentAt(9.0);

        self::assertSame([43, 37], [$atItsEstimate, $short]);
    }

    /** The bar at the first sample at or after `$seconds`. */
    private function percentAt(float $seconds): int
    {
        foreach ($this->samples as [$elapsed, $percent]) {
            if ($elapsed > $seconds + 0.001) {
                return $percent;
            }
        }

        return $this->listener->last()[1];
    }

    /** @param list<string> $connectionTypes */
    private function replay(float $readSeconds, array $connectionTypes = [], int $files = self::FILES, float $walkSeconds = self::WALK_SECONDS, ?MediaInfoReadCosts $costs = null): float
    {
        $this->clock = new SettableMonotonicClock();
        $startedAt = $this->clock->now;
        $this->listener = new RecordingScanProgressListener();
        $this->samples = [];
        $reporter = new ScanProgressReporter(
            ScanPlan::fromGates(ScanGates::scan(), $connectionTypes),
            $this->listener,
            $this->clock,
            self::createStub(LoggerInterface::class),
            new ScanStepCatalog($costs ?? new MediaInfoReadCosts(8)),
        );

        $reporter->beginPhase(ScanPhase::reconcile(), 0, 'building file list…');
        $reporter->sizeWorkload(new ScanWorkload(newVideoFiles: $files, newOtherTitles: 40));
        for ($file = 1; $file <= $files; $file++) {
            $this->moveTo($startedAt + $walkSeconds * $file / $files, $startedAt);
            $reporter->countFile(false);
            $reporter->advance($file, $files);
        }
        $reporter->endPhase();

        $group = $connectionTypes === [] ? [] : $reporter->plan()->enrichmentPhases();
        if ($group !== []) {
            $this->readBesideTheConnections($reporter, $group, $readSeconds, $startedAt, $files);
        }
        foreach ($reporter->plan()->phases as $phase) {
            if ($phase === ScanPhase::reconcile() || in_array($phase, $group, true)) {
                continue;
            }
            $reporter->beginPhase($phase);
            if ($phase === ScanPhase::mediaInfo()) {
                MediaInfoStep::in($reporter)?->size(0, $files);
                $start = $this->clock->now;
                for ($file = 1; $file <= $files; $file++) {
                    $this->moveTo($start + $readSeconds * $file, $startedAt);
                    $reporter->countFile(false);
                    $reporter->advance($file, $files);
                }
            } else {
                $reporter->advance(1, 1);
            }
            $reporter->endPhase();
        }

        return $this->clock->now - $startedAt;
    }

    /**
     * The first group: media info reads its files while each connection's first pass ends in its
     * first ten seconds.
     *
     * @param list<ScanPhase> $group
     */
    private function readBesideTheConnections(ScanProgressReporter $reporter, array $group, float $readSeconds, float $startedAt, int $files): void
    {
        $reporter->beginConcurrentGroup($group, ScanPhase::mediaInfo(), 'starting');
        MediaInfoStep::in($reporter)?->size(0, $files);
        $start = $this->clock->now;
        for ($file = 1; $file <= $files; $file++) {
            $this->moveTo($start + $readSeconds * $file, $startedAt);
            $reporter->countFile(false);
            $reporter->advance($file, $files);
            if ($this->clock->now - $start >= 10.0) {
                foreach ($group as $lane) {
                    if ($lane !== ScanPhase::mediaInfo()) {
                        $reporter->advanceLane($lane, 1, 1);
                        $reporter->endLane($lane);
                    }
                }
            }
        }
        $reporter->endLane(ScanPhase::mediaInfo());
        $reporter->endConcurrentGroup();
    }

    private function moveTo(float $now, float $startedAt): void
    {
        $this->clock->now = max($this->clock->now, $now);
        $this->samples[] = [$this->clock->now - $startedAt, $this->listener->last()[1] ?? 0];
    }
}
