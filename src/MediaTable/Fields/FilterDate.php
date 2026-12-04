<?php

declare(strict_types=1);

namespace App\MediaTable\Fields;

/**
 * A date with no time, read as the whole days it names in its time zone: one day, a month, or a
 * year.
 *
 * The filter compiler and the style evaluator compare through it, so both hold it to the same
 * seconds. It ends where the day after it starts, so a day is 23 or 25 hours where the clocks
 * change. A stored bare date has no zone, so it is compared by its text.
 */
final readonly class FilterDate
{
    /** A stored value that is a date and nothing more, as SQLite's GLOB matches it. */
    public const string BARE_DATE_GLOB = '[0-9][0-9][0-9][0-9]-[0-9][0-9]-[0-9][0-9]';

    /** The last second a date of four digits can hold, past which its text no longer sorts. */
    public const int LAST_SECOND = 253402300799;

    /**
     * @param int $from The first second.
     * @param int $before The first second after it.
     * @param string $day The first day as `Y-m-d`.
     * @param string $nextDay The first day after it as `Y-m-d`.
     */
    private function __construct(
        public int $from,
        public int $before,
        public string $day,
        public string $nextDay,
    ) {}

    /**
     * The day, the month, or the year that starts on an instant's day, in the instant's own time
     * zone.
     *
     * @param 'day'|'month'|'year' $unit
     */
    public static function from(\DateTimeImmutable $instant, string $unit): self
    {
        $first = $instant->setTime(0, 0);
        $next = $instant->setTime(12, 0)->modify('+1 ' . $unit)->setTime(0, 0);

        return new self(
            $first->getTimestamp(),
            min($next->getTimestamp(), self::LAST_SECOND),
            $first->format('Y-m-d'),
            (int) $next->format('Y') > 9999 ? '9999-12-32' : $next->format('Y-m-d'),
        );
    }

    /**
     * Whether a stored value answers a positive operator on these days. The value is a Unix time,
     * or the text of a bare date.
     */
    public function matches(string $operator, int|float|string $value): bool
    {
        [$from, $before] = is_string($value) ? [$this->day, $this->nextDay] : [$this->from, $this->before];

        return match ($operator) {
            'eq'    => $value >= $from && $value < $before,
            'gt'    => $value >= $before,
            'gte'   => $value >= $from,
            'lt'    => $value < $from,
            'lte'   => $value < $before,
            default => false,
        };
    }

    /** What separates the dates of a MediaInfo value of several, as `2016-09-23 02:57:26 UTC / 2016-09-22T20:44:43Z UTC`. */
    public const string LIST_SEPARATOR = ' / ';

    /**
     * The Unix time a column of date text names, in SQL, NULL for text that names none. A value of
     * several dates reads its first, as the cell shows it first. MediaInfo's ` UTC` suffix is left
     * out, because strftime answers NULL with it.
     *
     * @param string $column Code-built SQL, never user input.
     */
    public static function instantSql(string $column): string
    {
        $separator = "'" . self::LIST_SEPARATOR . "'";
        $first = "CASE WHEN instr({$column}, {$separator}) > 0 THEN substr({$column}, 1, instr({$column}, {$separator}) - 1) ELSE {$column} END";

        return "strftime('%s', REPLACE({$first}, ' UTC', ''))";
    }

    /** The first date of a stored value of several, or the value itself. */
    public static function firstOf(string $value): string
    {
        $at = strpos($value, self::LIST_SEPARATOR);

        return $at === false ? $value : substr($value, 0, $at);
    }

    /** Whether a stored value is a date and nothing more. */
    public static function isBareDate(string $value): bool
    {
        return preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', $value) === 1;
    }
}
