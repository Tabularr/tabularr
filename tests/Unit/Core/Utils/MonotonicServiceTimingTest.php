<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Utils;

use App\Config\SettingsRegistry;
use App\Library\Scanner\ScanEnrichmentRunner;
use App\MediaInfo\Services\MediaInfoService;
use App\Tasks\Batch\Processors\BatchRunReporter;
use App\Tasks\Execution\Support\TaskProgressReporter;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Clock\WallClockSteps;

/** Pins elapsed-time decisions without starting scans, tasks or media probes. */
final class MonotonicServiceTimingTest extends TestCase
{
    /** A backward clock step cannot produce a negative duration in the batch summary. */
    public function testBatchSummaryDurationIgnoresABackwardWallClockStep(): void
    {
        require_once __DIR__ . '/../../../Support/Clock/batch-wall-clock.php';
        $clock = new SettableMonotonicClock();
        $reporter = (new ReflectionClass(BatchRunReporter::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty($reporter, 'monotonicClock'))->setValue($reporter, $clock);
        $format = new ReflectionMethod($reporter, 'formatElapsedTime');
        WallClockSteps::$seconds = 1_000.0;
        try {
            $start = $clock->now();
            $clock->advance(2.5);
            WallClockSteps::$seconds = -2_000.0;
            self::assertSame('2.5 secs', $format->invoke($reporter, $start));
        } finally {
            WallClockSteps::$seconds = null;
        }
    }

    /** Silent-share memory expires by local elapsed time rather than an epoch reading. */
    public function testSilentShareMemoryExpiresAtTheMonotonicBoundary(): void
    {
        $clock = new SettableMonotonicClock();
        $service = (new ReflectionClass(MediaInfoService::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty($service, 'monotonicClock'))->setValue($service, $clock);
        (new ReflectionProperty($service, 'silentSharesAt'))->setValue($service, ['//server/media' => $clock->now()]);
        $recent = new ReflectionMethod($service, 'shareWentSilentRecently');
        self::assertTrue($recent->invoke($service, '//server/media/title.mkv'));
        $ttl = (new ReflectionClass($service))->getConstant('SILENT_SHARE_MEMORY_SECONDS');
        self::assertIsInt($ttl);
        $clock->advance($ttl - 0.25);
        self::assertTrue($recent->invoke($service, '//server/media/title.mkv'));
        $clock->advance(0.25);
        self::assertFalse($recent->invoke($service, '//server/media/title.mkv'));
    }

    /** Progress from enrichment lanes drains once per elapsed interval. */
    public function testLaneProgressDrainUsesTheMonotonicInterval(): void
    {
        $clock = new SettableMonotonicClock();
        $runner = (new ReflectionClass(ScanEnrichmentRunner::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty($runner, 'monotonicClock'))->setValue($runner, $clock);
        (new ReflectionProperty($runner, 'lastLaneDrainAt'))->setValue($runner, $clock->now());
        $drains = 0;
        (new ReflectionProperty($runner, 'laneDrain'))->setValue($runner, static function () use (&$drains): void {
            $drains++;
        });
        $drain = new ReflectionMethod($runner, 'drainLaneEventsIfDue');
        $drain->invoke($runner);
        self::assertSame(0, $drains);
        $clock->advance(SettingsRegistry::SCAN_LANE_DRAIN_INTERVAL_SECONDS);
        $drain->invoke($runner);
        $drain->invoke($runner);
        self::assertSame(1, $drains);
    }

    /** Task progress becomes eligible at the full cadence boundary. */
    public function testTaskProgressCadenceUsesMonotonicElapsedTime(): void
    {
        $clock = new SettableMonotonicClock(0.0);
        $reporter = (new ReflectionClass(TaskProgressReporter::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty($reporter, 'monotonicClock'))->setValue($reporter, $clock);
        $elapsed = new ReflectionMethod($reporter, 'intervalElapsed');
        self::assertFalse($elapsed->invoke($reporter));
        $clock->advance(SettingsRegistry::TASK_PROGRESS_EMIT_INTERVAL_SECONDS - 0.01);
        self::assertFalse($elapsed->invoke($reporter));
        $clock->advance(0.01);
        self::assertTrue($elapsed->invoke($reporter));
    }
}
