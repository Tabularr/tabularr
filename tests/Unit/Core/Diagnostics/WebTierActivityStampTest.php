<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Diagnostics;

use App\Config\SettingsRegistry;
use App\Core\Diagnostics\WebTierActivityStamp;
use App\Core\Utils\MonotonicClock;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The web tier's shared activity reading: what a worker writes, what another process
 * reads back, and how often the write happens.
 */
final class WebTierActivityStampTest extends TestCase
{
    use CreatesTemporaryDirectories;
    public function testTheThrottleExpiresAtTheBoundaryAfterANonzeroFirstReading(): void
    {
        $this->clock->advance(100);
        $stamp = $this->stamp();
        $stamp->stamp();
        $backdated = time() - 600;
        touch($this->path, $backdated);

        $this->clock->advance(SettingsRegistry::WEB_ACTIVITY_STAMP_THROTTLE_SECONDS - 1);
        $stamp->stamp();
        self::assertSame($backdated, $stamp->lastActivityAt());

        $this->clock->advance(1);
        $stamp->stamp();
        self::assertGreaterThan($backdated, $stamp->lastActivityAt());
    }

    public function testStampCreatesAMissingRuntimeDirectory(): void
    {
        $stamp = new WebTierActivityStamp(dirname($this->path) . '/nested/activity.stamp', $this->clock);
        $stamp->stamp();

        self::assertNotNull($stamp->lastActivityAt());
    }

    private string $path;
    private StampFakeClock $clock;

    protected function setUp(): void
    {
        $this->path = $this->createTemporaryDirectory('webact') . '/activity.stamp';
        $this->clock = new StampFakeClock();
    }

    protected function tearDown(): void
    {
        @rmdir(dirname($this->path));
    }

    /** A tier that has never served a counted request has no reading, not a zero. */
    public function testAnUnstampedTierReadsAsNothing(): void
    {
        self::assertNull($this->stamp()->lastActivityAt());
    }

    /** The first stamp creates the file, and its directory when the runtime dir is new. */
    public function testAStampIsReadableByAnotherInstance(): void
    {
        $this->stamp()->stamp();

        $reader = $this->stamp();
        $at = $reader->lastActivityAt();

        self::assertNotNull($at);
        self::assertEqualsWithDelta(time(), $at, 5.0);
    }

    /**
     * The throttle, which is what keeps this off the per-request cost. A worker serving
     * continuously writes the file once per window, not once per request.
     */
    public function testAWorkerStampsAtMostOncePerThrottleWindow(): void
    {
        $stamp = $this->stamp();
        $stamp->stamp();

        $backdated = time() - 600;
        touch($this->path, $backdated);
        clearstatcache(true, $this->path);

        $this->clock->advance(SettingsRegistry::WEB_ACTIVITY_STAMP_THROTTLE_SECONDS - 1);
        $stamp->stamp();

        self::assertSame($backdated, $stamp->lastActivityAt(), 'inside the window nothing is written');

        $this->clock->advance(2);
        $stamp->stamp();

        self::assertGreaterThan($backdated, (int) $stamp->lastActivityAt());
    }

    /** The throttle is per process, so a second worker stamps on its own first request. */
    public function testASecondWorkerIsNotThrottledByTheFirst(): void
    {
        $this->stamp()->stamp();

        $backdated = time() - 600;
        touch($this->path, $backdated);
        clearstatcache(true, $this->path);

        $second = $this->stamp();
        $second->stamp();

        self::assertGreaterThan($backdated, (int) $second->lastActivityAt());
    }

    private function stamp(): WebTierActivityStamp
    {
        return new WebTierActivityStamp($this->path, $this->clock);
    }
}

/** Monotonic clock the test drives by hand. */
final class StampFakeClock implements MonotonicClock
{
    private float $t = 0.0;

    public function now(): float
    {
        return $this->t;
    }

    public function advance(float $seconds): void
    {
        $this->t += $seconds;
    }
}
