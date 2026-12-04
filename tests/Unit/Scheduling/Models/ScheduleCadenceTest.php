<?php

declare(strict_types=1);

namespace Tests\Unit\Scheduling\Models;

use App\Scheduling\Models\ScheduleCadence;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

final class ScheduleCadenceTest extends TestCase
{
    public function testMinutesCadenceIsAPureOffset(): void
    {
        $cadence = new ScheduleCadence(30, ScheduleCadence::UNIT_MINUTES);
        $from = new DateTimeImmutable('2026-07-08 10:00:00', new DateTimeZone('UTC'));

        self::assertSame('2026-07-08 10:30:00', $cadence->nextDueAfter($from)->format('Y-m-d H:i:s'));
    }

    public function testHoursCadenceIsAPureOffset(): void
    {
        $cadence = new ScheduleCadence(2, ScheduleCadence::UNIT_HOURS);
        $from = new DateTimeImmutable('2026-07-08 23:30:00', new DateTimeZone('UTC'));

        self::assertSame('2026-07-09 01:30:00', $cadence->nextDueAfter($from)->format('Y-m-d H:i:s'));
    }

    public function testHourlyCadenceWithAnchorAlignsToTopOfHourRegardlessOfSaveTime(): void
    {
        // Schedule was saved at :50 past the hour. Without an anchor this would
        // fire at :50 forever. With anchor '00:00' it must land on the hour.
        $cadence = new ScheduleCadence(1, ScheduleCadence::UNIT_HOURS, '00:00');
        $from = new DateTimeImmutable('2026-07-08 14:50:00', new DateTimeZone('UTC'));

        self::assertSame('2026-07-08 15:00:00', $cadence->nextDueAfter($from)->format('Y-m-d H:i:s'));
    }

    public function testMultiHourCadenceWithAnchorKeepsPhaseAcrossCalls(): void
    {
        $cadence = new ScheduleCadence(3, ScheduleCadence::UNIT_HOURS, '00:15');
        $from = new DateTimeImmutable('2026-07-08 14:20:00', new DateTimeZone('UTC'));

        $first = $cadence->nextDueAfter($from);
        self::assertSame('2026-07-08 17:15:00', $first->format('Y-m-d H:i:s'));

        $second = $cadence->nextDueAfter($first);
        self::assertSame('2026-07-08 20:15:00', $second->format('Y-m-d H:i:s'));
    }

    public function testMinutesCadenceWithAnchorAlignsToGrid(): void
    {
        // Every 15 minutes anchored at :00 should land on :00/:15/:30/:45,
        // never on the minute the schedule happened to be saved at.
        $cadence = new ScheduleCadence(15, ScheduleCadence::UNIT_MINUTES, '00:00');
        $from = new DateTimeImmutable('2026-07-08 14:07:00', new DateTimeZone('UTC'));

        self::assertSame('2026-07-08 14:15:00', $cadence->nextDueAfter($from)->format('Y-m-d H:i:s'));
    }

    public function testMinutesCadenceWithoutAnchorIsAPureOffset(): void
    {
        $cadence = new ScheduleCadence(15, ScheduleCadence::UNIT_MINUTES);
        $from = new DateTimeImmutable('2026-07-08 14:07:00', new DateTimeZone('UTC'));

        self::assertSame('2026-07-08 14:22:00', $cadence->nextDueAfter($from)->format('Y-m-d H:i:s'));
    }

    public function testDaysWithoutAnchorAddsWholeDays(): void
    {
        $cadence = new ScheduleCadence(3, ScheduleCadence::UNIT_DAYS);
        $from = new DateTimeImmutable('2026-07-08 09:15:00', new DateTimeZone('UTC'));

        self::assertSame('2026-07-11 09:15:00', $cadence->nextDueAfter($from)->format('Y-m-d H:i:s'));
    }

