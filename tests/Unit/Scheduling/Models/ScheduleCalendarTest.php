<?php

declare(strict_types=1);

namespace Tests\Unit\Scheduling\Models;

use App\Scheduling\Models\ScheduleCadence;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The calendar cadences: weekly on picked weekdays, monthly on a day of the month, and every N
 * days counted from a start date. Each test asks for the next run from a moment a made-up run, a
 * restart, or a save could hand the math, and the answer has to land on the schedule's own days.
 */
final class ScheduleCalendarTest extends TestCase
{
    private const string BERLIN = 'Europe/Berlin';

    public function testWeeklyFromATuesdayRunsTheNextMonday(): void
    {
        $cadence = self::weekly('1', '00:30');

        self::assertSame('2026-11-30 00:30 Mon', self::next($cadence, '2026-11-24 10:00'));
    }

    public function testWeeklyOnItsOwnDayBeforeTheTimeRunsThatDay(): void
    {
        self::assertSame('2026-11-30 03:00 Mon', self::next(self::weekly('1', '03:00'), '2026-11-30 02:59'));
    }

    public function testWeeklyOnItsOwnDayAtTheTimeRunsAWeekLater(): void
    {
        self::assertSame('2026-12-07 03:00 Mon', self::next(self::weekly('1', '03:00'), '2026-11-30 03:00'));
    }

    public function testAMadeUpRunOnAWednesdayLeavesAMondayScheduleOnMonday(): void
    {
        // A made-up run fires at 14:05 on a Wednesday, and the next run is worked out from that
        // moment. Counting seven days from it would put the schedule on Wednesdays.
        self::assertSame('2026-12-07 03:00 Mon', self::next(self::weekly('1', '03:00'), '2026-12-02 14:05'));
    }

    public function testWeeklyOnSeveralDaysTakesTheNearestOne(): void
    {
        $cadence = self::weekly('1,4,6', '03:00');

        self::assertSame('2026-11-26 03:00 Thu', self::next($cadence, '2026-11-24 10:00'));
        self::assertSame('2026-11-28 03:00 Sat', self::next($cadence, '2026-11-26 03:00'));
        self::assertSame('2026-11-30 03:00 Mon', self::next($cadence, '2026-11-28 04:00'));
    }

    public function testMonthlyOnTheFirstRunsOnTheFirst(): void
    {
        $cadence = self::monthly('1', '05:00');

        self::assertSame('2026-12-01 05:00 Tue', self::next($cadence, '2026-11-17 09:00'));
        self::assertSame('2027-01-01 05:00 Fri', self::next($cadence, '2026-12-01 05:00'));
    }

    public function testMonthlyOnTheLastDayFollowsTheLengthOfEachMonth(): void
    {
        $cadence = self::monthly('last', '05:00');

        self::assertSame('2027-02-28 05:00 Sun', self::next($cadence, '2027-02-01 00:00'));
        self::assertSame('2028-02-29 05:00 Tue', self::next($cadence, '2028-02-01 00:00'));
        self::assertSame('2027-03-31 05:00 Wed', self::next($cadence, '2027-02-28 05:00'));
        self::assertSame('2026-12-31 05:00 Thu', self::next($cadence, '2026-11-30 06:00'));
    }

    public function testEveryThreeDaysCountsFromTheStartDateWhateverDayItIsAskedOn(): void
    {
        $cadence = new ScheduleCadence(3, ScheduleCadence::UNIT_DAYS, '01:00', null, '2026-01-01');

        // 2026-11-27 is 330 days after 2026-01-01, a multiple of three.
        self::assertSame('2026-11-27 01:00 Fri', self::next($cadence, '2026-11-26 12:00'));
        self::assertSame('2026-11-30 01:00 Mon', self::next($cadence, '2026-11-27 01:00'));
        self::assertSame('2026-11-30 01:00 Mon', self::next($cadence, '2026-11-28 23:59'));
        self::assertSame('2026-11-30 01:00 Mon', self::next($cadence, '2026-11-29 14:05'));
    }

    public function testAStartDateStillAheadIsTheFirstRun(): void
    {
        $cadence = new ScheduleCadence(5, ScheduleCadence::UNIT_DAYS, '02:00', null, '2026-12-15');

        self::assertSame('2026-12-15 02:00 Tue', self::next($cadence, '2026-11-27 10:00'));
    }

    public function testDailyWithAStartDateWaitsForIt(): void
    {
        $cadence = new ScheduleCadence(1, ScheduleCadence::UNIT_DAYS, '02:00', null, '2026-12-01');

        self::assertSame('2026-12-01 02:00 Tue', self::next($cadence, '2026-11-27 10:00'));
        self::assertSame('2026-12-03 02:00 Thu', self::next($cadence, '2026-12-02 02:00'));
    }

