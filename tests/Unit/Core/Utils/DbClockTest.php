<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Utils;

use App\Core\Utils\DbClock;
use PHPUnit\Framework\TestCase;

/**
 * DbClock is the single authority for the on-disk datetime format. These lock
 * in the canonical shape (naive UTC), TZ-independent parsing, and the tolerant
 * reading of the legacy ISO-8601 formats the columns used to hold.
 */
final class DbClockTest extends TestCase
{
    public function testNowIsCanonicalNaiveUtc(): void
    {
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', DbClock::now());
    }

    public function testFromTimestampFormatsAsNaiveUtc(): void
    {
        // 2026-07-07 03:07:02 UTC
        $this->assertSame('2026-07-07 03:07:02', DbClock::fromTimestamp(1783393622));
    }

    public function testParseNaiveStringIsUtcNotLocalTimezone(): void
    {
        // Force a non-UTC default TZ: a naive string must still read as UTC.
        $original = date_default_timezone_get();
        date_default_timezone_set('America/Los_Angeles');
        try {
            $this->assertSame(1783393622, DbClock::parse('2026-07-07 03:07:02'));
        } finally {
            date_default_timezone_set($original);
        }
    }

    public function testParseAcceptsLegacyIsoFormats(): void
    {
        $this->assertSame(1783393622, DbClock::parse('2026-07-07T03:07:02Z'));
        $this->assertSame(1783393622, DbClock::parse('2026-07-07T03:07:02+00:00'));
        // A non-UTC offset is normalized to the same UTC instant.
        $this->assertSame(1783393622, DbClock::parse('2026-07-07T05:07:02+02:00'));
    }

    public function testParseAcceptsEpochStringAndRejectsJunk(): void
    {
        $this->assertSame(1783393622, DbClock::parse('1783393622'));
        $this->assertNull(DbClock::parse(''));
        $this->assertNull(DbClock::parse('   '));
        $this->assertNull(DbClock::parse('not-a-date'));
    }

    public function testNormalizeRewritesIsoToCanonicalAndLeavesNaiveUntouched(): void
    {
        $this->assertSame('2026-07-07 03:07:02', DbClock::normalize('2026-07-07T03:07:02Z'));
        $this->assertSame('2026-07-07 03:07:02', DbClock::normalize('2026-07-07 03:07:02'));
        // Unparseable input is returned unchanged. Never fabricated.
        $this->assertSame('not-a-date', DbClock::normalize('not-a-date'));
    }
}