    public function testDailyAnchorLaterTodayFiresToday(): void
    {
        $cadence = new ScheduleCadence(1, ScheduleCadence::UNIT_DAYS, '02:00');
        // now is 01:30, anchor 02:00 is still ahead today.
        $from = new DateTimeImmutable('2026-07-08 01:30:00', new DateTimeZone('UTC'));

        self::assertSame('2026-07-08 02:00:00', $cadence->nextDueAfter($from)->format('Y-m-d H:i:s'));
    }

    public function testDailyAnchorAlreadyPassedFiresTomorrow(): void
    {
        $cadence = new ScheduleCadence(1, ScheduleCadence::UNIT_DAYS, '02:00');
        // now is just after the anchor. Next occurrence is tomorrow at the anchor.
        $from = new DateTimeImmutable('2026-07-08 02:00:05', new DateTimeZone('UTC'));

        self::assertSame('2026-07-09 02:00:00', $cadence->nextDueAfter($from)->format('Y-m-d H:i:s'));
    }

    public function testMultiDayAnchorSteppsByInterval(): void
    {
        $cadence = new ScheduleCadence(3, ScheduleCadence::UNIT_DAYS, '01:00');
        $from = new DateTimeImmutable('2026-07-08 01:00:05', new DateTimeZone('UTC'));

        self::assertSame('2026-07-11 01:00:00', $cadence->nextDueAfter($from)->format('Y-m-d H:i:s'));
    }

    /**
 * Catch-up-once: after a long outage, computing the next due time from "now"
 * yields exactly ONE upcoming occurrence. Never a backlog of missed slots.
 */
    public function testCatchUpProducesSingleOccurrenceAfterLongOutage(): void
    {
        $cadence = new ScheduleCadence(3, ScheduleCadence::UNIT_DAYS, '01:00');
        // Pretend the app was down for ~9 days; "now" is well past the old due time.
        $now = new DateTimeImmutable('2026-07-17 15:42:00', new DateTimeZone('UTC'));

        $next = $cadence->nextDueAfter($now);

        // The single next occurrence is strictly after now and at the anchor.
        self::assertGreaterThan($now, $next);
        self::assertSame('01:00', $next->format('H:i'));
        // And it is within one interval of now (not many intervals accumulated).
        self::assertLessThanOrEqual(
            $now->modify('+3 days')->getTimestamp(),
            $next->getTimestamp(),
        );
    }

    /**
 * An anchored daily cadence follows the wall clock across a DST transition:
 * consecutive occurrences stay at the same local time, even when the
 * spring-forward day is only 23 hours long.
 */
    public function testDailyAnchorFollowsWallClockAcrossDstSpringForward(): void
    {
        $tz = new DateTimeZone('America/New_York');
        $cadence = new ScheduleCadence(1, ScheduleCadence::UNIT_DAYS, '12:00');

        // Day before US spring-forward (2026-03-08).
        $from = new DateTimeImmutable('2026-03-07 15:00:00', $tz);
        $first = $cadence->nextDueAfter($from);
        self::assertSame('2026-03-08 12:00', $first->format('Y-m-d H:i'));

        $second = $cadence->nextDueAfter($first);
        self::assertSame('2026-03-09 12:00', $second->format('Y-m-d H:i'));
    }

