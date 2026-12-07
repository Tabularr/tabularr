<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use Tests\Support\AssertsResults;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Tasks\System\ConnectionDataClearDuty;
use App\Tasks\System\ConnectionDataClearLauncher;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;

/** The duty starts a clear nobody started, once a minute, and waits after a run that ended. */
final class ConnectionDataClearDutyTest extends TestCase
{
    use AssertsResults;

    public function testItLaunchesOncePerIntervalAndRestsAfterARun(): void
    {
        $launcher = $this->createMock(ConnectionDataClearLauncher::class);
        $launcher->expects(self::exactly(2))->method('launchIfOwed')->with('auto', 600)
            ->willReturnOnConsecutiveCalls(Result::successWithBool(true), Result::successWithBool(false));
        $clock = new SettableMonotonicClock();
        $duty = $this->duty($launcher, $clock);

        self::assertSame('connection-data-clears', $duty->name());
        self::assertSame(0, $duty->secondsUntilNextTick());
        $first = $duty->tick();
        self::assertTrue($first->isSuccess() && !$first->isNoOp());
        $clock->advance(59);
        self::assertSame(1, $duty->secondsUntilNextTick());
        self::assertNoOp($duty->tick());
        $clock->advance(1);
        self::assertNoOp($duty->tick(), 'Nothing is owed.');
        $duty->shutdown();
    }

    public function testAFailedLaunchStopsNothing(): void
    {
        $launcher = self::createStub(ConnectionDataClearLauncher::class);
        $launcher->method('launchIfOwed')->willReturn(Result::databaseFailure('unreadable'));

        self::assertTrue($this->duty($launcher, new SettableMonotonicClock())->tick()->isNoOp());
    }

    private function duty(ConnectionDataClearLauncher $launcher, SettableMonotonicClock $clock): ConnectionDataClearDuty
    {
        return new ConnectionDataClearDuty($launcher, $clock, new ResultHandler(self::createStub(LoggerInterface::class)));
    }
}
