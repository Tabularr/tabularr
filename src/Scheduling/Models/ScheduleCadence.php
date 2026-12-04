<?php

declare(strict_types=1);

namespace App\Scheduling\Models;

use App\Core\Utils\DbClock;
use DateTimeImmutable;
use DateTimeZone;

/**
 * The single implementation of a schedule's next-occurrence math.
 *
 * A cadence repeats by minutes, hours, or days, or it runs weekly on the weekdays in
 * {@see $runDays}, or monthly on the day of the month in {@see $runDays}, always at the
 * wall-clock HH:MM in {@see $anchorTime}.
 *
 * A minutes or hours cadence aligns to the anchor's minute past the hour at every step, and the
 * anchor's hour is ignored, because a repeating minute or hour cadence has no single hour of day.
 * "Every 15 minutes at :00" lands on :00, :15, :30, and :45 rather than on the minute it was saved.
 *
 * A weekly, monthly, or days cadence is a calendar: its runs fall on fixed local days of the
 * zone the reference instant carries, so the moment the next run is worked out from never
 * moves them. A days cadence counts its days from {@see $startDate}, and runs on that date and
 * every intervalValue days after it. A made-up run at 14:05 on a Wednesday, a restart, a saved
 * time zone, or a new Automatic day count therefore leaves a schedule on its own days.
 *
 * Two shapes from before the calendar keep the arithmetic they had, because nothing else can
 * be read from them: a days cadence without an anchor adds whole days to the reference instant,
 * which a connection's own tag sync uses, and a days cadence with an anchor but no start date
 * counts from the reference day. {@see \App\Scheduling\ScheduleSeeder} gives every anchored days
 * row a start date the first time it runs, so the second shape lasts only until then.
 *
 * The catch-up-once behavior lives here as well. {@see nextDueAfter()} is called with the current
 * instant, and the answer is the earliest occurrence strictly after it, so an outage of several
 * occurrences produces one catch-up run rather than a backlog. Three days of downtime yields one
 * backup rather than three.
 *
 * A run follows the wall clock across a daylight-saving change, so a 00:30 run stays at 00:30.
 * A time the clocks skip on the night they spring forward, such as 02:30, runs an hour later
 * that one night.
 */
