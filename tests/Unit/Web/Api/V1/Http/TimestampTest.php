<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Api\V1\Http;

use App\Web\Api\V1\Http\Timestamp;
use PHPUnit\Framework\TestCase;

/**
 * Stored instants answer as RFC 3339 in UTC, and stored dates as their calendar date.
 */
final class TimestampTest extends TestCase
{
    public function testAStoredInstantGainsItsTAndZ(): void
    {
        self::assertSame('2026-08-31T00:00:00Z', Timestamp::fromDb('2026-08-31 00:00:00'));
        self::assertSame('2026-10-01T11:30:00.500Z', Timestamp::fromDb('2026-10-01 11:30:00.500'));
        self::assertNull(Timestamp::fromDb(null));
        self::assertNull(Timestamp::fromDb(''));
    }

    public function testAnUnreadableValueIsNull(): void
    {
        self::assertNull(Timestamp::fromDb('unknown'));
        self::assertSame('2026-08-31T07:00:00Z', Timestamp::fromDb('2026-08-31T07:00:00Z'));
    }

    public function testAUnixTimeIsUtc(): void
    {
        self::assertSame('1970-01-01T00:00:01Z', Timestamp::fromUnix(1));
        self::assertNull(Timestamp::fromUnix(null));
    }

    public function testADateKeepsItsCalendarDay(): void
    {
        self::assertSame('2022-12-16', Timestamp::date('2022-12-16 00:00:00'));
        self::assertSame('2022-12-16', Timestamp::date('2022-12-16'));
        self::assertNull(Timestamp::date('unknown'));
        self::assertNull(Timestamp::date(null));
    }
}
