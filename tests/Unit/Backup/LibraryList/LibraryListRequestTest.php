<?php

declare(strict_types=1);

namespace Tests\Unit\Backup\LibraryList;

use App\Backup\LibraryList\LibraryListRequest;
use App\Backup\LibraryList\LibraryListTrigger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;

/**
 * A request reads its day in the configured time zone and lists the library at that day's
 * end, or now when the day is today.
 */
final class LibraryListRequestTest extends TestCase
{
    use AssertsResults;

    /** 2026-11-15 12:00:00 in Los Angeles, which is 20:00:00 UTC. */
    private const int NOW = 1794772800;

    public function testAPastDayListsTheLibraryAtTheEndOfThatLocalDay(): void
    {
        $zone = new \DateTimeZone('America/Los_Angeles');

        $request = self::assertSucceeded(LibraryListRequest::forDay('2026-09-15', $zone, self::NOW, true, LibraryListTrigger::Manual));

        self::assertSame('2026-09-15', $request->forDate);
        self::assertSame((new \DateTimeImmutable('2026-09-15 23:59:59', $zone))->getTimestamp(), $request->at);
        self::assertTrue($request->removedOnly);
        self::assertSame(LibraryListTrigger::Manual, $request->trigger);
    }

    public function testTodayListsTheLibraryAsItIsNow(): void
    {
        $zone = new \DateTimeZone('America/Los_Angeles');

        $request = self::assertSucceeded(LibraryListRequest::forDay('2026-11-15', $zone, self::NOW, false, LibraryListTrigger::Manual));

        self::assertSame(self::NOW, $request->at);
    }

    public function testTodayReadsTheDayInTheZoneNotUtc(): void
    {
        $request = LibraryListRequest::today(new \DateTimeZone('Pacific/Auckland'), self::NOW, LibraryListTrigger::Backup);

        self::assertSame('2026-11-16', $request->forDate);
        self::assertSame(self::NOW, $request->at);
        self::assertFalse($request->removedOnly);
        self::assertSame(LibraryListTrigger::Backup, $request->trigger);
    }

    /** @return iterable<string, array{string, string}> */
    public static function refusedDays(): iterable
    {
        yield 'blank' => ['', 'must be a day'];
        yield 'words' => ['yesterday', 'must be a day'];
        yield 'impossible day' => ['2026-02-30', 'must be a day'];
        yield 'time included' => ['2026-09-15 10:00', 'must be a day'];
        yield 'tomorrow' => ['2026-11-16', 'after today'];
    }

    #[DataProvider('refusedDays')]
    public function testADayThatIsNotADayOrIsAheadIsRefused(string $day, string $message): void
    {
        $result = LibraryListRequest::forDay($day, new \DateTimeZone('America/Los_Angeles'), self::NOW, false, LibraryListTrigger::Manual);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString($message, $result->getMessage());
    }
}