    public function testSpringForwardKeepsTheWeekdayAndMovesAMissingTimeByTheHour(): void
    {
        // 02:30 does not exist in Berlin on 2027-03-28, so that one run is at 03:30, and the
        // next Sunday is at 02:30 again.
        $cadence = self::weekly('7', '02:30');

        self::assertSame('2027-03-28 03:30 Sun', self::next($cadence, '2027-03-27 12:00', self::BERLIN));
        self::assertSame('2027-04-04 02:30 Sun', self::next($cadence, '2027-03-28 04:00', self::BERLIN));
    }

    public function testFallBackKeepsTheTimeOfDay(): void
    {
        $cadence = self::weekly('1', '00:30');

        self::assertSame('2026-10-26 00:30 Mon', self::next($cadence, '2026-10-20 12:00', self::BERLIN));
        self::assertSame('2026-11-02 00:30 Mon', self::next($cadence, '2026-10-26 00:30', self::BERLIN));
    }

    public function testTheDaysAreLocalDaysOfTheZoneTheyAreAskedIn(): void
    {
        $cadence = self::weekly('1', '00:30');

        self::assertSame('2026-11-30 00:30 Mon', self::next($cadence, '2026-11-24 10:00', 'Pacific/Auckland'));
        self::assertSame('2026-11-30 00:30 Mon', self::next($cadence, '2026-11-24 10:00', 'America/Los_Angeles'));
    }

    /**
     * Every answer against a slow walk over the days, from moments spread over two years and
     * through both daylight-saving changes.
     */
    #[DataProvider('calendarCadences')]
    public function testMatchesAWalkOverTheDays(ScheduleCadence $cadence, string $zone): void
    {
        $tz = new DateTimeZone($zone);
        $from = new DateTimeImmutable('2026-01-03 00:00:00', $tz);
        for ($step = 0; $step < 1500; $step++) {
            $from = $from->modify('+' . (7 * 60 + 13 * ($step % 11)) . ' minutes');
            if ($step % 3 === 0) {
                // Land exactly on the run time now and then, which has to give the next one. The
                // run is set from noon, as the rule sets it, because on the night the clocks fall
                // back its wall time comes twice and only one of the two moments is the run.
                $from = $from->setTime(12, 0)->setTime(...self::anchorParts($cadence));
            }
            self::assertSame(
                self::walk($cadence, $from)->format('Y-m-d H:i'),
                $cadence->nextDueAfter($from)->format('Y-m-d H:i'),
                'From ' . $from->format('Y-m-d H:i T'),
            );
        }
    }

    /** @return iterable<string, array{ScheduleCadence, string}> */
    public static function calendarCadences(): iterable
    {
        yield 'weekly Monday, UTC' => [self::weekly('1', '00:30'), 'UTC'];
        yield 'weekly three days, Berlin' => [self::weekly('2,5,7', '02:30'), self::BERLIN];
        yield 'monthly 28th, Berlin' => [self::monthly('28', '01:00'), self::BERLIN];
        yield 'monthly last day, New York' => [self::monthly('last', '23:45'), 'America/New_York'];
        yield 'every 3 days, Berlin' => [new ScheduleCadence(3, ScheduleCadence::UNIT_DAYS, '02:30', null, '2026-01-01'), self::BERLIN];
        yield 'every 9 days, Sydney' => [new ScheduleCadence(9, ScheduleCadence::UNIT_DAYS, '00:00', null, '2026-02-10'), 'Australia/Sydney'];
    }

    public function testRunDaysAreNormalizedForTheirUnit(): void
    {
        self::assertSame('1,3,7', ScheduleCadence::normalizeRunDays(ScheduleCadence::UNIT_WEEKS, '7, 3,1,3'));
        self::assertNull(ScheduleCadence::normalizeRunDays(ScheduleCadence::UNIT_WEEKS, '0,8'));
        self::assertNull(ScheduleCadence::normalizeRunDays(ScheduleCadence::UNIT_WEEKS, ''));
        self::assertSame('28', ScheduleCadence::normalizeRunDays(ScheduleCadence::UNIT_MONTHS, '28'));
        self::assertSame('last', ScheduleCadence::normalizeRunDays(ScheduleCadence::UNIT_MONTHS, 'last'));
        self::assertNull(ScheduleCadence::normalizeRunDays(ScheduleCadence::UNIT_MONTHS, '29'));
        self::assertNull(ScheduleCadence::normalizeRunDays(ScheduleCadence::UNIT_MONTHS, '0'));
        self::assertNull(ScheduleCadence::normalizeRunDays(ScheduleCadence::UNIT_DAYS, '1'));
    }

    public function testStartDatesAreReadOnlyAsRealDates(): void
    {
        self::assertSame('2026-01-01', ScheduleCadence::normalizeStartDate('2026-01-01'));
        self::assertNull(ScheduleCadence::normalizeStartDate('2026-02-30'));
        self::assertNull(ScheduleCadence::normalizeStartDate('01/01/2026'));
        self::assertNull(ScheduleCadence::normalizeStartDate(''));
        self::assertNull(ScheduleCadence::normalizeStartDate(null));
    }

