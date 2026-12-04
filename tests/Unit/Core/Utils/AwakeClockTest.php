<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Utils;

use App\Core\Platform\HostPlatform;
use App\Core\Utils\AwakeClock;
use PHPUnit\Framework\TestCase;

/** The clock every process of this machine shares. The sleep it leaves out is measured on a guest. */
final class AwakeClockTest extends TestCase
{
    public function testItAdvancesAsTheProcessWaits(): void
    {
        $clock = new AwakeClock();
        $before = $clock->now();
        usleep(50_000);
        $elapsed = $clock->now() - $before;

        self::assertGreaterThan(0.045, $elapsed);
        self::assertLessThan(30.0, $elapsed);
    }

    public function testAnotherProcessReadsTheSameClock(): void
    {
        $before = AwakeClock::read();
        $code = 'require ' . var_export(dirname(__DIR__, 4) . '/vendor/autoload.php', true) . '; printf("%.3f", App\Core\Utils\AwakeClock::read());';
        $process = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $read = (float) stream_get_contents($pipes[1]);
        proc_close($process);

        self::assertGreaterThanOrEqual($before - 0.01, $read);
        self::assertLessThanOrEqual(AwakeClock::read(), $read);
    }

    /** On Windows `hrtime()` counts the machine's sleep, so it is the fallback alone. */
    public function testWindowsReadsTheClockThatLeavesSleepOut(): void
    {
        if (!HostPlatform::current()->isWindows() || !extension_loaded('ffi')) {
            self::markTestSkipped('hrtime() leaves sleep out on this host.');
        }
        $source = (string) file_get_contents((string) (new \ReflectionClass(AwakeClock::class))->getFileName());
        self::assertStringContainsString('QueryUnbiasedInterruptTimePrecise', $source);
        $bound = (new \ReflectionMethod(AwakeClock::class, 'kernel'))->invoke(null);
        self::assertInstanceOf(\FFI::class, $bound);
        self::assertIsFloat((new \ReflectionMethod(AwakeClock::class, 'unbiasedSeconds'))->invoke(null));
    }
}