    public function testNextDueUtcAfterIsCanonicalNaiveUtcAndInTheFuture(): void
    {
        $tz = new DateTimeZone('America/New_York');
        $cadence = new ScheduleCadence(1, ScheduleCadence::UNIT_DAYS, '02:00');
        $from = new DateTimeImmutable('2026-07-08 20:00:00', $tz);

        $utc = $cadence->nextDueUtcAfter($from);

        // Canonical DbClock format, no timezone marker.
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $utc);
        // 02:00 America/New_York (EDT, -4) is 06:00 UTC the next day.
        self::assertSame('2026-07-09 06:00:00', $utc);
    }

    public function testNormalizeAnchorTime(): void
    {
        self::assertSame('02:00', ScheduleCadence::normalizeAnchorTime('2:00'));
        self::assertSame('23:59', ScheduleCadence::normalizeAnchorTime('23:59'));
        self::assertNull(ScheduleCadence::normalizeAnchorTime(null));
        self::assertNull(ScheduleCadence::normalizeAnchorTime(''));
        self::assertNull(ScheduleCadence::normalizeAnchorTime('24:00'));
        self::assertNull(ScheduleCadence::normalizeAnchorTime('12:60'));
        self::assertNull(ScheduleCadence::normalizeAnchorTime('noon'));
    }

    public function testInvalidIntervalValueIsClampedToOne(): void
    {
        $cadence = new ScheduleCadence(0, ScheduleCadence::UNIT_DAYS);
        $from = new DateTimeImmutable('2026-07-08 09:00:00', new DateTimeZone('UTC'));

        self::assertSame('2026-07-09 09:00:00', $cadence->nextDueAfter($from)->format('Y-m-d H:i:s'));
    }

    public function testDescribe(): void
    {
        self::assertSame('Every 30 minutes', (new ScheduleCadence(30, ScheduleCadence::UNIT_MINUTES))->describe());
        self::assertSame('Every minute', (new ScheduleCadence(1, ScheduleCadence::UNIT_MINUTES))->describe());
        self::assertSame('Hourly', (new ScheduleCadence(1, ScheduleCadence::UNIT_HOURS))->describe());
        self::assertSame('Every 2 hours', (new ScheduleCadence(2, ScheduleCadence::UNIT_HOURS))->describe());
        self::assertSame('Daily', (new ScheduleCadence(1, ScheduleCadence::UNIT_DAYS))->describe());
        self::assertSame('Daily at 02:00', (new ScheduleCadence(1, ScheduleCadence::UNIT_DAYS, '02:00'))->describe());
        self::assertSame('Every 3 days at 01:00', (new ScheduleCadence(3, ScheduleCadence::UNIT_DAYS, '01:00'))->describe());
        self::assertSame('Every 15 minutes at :05', (new ScheduleCadence(15, ScheduleCadence::UNIT_MINUTES, '00:05'))->describe());
    }

    public function testDescribeIntervalLeavesTheAnchorOut(): void
    {
        self::assertSame('Every 3 days', (new ScheduleCadence(3, ScheduleCadence::UNIT_DAYS, '01:00'))->describeInterval());
        self::assertSame('Daily', (new ScheduleCadence(1, ScheduleCadence::UNIT_DAYS, '06:00'))->describeInterval());
        self::assertSame('Every 15 minutes', (new ScheduleCadence(15, ScheduleCadence::UNIT_MINUTES, '00:05'))->describeInterval());
        self::assertSame('Hourly', (new ScheduleCadence(1, ScheduleCadence::UNIT_HOURS, '00:30'))->describeInterval());
        self::assertSame('Every 2 hours', (new ScheduleCadence(2, ScheduleCadence::UNIT_HOURS))->describeInterval());
        self::assertSame('Every minute', (new ScheduleCadence(0, ScheduleCadence::UNIT_MINUTES))->describeInterval());
    }
    /**
 * A ZERO OR NEGATIVE INTERVAL MUST FLOOR AT ONE, AND THE FLOOR IS THE ONLY THING
 * BETWEEN A BAD ROW AND A FIRING STORM.
 *
 * `interval_value` is an integer column, and a 0 reaches here from a hand-edited row,
 * a restored database written by an older build, or an API caller. With the floor at
 * 0 the offset arm returns `$from` unchanged. A schedule that is due at every tick,
 * forever, launching the same task twice a minute. And the ANCHORED arm is worse:
 * `while ($candidate <= $from) $candidate = $candidate->modify('+0 minutes')` never
 * terminates, and the background runner stops running anything at all.
 *
 * Kills `ScheduleCadence.php:130:DecrementInteger`.
 */
    public function testAZeroIntervalStillAdvancesByOneUnit(): void
    {
        $from = new DateTimeImmutable('2026-07-08 10:00:00', new DateTimeZone('UTC'));

        self::assertSame(
            '2026-07-08 10:01:00',
            (new ScheduleCadence(0, ScheduleCadence::UNIT_MINUTES))->nextDueAfter($from)->format('Y-m-d H:i:s'),
        );
        self::assertSame(
            '2026-07-09 10:00:00',
            (new ScheduleCadence(-5, ScheduleCadence::UNIT_DAYS))->nextDueAfter($from)->format('Y-m-d H:i:s'),
        );
    }

    /**
 * The anchor pattern is anchored at both ends, so `12:30` has to be the WHOLE value.
 * Without the caret, `not-a-time 12:30` parses; without the dollar, `12:30 UTC` does.
 * Either way a value the Schedules form would have refused is accepted, and the
 * cadence silently realigns itself to a time nobody typed.
 *
 * Kills `ScheduleCadence.php:69:PregMatchRemoveCaret` and `:69:PregMatchRemoveDollar`.
 */
    public function testAnAnchorTimeMustBeTheWholeValue(): void
    {
        self::assertNull(ScheduleCadence::normalizeAnchorTime('at 12:30'));
        self::assertNull(ScheduleCadence::normalizeAnchorTime('12:30 UTC'));
        self::assertSame('12:30', ScheduleCadence::normalizeAnchorTime('12:30'));
    }

    /**
 * ...and surrounding whitespace is trimmed rather than making the anchor invalid: a
 * value typed with a trailing space would otherwise fall back to "no anchor", which
 * turns "every day at 02:00" into "every day, whenever it was last saved".
 *
 * Kills `ScheduleCadence.php:65:UnwrapTrim`.
 */
    public function testAPaddedAnchorTimeIsStillAnAnchor(): void
    {
        self::assertSame('02:00', ScheduleCadence::normalizeAnchorTime("  02:00\t"));
    }

    /**
 * The same floor in the label the Schedules page shows. `describe()` keeps its own
 * copy of `max(1, ...)`, so a row the arithmetic correctly reads as "every minute"
 * would still be described to the user as "Every 0 minutes". Which reads as a
 * schedule that never runs, next to one firing constantly.
 *
 * Kills `ScheduleCadence.php:130:DecrementInteger`.
 */
    public function testAZeroIntervalIsDescribedWithItsFlooredValue(): void
    {
        self::assertSame('Every minute', (new ScheduleCadence(0, ScheduleCadence::UNIT_MINUTES))->describe());
        self::assertSame('Daily', (new ScheduleCadence(0, ScheduleCadence::UNIT_DAYS))->describe());
    }

    /**
 * Two cadences are compared by length rather than by the number typed, which is what
 * lets one floor cover all three units. Reading the interval alone makes "every 5 days"
 * shorter than "every 15 minutes".
 */
    public function testTheCadenceLengthIsMeasuredInMinutes(): void
    {
        self::assertSame(5, (new ScheduleCadence(5, ScheduleCadence::UNIT_MINUTES))->totalMinutes());
        self::assertSame(120, (new ScheduleCadence(2, ScheduleCadence::UNIT_HOURS))->totalMinutes());
        self::assertSame(7200, (new ScheduleCadence(5, ScheduleCadence::UNIT_DAYS))->totalMinutes());
    }

    /**
 * The same floor the rest of the class applies, so a stored zero reads as one minute
 * rather than as a cadence of no length, which would clear any minimum.
 */
    public function testAZeroIntervalMeasuresAsItsFlooredValue(): void
    {
        self::assertSame(1, (new ScheduleCadence(0, ScheduleCadence::UNIT_MINUTES))->totalMinutes());
        self::assertSame(1440, (new ScheduleCadence(0, ScheduleCadence::UNIT_DAYS))->totalMinutes());
    }


    /** Verifies normalization of a single-digit anchor hour. */
    public function testAnchorCaptureHandlesTheWholeSingleDigitHour(): void
    {
        self::assertSame('09:45', ScheduleCadence::normalizeAnchorTime('9:45'));
    }

}