    public function testDescriptionsNameTheDays(): void
    {
        self::assertSame('Every Monday at 00:30', self::weekly('1', '00:30')->describe());
        self::assertSame('Every Monday and Thursday at 03:00', self::weekly('4,1', '03:00')->describe());
        self::assertSame('Every Monday, Wednesday, and Friday at 03:00', self::weekly('1,3,5', '03:00')->describe());
        self::assertSame('Every day at 03:00', self::weekly('1,2,3,4,5,6,7', '03:00')->describe());
        self::assertSame('On the 1st of every month at 05:00', self::monthly('1', '05:00')->describe());
        self::assertSame('On the 22nd of every month at 05:00', self::monthly('22', '05:00')->describe());
        self::assertSame('On the last day of every month at 05:00', self::monthly('last', '05:00')->describe());
        self::assertSame('Every 3 days at 01:00', new ScheduleCadence(3, ScheduleCadence::UNIT_DAYS, '01:00', null, '2026-01-01')->describe());
    }

    public function testGapsBoundTheTimeBetweenRuns(): void
    {
        self::assertSame(7 * 1440, self::weekly('1', '00:30')->totalMinutes());
        self::assertSame(7 * 1440, self::weekly('1', '00:30')->longestGapMinutes());
        self::assertSame(1440, self::weekly('1,2,5', '00:30')->totalMinutes());
        self::assertSame(3 * 1440, self::weekly('1,2,5', '00:30')->longestGapMinutes());
        self::assertSame(28 * 1440, self::monthly('last', '00:30')->totalMinutes());
        self::assertSame(31 * 1440, self::monthly('last', '00:30')->longestGapMinutes());
        self::assertSame(3 * 1440, new ScheduleCadence(3, ScheduleCadence::UNIT_DAYS, '01:00')->longestGapMinutes());
    }

    public function testAWeeklyCadenceWithNoDayIsNotComplete(): void
    {
        self::assertFalse(new ScheduleCadence(1, ScheduleCadence::UNIT_WEEKS, '03:00')->isComplete());
        self::assertFalse(new ScheduleCadence(1, ScheduleCadence::UNIT_MONTHS, '03:00', '30')->isComplete());
        self::assertTrue(self::weekly('2', '03:00')->isComplete());
        self::assertTrue(new ScheduleCadence(2, ScheduleCadence::UNIT_HOURS, '00:15')->isComplete());
    }

    private static function weekly(string $days, string $time): ScheduleCadence
    {
        return new ScheduleCadence(1, ScheduleCadence::UNIT_WEEKS, $time, $days);
    }

    private static function monthly(string $day, string $time): ScheduleCadence
    {
        return new ScheduleCadence(1, ScheduleCadence::UNIT_MONTHS, $time, $day);
    }

    private static function next(ScheduleCadence $cadence, string $from, string $zone = 'UTC'): string
    {
        return $cadence->nextDueAfter(new DateTimeImmutable($from, new DateTimeZone($zone)))->format('Y-m-d H:i D');
    }

    /** @return array{int, int} */
    private static function anchorParts(ScheduleCadence $cadence): array
    {
        [$hours, $minutes] = explode(':', (string) $cadence->anchorTime);

        return [(int) $hours, (int) $minutes];
    }

    /** The slow answer: the first day on or after the day before `$from` that the rule takes. */
    private static function walk(ScheduleCadence $cadence, DateTimeImmutable $from): DateTimeImmutable
    {
        $day = $from->modify('-1 day');
        for ($i = 0; $i < 80; $i++, $day = $day->modify('+1 day')) {
            if (!self::takes($cadence, $day)) {
                continue;
            }
            $at = $day->setTime(12, 0)->setTime(...self::anchorParts($cadence));
            if ($at > $from) {
                return $at;
            }
        }
        self::fail('The walk found no run.');
    }

    private static function takes(ScheduleCadence $cadence, DateTimeImmutable $day): bool
    {
        $runDays = (string) $cadence->runDays;

        return match ($cadence->intervalUnit) {
            ScheduleCadence::UNIT_WEEKS => in_array($day->format('N'), explode(',', $runDays), true),
            ScheduleCadence::UNIT_MONTHS => $runDays === 'last' ? $day->format('j') === $day->format('t') : $day->format('j') === $runDays,
            default => $day->format('Y-m-d') >= (string) $cadence->startDate
                && intdiv(
                    (int) new DateTimeImmutable($day->format('Y-m-d'), new DateTimeZone('UTC'))->format('U')
                    - (int) new DateTimeImmutable((string) $cadence->startDate, new DateTimeZone('UTC'))->format('U'),
                    86400,
                ) % $cadence->intervalValue === 0,
        };
    }
}
