<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Access;

use App\Library\Access\LibraryRootPresenceDuty;
use App\Library\Access\LibraryRootWriteVerifier;
use PHPUnit\Framework\TestCase;

/**
 * The duty asks on the first pass, so a root missing at start is a Status item at once, and
 * then waits out its minute.
 */
final class LibraryRootPresenceDutyTest extends TestCase
{
    public function testAnExpiredIntervalIsZeroAndTheNextTickRestartsIt(): void
    {
        $verifier = $this->createMock(LibraryRootWriteVerifier::class);
        $verifier->expects(self::once())->method('recheckPresence');
        $duty = new LibraryRootPresenceDuty(new \App\Core\Utils\SystemMonotonicClock(), $verifier);
        (new \ReflectionProperty($duty, 'lastTickAt'))->setValue($duty, (hrtime(true) / 1_000_000_000) - 61);

        self::assertSame(0, $duty->secondsUntilNextTick());
        self::assertTrue($duty->tick()->isSuccess());
        self::assertGreaterThanOrEqual(59, $duty->secondsUntilNextTick());
        self::assertLessThanOrEqual(60, $duty->secondsUntilNextTick());
        self::assertTrue($duty->tick()->isSuccess());
    }

    public function testTheFirstPassRechecksAndTheNextWaitsOutTheInterval(): void
    {
        $verifier = $this->createMock(LibraryRootWriteVerifier::class);
        $verifier->expects(self::once())->method('recheckPresence');
        $duty = new LibraryRootPresenceDuty(new \App\Core\Utils\SystemMonotonicClock(), $verifier);

        self::assertSame(0, $duty->secondsUntilNextTick(), 'A start asks at once.');
        self::assertTrue($duty->tick()->isSuccess());
        self::assertTrue($duty->tick()->isSuccess());

        self::assertGreaterThan(50, $duty->secondsUntilNextTick());
        self::assertSame('library-root-presence', $duty->name());
    }
}