final readonly class ScheduleCadence
{
    public const string UNIT_MINUTES = 'minutes';
    public const string UNIT_HOURS = 'hours';
    public const string UNIT_DAYS = 'days';
    public const string UNIT_WEEKS = 'weeks';
    public const string UNIT_MONTHS = 'months';

    /** The monthly run day that means the last day of each month. */
    public const string LAST_DAY = 'last';

    /** The highest day of the month a monthly cadence may name, because every month has it. */
    public const int LAST_NUMBERED_DAY = 28;

    /** The weekday names, keyed by ISO-8601 number from Monday as 1 to Sunday as 7. */
    public const array WEEKDAYS = [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'];

    /**
     * @param string|null $runDays   The weekdays of a weekly cadence as ISO numbers such as "1,4",
     *                               or the day of a monthly one, "1" to "28" or "last". It is null
     *                               for every other unit.
     * @param string|null $startDate The local date a days cadence counts from, as YYYY-MM-DD.
     */
    public function __construct(
        public int     $intervalValue,
        public string  $intervalUnit,
        public ?string $anchorTime = null,
        public ?string $runDays = null,
        public ?string $startDate = null,
    ) {}

    /** Whether $unit is one of the supported units. */
    public static function isValidUnit(string $unit): bool
    {
        return in_array($unit, [self::UNIT_MINUTES, self::UNIT_HOURS, self::UNIT_DAYS, self::UNIT_WEEKS, self::UNIT_MONTHS], true);
    }

    /** Whether $unit is a calendar unit whose runs fall on named days. */
    public static function isCalendarUnit(string $unit): bool
    {
        return $unit === self::UNIT_WEEKS || $unit === self::UNIT_MONTHS;
    }

    /**
     * Normalize a raw anchor value to the canonical 'HH:MM', or null when it is absent or
     * malformed. It accepts 'H:MM' and 'HH:MM' with hours from 00 to 23 and minutes from 00
     * to 59.
     */
    public static function normalizeAnchorTime(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        $raw = trim($raw);
        if ($raw === '') {
            return null;
        }
        if (preg_match('/^(\d{1,2}):(\d{2})$/', $raw, $m) !== 1) {
            return null;
        }
        $hours = (int) $m[1];
        $minutes = (int) $m[2];
        if ($hours > 23 || $minutes > 59) {
            return null;
        }
        return sprintf('%02d:%02d', $hours, $minutes);
    }

    /**
     * The canonical run days for $unit, or null when $unit takes none or $raw names none it
     * accepts. A weekly cadence takes ISO weekday numbers from 1 to 7, sorted and without
     * repeats, and a monthly one takes one day from 1 to {@see LAST_NUMBERED_DAY} or
     * {@see LAST_DAY}.
     */
    public static function normalizeRunDays(string $unit, ?string $raw): ?string
    {
        $raw = trim((string) $raw);
        if ($unit === self::UNIT_MONTHS) {
            if ($raw === self::LAST_DAY) {
                return self::LAST_DAY;
            }
            $day = preg_match('/^\d{1,2}$/', $raw) === 1 ? (int) $raw : 0;

            return $day >= 1 && $day <= self::LAST_NUMBERED_DAY ? (string) $day : null;
        }
        if ($unit !== self::UNIT_WEEKS) {
            return null;
        }
        $days = [];
        foreach (explode(',', $raw) as $part) {
            $part = trim($part);
            if (preg_match('/^[1-7]$/', $part) === 1) {
                $days[(int) $part] = true;
            }
        }
        if ($days === []) {
            return null;
        }
        ksort($days);

        return implode(',', array_keys($days));
    }

    /** The canonical YYYY-MM-DD form of a real calendar date, or null. */
    public static function normalizeStartDate(?string $raw): ?string
    {
        $raw = trim((string) $raw);
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $raw, $m) !== 1 || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }

        return $raw;
    }

    /**
     * Whether the cadence names everything its unit needs, so a weekly cadence names a weekday
     * and a monthly one a day. A save refuses an incomplete one.
     */
    public function isComplete(): bool
    {
        return !self::isCalendarUnit($this->intervalUnit) || self::normalizeRunDays($this->intervalUnit, $this->runDays) !== null;
    }

    /** This cadence counting its days from $startDate, which is how a days cadence is pinned. */
    public function withStartDate(?string $startDate): self
    {
        return new self($this->intervalValue, $this->intervalUnit, $this->anchorTime, $this->runDays, self::normalizeStartDate($startDate));
    }

    /**
     * A days cadence of $days at this cadence's time and start date, which is what an Automatic
     * interval becomes when it is worked out.
     */
    public function withDayCount(int $days): self
    {
        return new self(max(1, $days), self::UNIT_DAYS, $this->anchorTime, null, $this->startDate);
    }

    /**
     * The shortest time between two runs in whole minutes, which is how one cadence is compared
     * against another and against the configured floor.
     *
     * A day counts as 1,440 minutes. The two disagree across a daylight-saving change, where a
     * calendar cadence follows the wall clock, and that hour does not matter to a comparison of
     * intervals. A weekly cadence counts the closest two of its weekdays, and a monthly one the
     * shortest month.
     */
    public function totalMinutes(): int
    {
        return $this->gapMinutes(shortest: true);
    }

    /**
     * The longest time between two runs in whole minutes, which bounds how far ahead a due time
     * can lie: the widest gap between a weekly cadence's weekdays, and 31 days for a monthly one.
     */
    public function longestGapMinutes(): int
    {
        return $this->gapMinutes(shortest: false);
    }

    private function gapMinutes(bool $shortest): int
    {
        $step = max(1, $this->intervalValue);

        return match ($this->intervalUnit) {
            self::UNIT_MINUTES => $step,
            self::UNIT_HOURS => $step * 60,
            self::UNIT_WEEKS => $this->weekdayGapDays($shortest) * 1440,
            self::UNIT_MONTHS => ($shortest ? 28 : 31) * 1440,
            default => $step * 1440,
        };
    }

    /** The shortest or longest number of days from one of the weekdays to the next. */
    private function weekdayGapDays(bool $shortest): int
    {
        $days = $this->weekdays();
        if (count($days) < 2) {
            return 7;
        }
        $gaps = [];
        foreach ($days as $i => $day) {
            $gaps[] = (($days[$i + 1] ?? $days[0] + 7) - $day);
        }

        return $shortest ? min($gaps) : max($gaps);
    }

    /**
     * The ISO weekday numbers of a weekly cadence, from Monday as 1.
     *
     * @return list<int>
     */
    public function weekdays(): array
    {
        $days = self::normalizeRunDays(self::UNIT_WEEKS, $this->runDays);

        return $days === null ? [] : array_map('intval', explode(',', $days));
    }

    /**
     * The earliest occurrence strictly after $from, in $from's timezone.
     *
     * A minutes or hours cadence steps from this hour at the anchor minute, or adds the interval
     * to $from when it has no anchor. A weekly, monthly, or days cadence takes the first of its
     * own days, at the anchor time, that is later than $from.
     */
    public function nextDueAfter(DateTimeImmutable $from): DateTimeImmutable
    {
        $step = max(1, $this->intervalValue);
        $anchor = self::normalizeAnchorTime($this->anchorTime);

        if ($this->intervalUnit === self::UNIT_MINUTES || $this->intervalUnit === self::UNIT_HOURS) {
            if ($anchor === null) {
                return $from->modify("+{$step} {$this->intervalUnit}");
            }
            [, $minutes] = array_map('intval', explode(':', $anchor));
            $candidate = $from->setTime((int) $from->format('H'), $minutes, 0);
            while ($candidate <= $from) {
                $candidate = $candidate->modify("+{$step} {$this->intervalUnit}");
            }
            return $candidate;
        }

        $runDays = self::normalizeRunDays($this->intervalUnit, $this->runDays);
        if ($runDays !== null) {
            [$hours, $minutes] = array_map('intval', explode(':', $anchor ?? '00:00'));

            return $this->intervalUnit === self::UNIT_WEEKS
                ? self::nextWeekday($from, $this->weekdays(), $hours, $minutes)
                : self::nextMonthDay($from, $runDays, $hours, $minutes);
        }
        if (self::isCalendarUnit($this->intervalUnit)) {
            // A weekly or monthly cadence that names no day cannot be saved. One read from a
            // damaged row runs a week or a month from now rather than never.
            $step = $this->intervalUnit === self::UNIT_WEEKS ? 7 : 30;
        }

        if ($anchor === null) {
            return $from->modify("+{$step} days");
        }
        [$hours, $minutes] = array_map('intval', explode(':', $anchor));
        $startDate = self::normalizeStartDate($this->startDate);
        if ($startDate !== null && !self::isCalendarUnit($this->intervalUnit)) {
            return self::nextCountedDay($from, $startDate, $step, $hours, $minutes);
        }
        $candidate = $from->setTime($hours, $minutes, 0);
        while ($candidate <= $from) {
            $candidate = $candidate->modify("+{$step} days");
        }
        return $candidate;
    }

    /** @param list<int> $weekdays */
    private static function nextWeekday(DateTimeImmutable $from, array $weekdays, int $hours, int $minutes): DateTimeImmutable
    {
        // Eight days covers a run later today and one on the same weekday next week.
        for ($offset = 0; $offset <= 7; $offset++) {
            $day = self::localDay($from, $offset);
            if (!in_array((int) $day->format('N'), $weekdays, true)) {
                continue;
            }
            $candidate = $day->setTime($hours, $minutes, 0);
            if ($candidate > $from) {
                return $candidate;
            }
        }

        return self::localDay($from, 7)->setTime($hours, $minutes, 0);
    }

    private static function nextMonthDay(DateTimeImmutable $from, string $runDay, int $hours, int $minutes): DateTimeImmutable
    {
        $year = (int) $from->format('Y');
        $month = (int) $from->format('n');
        $noon = $from->setTime(12, 0, 0);
        for ($offset = 0; $offset <= 1; $offset++) {
            $candidate = self::monthDayAtNoon($noon, $year, $month + $offset, $runDay)->setTime($hours, $minutes, 0);
            if ($candidate > $from) {
                return $candidate;
            }
        }

        return self::monthDayAtNoon($noon, $year, $month + 2, $runDay)->setTime($hours, $minutes, 0);
    }

    /** Noon of the run day of a month, which may be past December and then counts into the next year. */
    private static function monthDayAtNoon(DateTimeImmutable $noon, int $year, int $month, string $runDay): DateTimeImmutable
    {
        $first = $noon->setDate($year, $month, 1);

        return $first->setDate((int) $first->format('Y'), (int) $first->format('n'), $runDay === self::LAST_DAY ? (int) $first->format('t') : (int) $runDay);
    }

    /** The first day on or after $startDate, a whole number of $step days after it, whose run is later than $from. */
    private static function nextCountedDay(DateTimeImmutable $from, string $startDate, int $step, int $hours, int $minutes): DateTimeImmutable
    {
        $fromDay = self::dayNumber($from->format('Y-m-d'));
        $startDay = self::dayNumber($startDate);
        $day = max($fromDay, $startDay);
        $behind = ($day - $startDay) % $step;
        if ($behind !== 0) {
            $day += $step - $behind;
        }
        $candidate = self::localDay($from, $day - $fromDay)->setTime($hours, $minutes, 0);
        if ($candidate <= $from) {
            $candidate = self::localDay($from, $day - $fromDay + $step)->setTime($hours, $minutes, 0);
        }

        return $candidate;
    }

    /**
     * The local day $offset days from $from's, at noon, so the date arithmetic never crosses a
     * daylight-saving gap at midnight.
     *
     * Every run is set from the noon of its own day, which makes it one fixed moment whatever
     * $from is. The night the clocks fall back has a wall time such as 02:30 twice, an hour apart,
     * and a run set from noon is always the same one of the two, so a schedule cannot run at
     * both, and a run that has not come yet is never taken for one that has.
     */
    private static function localDay(DateTimeImmutable $from, int $offset): DateTimeImmutable
    {
        $noon = $from->setTime(12, 0, 0);

        return $offset === 0 ? $noon : $noon->modify(($offset > 0 ? '+' : '') . $offset . ' days');
    }

    /** A calendar date as a count of days, which the zone's offset cannot change. */
    private static function dayNumber(string $date): int
    {
        return intdiv((int) new DateTimeImmutable($date . ' 00:00:00', new DateTimeZone('UTC'))->format('U'), 86400);
    }

    /**
     * The next due time as a canonical naive-UTC string in the DbClock format, ready to
     * persist. $from must be now, in the application timezone.
     */
    public function nextDueUtcAfter(DateTimeImmutable $from): string
    {
        return DbClock::fromTimestamp($this->nextDueAfter($from)->getTimestamp());
    }

    /**
     * Whether $at is one of this cadence's own runs, which a due time that a made-up run or an
     * upgrade moved is not.
     */
    public function isOccurrence(DateTimeImmutable $at): bool
    {
        // One second earlier by the count of seconds, because `modify('-1 second')` lands an hour
        // late when $at is the first moment after an hour the clocks skip.
        return $this->nextDueAfter($at->setTimestamp($at->getTimestamp() - 1))->getTimestamp() === $at->getTimestamp();
    }

    /** The cadence written for the UI, such as "Every 3 days at 01:00" or "Every Monday at 00:30". */
    public function describe(): string
    {
        $base = $this->describeInterval();
        $anchor = self::normalizeAnchorTime($this->anchorTime);
        if ($anchor === null) {
            return $base;
        }
        if ($this->intervalUnit === self::UNIT_MINUTES || $this->intervalUnit === self::UNIT_HOURS) {
            [, $anchorMinutes] = explode(':', $anchor);

            return "{$base} at :{$anchorMinutes}";
        }

        return "{$base} at {$anchor}";
    }

    /**
     * How often the cadence fires, without its time, such as "Every 3 days", "Daily",
     * "Every Monday and Thursday", or "On the 1st of every month".
     */
    public function describeInterval(): string
    {
        $step = max(1, $this->intervalValue);
        $isMinutes = $this->intervalUnit === self::UNIT_MINUTES;
        $runDays = self::normalizeRunDays($this->intervalUnit, $this->runDays);

        return match (true) {
            $isMinutes && $step === 1 => 'Every minute',
            $isMinutes => "Every {$step} minutes",
            $this->intervalUnit === self::UNIT_HOURS && $step === 1 => 'Hourly',
            $this->intervalUnit === self::UNIT_HOURS => "Every {$step} hours",
            $this->intervalUnit === self::UNIT_WEEKS => $runDays === null ? 'Weekly' : self::describeWeekdays($this->weekdays()),
            $this->intervalUnit === self::UNIT_MONTHS => $runDays === null ? 'Monthly' : 'On the ' . self::monthDayLabel($runDays) . ' of every month',
            $step === 1 => 'Daily',
            default => "Every {$step} days",
        };
    }

    /** "the 1st", "the 22nd", or "the last day", for a monthly run day. */
    public static function monthDayLabel(string $runDay): string
    {
        if ($runDay === self::LAST_DAY) {
            return 'last day';
        }
        $day = (int) $runDay;
        $suffix = match (true) {
            $day % 100 >= 11 && $day % 100 <= 13 => 'th',
            $day % 10 === 1 => 'st',
            $day % 10 === 2 => 'nd',
            $day % 10 === 3 => 'rd',
            default => 'th',
        };

        return $day . $suffix;
    }

    /** @param list<int> $weekdays */
    private static function describeWeekdays(array $weekdays): string
    {
        if (count($weekdays) === 7) {
            return 'Every day';
        }
        $names = array_map(static fn(int $day): string => self::WEEKDAYS[$day], $weekdays);
        $last = array_pop($names);

        return 'Every ' . match (count($names)) {
            0 => $last,
            1 => $names[0] . ' and ' . $last,
            default => implode(', ', $names) . ', and ' . $last,
        };
    }
}
