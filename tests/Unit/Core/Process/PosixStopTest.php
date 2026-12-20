<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use App\Core\Process\PosixStop;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;

/**
 * Closing the player took 540 ms on 2026-12-17, 200 of them a fixed wait after the signal. A stop
 * waits only until the process has ended, and still kills one that does not end.
 */
final class PosixStopTest extends TestCase
{
    /** @var list<int> */
    private array $signals = [];

    private SettableMonotonicClock $clock;

    protected function setUp(): void
    {
        $this->clock = new SettableMonotonicClock();
    }

    public function testAProcessThatEndsAtOnceIsNeitherWaitedForNorKilled(): void
    {
        self::assertTrue(PosixStop::end($this->signal(...), fn(): bool => $this->signals === [], $this->clock));
        self::assertSame([15], $this->signals);
    }

    /** The process ends at the third look, long before the grace is over, and the stop returns then. */
    public function testTheWaitEndsWithTheProcess(): void
    {
        $looks = 0;

        self::assertTrue(PosixStop::end($this->signal(...), static function () use (&$looks): bool {
            return ++$looks < 3;
        }, $this->clock));
        self::assertSame([15], $this->signals);
        self::assertSame(3, $looks, 'Nothing looks again at a process that has ended.');
    }

    public function testAProcessThatDoesNotEndIsKilledOnceTheGraceIsOver(): void
    {
        $at = [];
        $running = function () use (&$at): bool {
            $this->clock->advance(0.06);
            $at[] = count($this->signals);

            return !in_array(9, $this->signals, true);
        };

        self::assertTrue(PosixStop::end($this->signal(...), $running, $this->clock));
        self::assertSame([15, 9], $this->signals);
        self::assertSame([1, 1, 1, 1, 2], $at, 'The fourth look of 60 ms passes the grace of 200 ms, and the fifth sees it gone.');
    }

    /** A process that waits on a share that is gone takes no signal until the share answers. */
    public function testAProcessNoSignalReachesHoldsTheStopForTwoGracesAtMost(): void
    {
        $looks = 0;
        $running = function () use (&$looks): bool {
            $this->clock->advance(0.06);
            $looks++;

            return true;
        };

        self::assertFalse(PosixStop::end($this->signal(...), $running, $this->clock));
        self::assertSame([15, 9], $this->signals);
        self::assertSame(8, $looks, 'Four looks of 60 ms pass each grace of 200 ms.');
    }

    public function testAKillAsksNothingFirst(): void
    {
        self::assertTrue(PosixStop::kill($this->signal(...), fn(): bool => $this->signals === [], $this->clock));
        self::assertSame([9], $this->signals);
    }

    private function signal(int $number): bool
    {
        $this->signals[] = $number;

        return true;
    }
}
