<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Access;

use App\Library\Access\LibraryRootWriteVerifier;
use App\Library\Access\RefusedLibraryRecheckDuty;
use PHPUnit\Framework\TestCase;

/**
 * The duty runs its recheck on the first pass, which is the restart a user makes after joining
 * the folder's group, and then waits out its interval.
 */
final class RefusedLibraryRecheckDutyTest extends TestCase
{
    public function testAnExpiredIntervalIsZeroAndTheNextTickRestartsIt(): void
    {
        $verifier = $this->createMock(LibraryRootWriteVerifier::class);
        $verifier->expects(self::once())->method('recheckRefused');
        $duty = new RefusedLibraryRecheckDuty(new \App\Core\Utils\SystemMonotonicClock(), $verifier);
        (new \ReflectionProperty($duty, 'lastTickAt'))->setValue($duty, (hrtime(true) / 1_000_000_000) - 601);

        self::assertSame(0, $duty->secondsUntilNextTick());
        self::assertTrue($duty->tick()->isSuccess());
        self::assertGreaterThanOrEqual(599, $duty->secondsUntilNextTick());
        self::assertLessThanOrEqual(600, $duty->secondsUntilNextTick());
        self::assertTrue($duty->tick()->isSuccess());
    }

    public function testTheFirstPassRechecksAndTheNextWaitsOutTheInterval(): void
    {
        $verifier = $this->createMock(LibraryRootWriteVerifier::class);
        $verifier->expects(self::once())->method('recheckRefused');
        $duty = new RefusedLibraryRecheckDuty(new \App\Core\Utils\SystemMonotonicClock(), $verifier);

        self::assertSame(0, $duty->secondsUntilNextTick(), 'A restart rechecks at once.');
        self::assertTrue($duty->tick()->isSuccess());
        self::assertTrue($duty->tick()->isSuccess());

        self::assertGreaterThan(500, $duty->secondsUntilNextTick());
        self::assertSame('library-write-recheck', $duty->name());
    }
}
