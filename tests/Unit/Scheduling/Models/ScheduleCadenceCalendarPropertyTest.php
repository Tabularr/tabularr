<?php

declare(strict_types=1);

namespace Tests\Unit\Scheduling\Models;

use App\Scheduling\Models\ScheduleCadence;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The next run of a weekly, monthly, or every-N-days schedule is compared against a slow answer
 * that walks the calendar one day at a time, for instants all over two years and for every
 * half hour of the nights the clocks change, in time zones that change at 02:00, at 03:00, at
 * midnight, and by half an hour.
 *
 * The slow answer builds each run from its local date and time, which PHP reads as the time after
 * the gap for a time the clocks skip. On the night the clocks fall back a wall time comes twice,
 * and either of the two is the run, so the two answers are compared by their local date and
 * time, and the run after the next one must fall on a later date, which is what keeps a schedule
 * from running at both.
 */
final class ScheduleCadenceCalendarPropertyTest extends TestCase
{
    private const array ZONES = ['America/Los_Angeles', 'Europe/Berlin', 'Africa/Cairo', 'Australia/Lord_Howe', 'America/Santiago', 'UTC'];

    private const array TIMES = ['00:00', '00:30', '01:30', '02:00', '02:30', '03:00', '23:59'];

    /** @return iterable<string, array{ScheduleCadence}> */
    public static function cadences(): iterable
    {
        foreach (self::TIMES as $time) {
            foreach (['1', '7', '1,4', '2,3,6', '1,2,3,4,5,6,7'] as $weekdays) {
                yield "weekly on $weekdays at $time" => [new ScheduleCadence(1, ScheduleCadence::UNIT_WEEKS, $time, $weekdays)];
            }
            foreach (['1', '15', '28', ScheduleCadence::LAST_DAY] as $day) {
                yield "monthly on $day at $time" => [new ScheduleCadence(1, ScheduleCadence::UNIT_MONTHS, $time, $day)];
            }
            foreach ([[1, '2026-01-01'], [3, '2026-01-01'], [7, '2027-02-28'], [30, '2028-02-29'], [3, '2028-03-01']] as [$step, $start]) {
                yield "every $step days from $start at $time" => [new ScheduleCadence($step, ScheduleCadence::UNIT_DAYS, $time, null, $start)];
            }
        }
    }

    #[DataProvider('cadences')]
    public function testTheNextRunIsTheFirstOfTheCadencesOwnDaysAfterTheMoment(ScheduleCadence $cadence): void
    {
        mt_srand(20261128);
        foreach (self::ZONES as $zoneName) {
            $zone = new DateTimeZone($zoneName);
            foreach (self::moments($zone) as $from) {
                $actual = $cadence->nextDueAfter($from);
                $where = sprintf('%s in %s after %s', $cadence->describe(), $zoneName, $from->format('Y-m-d H:i:s T (U)'));

                self::assertContains($actual->format('Y-m-d H:i:s'), self::slowNextRuns($cadence, $from), $where);
                self::assertGreaterThan($from->getTimestamp(), $actual->getTimestamp(), $where);
                self::assertTrue($cadence->isOccurrence($actual), 'The next run is one of the runs of the cadence: ' . $where);
                self::assertGreaterThan($actual->format('Y-m-d'), $cadence->nextDueAfter($actual)->format('Y-m-d'), 'The run after it falls on a later date: ' . $where);
            }
        }
    }

    /**
     * Instants spread over 2026 and 2027, every half hour for two days around each change of the
     * zone's clock in those years, and the turn of each February to 2028, a leap year.
     *
     * @return list<DateTimeImmutable>
     */
    private static function moments(DateTimeZone $zone): array
    {
        $moments = [];
        $begin = (new DateTimeImmutable('2026-01-01 00:00:00', $zone))->getTimestamp();
        $end = (new DateTimeImmutable('2027-12-31 00:00:00', $zone))->getTimestamp();
        for ($i = 0; $i < 25; $i++) {
            $moments[] = (new DateTimeImmutable('@' . mt_rand($begin, $end)))->setTimezone($zone);
        }
        foreach ($zone->getTransitions($begin, $end) as $index => $transition) {
            if ($index === 0) {
                continue;
            }
            for ($offset = -26 * 3600; $offset <= 26 * 3600; $offset += 1800) {
                $moments[] = (new DateTimeImmutable('@' . ($transition['ts'] + $offset)))->setTimezone($zone);
            }
            // One second to either side of the change, of the half hour after it, and of the hour after it.
            foreach ([-1, 0, 1, 1799, 1800, 1801, 3599, 3600, 3601] as $offset) {
                $moments[] = (new DateTimeImmutable('@' . ($transition['ts'] + $offset)))->setTimezone($zone);
            }
        }
        foreach ([2026, 2027, 2028] as $year) {
            foreach (['-02-27 23:59:59', '-02-28 00:30:00', '-02-28 23:59:59', '-03-01 00:00:00', '-01-31 12:00:00', '-12-31 23:59:59'] as $at) {
                $moments[] = new DateTimeImmutable($year . $at, $zone);
            }
        }

        return $moments;
    }

    /**
     * The first run after `$from` as its local date and time, found by trying each calendar day in
     * turn. A wall time that comes twice on its night gives two answers when `$from` lies between
     * the two moments, one for each moment the run may be counted at.
     *
     * @return list<string>
     */
    private static function slowNextRuns(ScheduleCadence $cadence, DateTimeImmutable $from): array
    {
        $zone = $from->getTimezone();
        $utc = new DateTimeZone('UTC');
        $day = new DateTimeImmutable($from->format('Y-m-d') . ' 00:00:00', $utc);
        $startDay = $cadence->startDate === null ? null : new DateTimeImmutable($cadence->startDate . ' 00:00:00', $utc);
        $answers = [];
        for ($tried = 0; $tried < 900; $tried++, $day = $day->modify('+1 day')) {
            $isRunDay = match ($cadence->intervalUnit) {
                ScheduleCadence::UNIT_WEEKS => in_array((int) $day->format('N'), $cadence->weekdays(), true),
                ScheduleCadence::UNIT_MONTHS => $cadence->runDays === ScheduleCadence::LAST_DAY
                    ? $day->format('j') === $day->format('t')
                    : $day->format('j') === $cadence->runDays,
                default => $startDay !== null && $day >= $startDay
                    && intdiv($day->getTimestamp() - $startDay->getTimestamp(), 86400) % $cadence->intervalValue === 0,
            };
            if (!$isRunDay) {
                continue;
            }
            $wall = $day->format('Y-m-d') . ' ' . $cadence->anchorTime . ':00';
            $run = new DateTimeImmutable($wall, $zone);
            // Every moment of that night that shows the same wall time, which is one, or two on the night the clocks fall back.
            $moments = [$run->getTimestamp()];
            foreach ([-3600, -1800, 1800, 3600] as $shift) {
                $other = $run->setTimestamp($run->getTimestamp() + $shift);
                if ($other->format('Y-m-d H:i:s') === $run->format('Y-m-d H:i:s')) {
                    $moments[] = $other->getTimestamp();
                }
            }
            if (max($moments) <= $from->getTimestamp()) {
                continue;
            }
            $answers[] = $run->format('Y-m-d H:i:s');
            if (min($moments) > $from->getTimestamp()) {
                return $answers;
            }
        }

        self::fail('The slow answer found no run day.');
    }
}
