<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner;

use App\Core\Logging\LoggerInterface;
use App\Library\Scanner\ScanCostModel;
use App\Library\Scanner\ScanProgressReporter;
use App\Library\ValueObjects\ScanGates;
use App\Library\ValueObjects\ScanPhase;
use App\Library\ValueObjects\ScanPlan;
use App\Library\ValueObjects\ScanWorkload;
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

    private function replay(float $readSeconds): float
    {
        $this->clock = new SettableMonotonicClock();
        $startedAt = $this->clock->now;
        $this->listener = new RecordingScanProgressListener();
        $this->samples = [];
        $reporter = new ScanProgressReporter(
            ScanPlan::fromGates(ScanGates::scan(), []),
            $this->listener,
            $this->clock,
            self::createStub(LoggerInterface::class),
            new ScanCostModel(8),
        );

        $reporter->beginPhase(ScanPhase::reconcile(), 0, 'building file list…');
        $reporter->sizeWorkload(new ScanWorkload(newVideoFiles: self::FILES, newOtherTitles: 40));
        for ($file = 1; $file <= self::FILES; $file++) {
            $this->moveTo($startedAt + self::WALK_SECONDS * $file / self::FILES, $startedAt);
            $reporter->countFile(false);
            $reporter->advance($file, self::FILES);
        }
        $reporter->endPhase();

        foreach ($reporter->plan()->phases as $phase) {
            if ($phase === ScanPhase::reconcile()) {
                continue;
            }
            $reporter->beginPhase($phase);
            if ($phase === ScanPhase::mediaInfo()) {
                $reporter->sizeMediaInfo(0, self::FILES);
                $start = $this->clock->now;
                for ($file = 1; $file <= self::FILES; $file++) {
                    $this->moveTo($start + $readSeconds * $file, $startedAt);
                    $reporter->countFile(false);
                    $reporter->advance($file, self::FILES);
                }
            } else {
                $reporter->advance(1, 1);
            }
            $reporter->endPhase();
        }

        return $this->clock->now - $startedAt;
    }

    private function moveTo(float $now, float $startedAt): void
    {
        $this->clock->now = max($this->clock->now, $now);
        $this->samples[] = [$this->clock->now - $startedAt, $this->listener->last()[1] ?? 0];
    }
}
