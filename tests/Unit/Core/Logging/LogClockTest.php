<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Logging;

use App\Config\Automatic\HostTimezone;
use App\Config\Config;
use App\Core\Logging\LogClock;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class LogClockTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testResolvesConfiguredTimezone(): void
    {
        $config = self::createStub(Config::class);
        $config->method('getStringSetting')->willReturn('Europe/Berlin');

        $clock = new LogClock($config);

        $this->assertSame('Europe/Berlin', $clock->now()->getTimezone()->getName());
    }

    /**
     *  The HOST's zone, not `date_default_timezone_get()`.
     *
     * That function reports php.ini's `date.timezone`, which PHP defaults to UTC. So
     * sending a typo there would put log lines in UTC while every date on screen stayed
     * local, over nothing but a mis-typed identifier. The blank and "Automatic" cases
     * already resolve to the host; an unrecognized one has no reason to land somewhere
     * else.
     */
    public function testFallsBackToTheHostZoneForUnknownTimezone(): void
    {
        $config = self::createStub(Config::class);
        $config->method('getStringSetting')->willReturn('Not/ARealZone');

        $host = new class extends HostTimezone {
            public function identifier(string $fallback = 'UTC'): string
            {
                return 'Asia/Manila';
            }
        };

        $clock = new LogClock($config, $host);

        $this->assertSame('Asia/Manila', $clock->now()->getTimezone()->getName());
    }

    public function testPicksUpTimezoneChangeWithoutRestart(): void
    {
        $config = self::createStub(Config::class);
        // The memo is keyed by the setting string, so a Settings save is reflected on
        // the next now() call rather than requiring a worker restart.
        $config->method('getStringSetting')->willReturnOnConsecutiveCalls('UTC', 'Asia/Tokyo');

        $clock = new LogClock($config);

        $this->assertSame('UTC', $clock->now()->getTimezone()->getName());
        $this->assertSame('Asia/Tokyo', $clock->now()->getTimezone()->getName());
    }

    public function testLineTimeReadsTheStampAndOffsetThisClockWrites(): void
    {
        $expected = gmmktime(12, 32, 5, 7, 11, 2026);

        $this->assertSame($expected, LogClock::lineTime('[INFO] 2026-07-11 14:32:05.123 +02:00: hello'));
        $this->assertSame($expected, LogClock::lineTime('[WARNING] 2026-07-11 14:32:05.123 +02:00 [index:33236]: app.log line'));
    }

    public function testLineTimeRoundTripsWhatNowFormattedWrites(): void
    {
        $config = self::createStub(Config::class);
        $config->method('getStringSetting')->willReturn('Asia/Tokyo');
        $clock = new LogClock($config);

        $before = time();
        $parsed = LogClock::lineTime('[INFO] ' . $clock->nowFormatted() . ': x');

        $this->assertNotNull($parsed);
        $this->assertGreaterThanOrEqual($before, $parsed);
        $this->assertLessThanOrEqual(time(), $parsed);
    }

    public function testLineTimeReadsTheBootErrorFallbackWithNoFractionOrOffset(): void
    {
        $this->assertSame(
            (new \DateTimeImmutable('2026-07-11 14:32:05'))->getTimestamp(),
            LogClock::lineTime('[ERROR] 2026-07-11 14:32:05 [index]: [BOOT-ERROR] x'),
        );
    }

    /** @return iterable<string, array{string}> */
    public static function linesThatAreNotOurs(): iterable
    {
        yield 'empty' => [''];
        yield 'vendor text' => ['vendor tool v2 started'];
        yield 'no level bracket' => ['2026-07-11 14:32:05.123 +02:00: x'];
        yield 'lower-case level' => ['[info] 2026-07-11 14:32:05.123 +02:00: x'];
        yield 'no date' => ['[INFO] started'];
        yield 'date not at the start' => ['x [INFO] 2026-07-11 14:32:05.123 +02:00: x'];
    }

    #[DataProvider('linesThatAreNotOurs')]
    public function testLineTimeIsNullForALineThisAppDidNotWrite(string $line): void
    {
        $this->assertNull(LogClock::lineTime($line));
    }

    public function testFirstLineTimeReadsTheFileItIsGiven(): void
    {
        $dir = $this->createTemporaryDirectory('logclock');
        $ours = $dir . '/app.log';
        file_put_contents($ours, "[INFO] 2026-07-11 14:32:05.123 +02:00: first\n[INFO] 2026-09-01 00:00:00.000 +00:00: later\n");
        $foreign = $dir . '/vendor.log';
        file_put_contents($foreign, "vendor tool v2 started\n");

        $this->assertSame(gmmktime(12, 32, 5, 7, 11, 2026), LogClock::firstLineTime($ours));
        $this->assertNull(LogClock::firstLineTime($foreign));
        $this->assertNull(LogClock::firstLineTime($dir . '/missing.log'));
    }
}
