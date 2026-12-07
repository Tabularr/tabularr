<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Background;

use App\Connections\Registry\ConnectionMonitoringDuty;
use App\Core\Background\BackgroundDuty;
use App\Library\Access\LibraryRootPresenceDuty;
use App\Library\Access\RefusedLibraryRecheckDuty;
use App\Library\Watch\WatchDuty;
use App\Scheduling\SchedulingDuty;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use Tests\Support\Clock\SettableMonotonicClock;

/** Verifies that background wakeups use fractional elapsed time at an arbitrary clock origin. */
final class MonotonicDutyTimingTest extends TestCase
{
    /** @return iterable<string, array{class-string<BackgroundDuty>, string, float, int}> */
    public static function duties(): iterable
    {
        yield 'connection probes' => [ConnectionMonitoringDuty::class, 'lastTickAt', 1_000.0, 300];
        yield 'schedule ticks' => [SchedulingDuty::class, 'lastTickAt', 1_000.0, 30];
        yield 'root presence' => [LibraryRootPresenceDuty::class, 'lastTickAt', 1_000.0, 60];
        yield 'refused roots' => [RefusedLibraryRecheckDuty::class, 'lastTickAt', 1_000.0, 600];
        yield 'watch dormancy' => [WatchDuty::class, 'dormantUntil', 1_030.0, 30];
    }

    /** @param class-string<BackgroundDuty> $class */
    #[DataProvider('duties')]
    public function testWakeupWaitsTheWholeIntervalAndBecomesDueAtItsBoundary(string $class, string $property, float $recorded, int $interval): void
    {
        $clock = new SettableMonotonicClock(1_000.0);
        $duty = (new ReflectionClass($class))->newInstanceWithoutConstructor();
        (new ReflectionProperty($class, 'monotonicClock'))->setValue($duty, $clock);
        (new ReflectionProperty($class, $property))->setValue($duty, $recorded);

        self::assertSame($interval, $duty->secondsUntilNextTick());
        $clock->advance(0.25);
        // @phpstan-ignore staticMethod.alreadyNarrowedType (the clock advanced between the two calls, which PHPStan does not see the duty read)
        self::assertSame($interval, $duty->secondsUntilNextTick());
        $clock->advance($interval - 0.5);
        self::assertSame(1, $duty->secondsUntilNextTick());
        $clock->advance(0.25);
        self::assertSame(0, $duty->secondsUntilNextTick());
        $clock->advance(10_000);
        // @phpstan-ignore staticMethod.alreadyNarrowedType (the clock advanced between the two calls, which PHPStan does not see the duty read)
        self::assertSame(0, $duty->secondsUntilNextTick());
    }
}
