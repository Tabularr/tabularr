<?php

declare(strict_types=1);

namespace App\Core\Utils;

/**
 * Formats dates for the UI according to the `general.date_format` and
 * `general.timezone` app settings.
 *
 * Call sites declare intent rather than format:
 *
 * | Method                   | What it renders |
 * |--------------------------|-----------------|
 * | `event()`, `eventHtml()` | an event timestamp, obeying the setting |
 * | `absolute()`             | always absolute, in the configured timezone |
 * | `absoluteUnbroken()`     | the same, which a line never breaks inside |
 * | `logLine()`              | absolute, in the configured timezone with an explicit offset |
 * | `isoDay()`               | a day a source dates something with, as `YYYY-MM-DD` |
 * | `styled()`               | a media-table per-column style the user chose |
 * | `periodLabel()`          | a folder-growth chart bucket label |
 * | `calendarPeriod()`       | a library growth period, cut in UTC |
 *
 * Obtain instances through DateFormatterFactory, or the per-request `$dateFormatter` template
 * global in views, so settings are read fresh per use. An instance can carry one browser's
 * language, so never cache one in a long-lived object, because a worker process serves the
 * next browser from it.
 */
class DateFormatter
{
    public const string FORMAT_ISO = 'iso';
    public const string FORMAT_RELATIVE = 'relative';
    public const string FORMAT_LOCALE = 'locale';

    private readonly \DateTimeZone $tz;

    /** @param string|null $language The locale Local Format writes in, or null for the server's. */
    public function __construct(
        private readonly string $format = self::FORMAT_RELATIVE,
        string $timezone = 'UTC',
        private readonly ?string $language = null,
    ) {
        $valid = \in_array($timezone, \DateTimeZone::listIdentifiers(), true);
        $this->tz = new \DateTimeZone($valid ? $timezone : 'UTC');
    }

    /**
     * Event timestamp as plain text; visible form follows the setting.
     *
     * @param int|string|null $value Unix timestamp, naive-UTC date string, or null.
     * @param string $fallback Returned when $value cannot be parsed.
     */
    public function event(int|string|null $value, string $fallback = '—'): string
    {
        $ts = $this->parseTimestamp($value);
        if ($ts === null) {
            return $fallback;
        }

        return match ($this->format) {
            self::FORMAT_RELATIVE => $this->relative($ts),
            self::FORMAT_LOCALE => $this->locale($ts),
            default => $this->absoluteTs($ts),
        };
    }

    /**
     * The widest texts event() writes in this format, which a table column reserves so that it
     * keeps one width on every page. A relative time is widest just before each unit's next
     * step, such as "59 minutes ago", and a date is widest late in the day at the end of a
     * month, so each month gives one sample in the locale's own month names.
     *
     * @return list<string>
     */
    public function widestEventTimes(): array
    {
        if ($this->format === self::FORMAT_RELATIVE) {
            return array_map(self::relativeDiff(...), [59 * 60, 23 * 3600, 29 * 86400, 11 * 2592000]);
        }

        $year = (int) $this->local(time())->format('Y');
        $times = [];
        for ($month = 1; $month <= 12; $month++) {
            $times[] = $this->event((new \DateTimeImmutable(sprintf('%04d-%02d-28 22:58:58', $year, $month), $this->tz))->getTimestamp());
        }

        return $times;
    }

    /**
     * Event timestamp as a safe HTML <time> element.
     *
     * The visible text follows the setting, and the title tooltip carries the other form,
     * relative or absolute. The output is fully escaped, so echo it raw and never through
     * `ViewEscape::escape()`.
     */
    public function eventHtml(int|string|null $value, string $fallback = '—'): string
    {
        $ts = $this->parseTimestamp($value);
        if ($ts === null) {
            return $this->timeHtml(null, '', '', $fallback);
        }

        return $this->timeHtml($ts, $this->event($ts), $this->format === self::FORMAT_RELATIVE ? $this->absoluteTs($ts) : $this->relative($ts), $fallback);
    }

    /**
     * A moment with its weekday and date in the configured timezone, such as "Monday,
     * November 30 at 00:30", and with its year when that is not the current one, such as
     * "Friday, January 1, 2027 at 05:00". The Schedules page names a next run this way in every
     * date format, because the day a schedule runs on is what a person checks there.
     */
    public function weekdayDate(int|string|null $value, string $fallback = '—'): string
    {
        $ts = $this->parseTimestamp($value);
        if ($ts === null) {
            return $fallback;
        }
        $local = $this->local($ts);
        $sameYear = $local->format('Y') === $this->local(time())->format('Y');

        return $local->format($sameYear ? 'l, F j \a\t H:i' : 'l, F j, Y \a\t H:i');
    }

    /**
     * A moment's calendar date in the configured timezone as `YYYY-MM-DD`, or an empty string
     * for a value that is not a time. The schedule editor starts a weekday or a start date the
     * schedule does not hold yet on the date of its next run.
     */
    public function localDate(int|string|null $value): string
    {
        $ts = $this->parseTimestamp($value);

        return $ts === null ? '' : $this->local($ts)->format('Y-m-d');
    }

    /**
     * {@see weekdayDate()} as a safe HTML <time> element whose title is the relative form, such
     * as "in 3 days". The output is fully escaped, so echo it raw.
     */
    public function weekdayDateHtml(int|string|null $value, string $fallback = '—'): string
    {
        $ts = $this->parseTimestamp($value);

        return $ts === null
            ? $this->timeHtml(null, '', '', $fallback)
            : $this->timeHtml($ts, $this->weekdayDate($ts), $this->relative($ts), $fallback);
    }

    /**
     * A `<time>` element that shows `$visible` with `$title` as its tooltip, or the escaped
     * fallback when there is no moment. Every variable part is escaped here, and the only part
     * that is not is a `gmdate()` of an integer, so a view echoes the result raw.
     */
    private function timeHtml(?int $ts, string $visible, string $title, string $fallback): string
    {
        if ($ts === null) {
            return htmlspecialchars($fallback, ENT_QUOTES, 'UTF-8');
        }

        return '<time datetime="' . gmdate('Y-m-d\TH:i:s\Z', $ts) . '"'
            . ' data-tooltip="' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '">'
            . htmlspecialchars($visible, ENT_QUOTES, 'UTF-8')
            . '</time>';
    }

    /**
     * A UTC day, `YYYY-MM-DD`, as a person reads it in a stored line or a log line, such as
     * "Dec 20, 2026", in one form whatever the date setting, because the line is read later than
     * it is written and every part of one line names the day the same way.
     */
    public static function storedDay(string $ymd): string
    {
        return new self(self::FORMAT_LOCALE, 'UTC', 'en-US')->day($ymd);
    }

    /**
     * A calendar day, such as the day an episode airs, in the date format of Settings: ISO
     * writes `2026-12-03`, Local Format writes the locale's date with no time, such as
     * "Dec 3, 2026", and Relative counts the days from today, such as "tomorrow" or "in 4 days".
     * A day has no time and no zone, so it is never moved into the configured zone, but today is
     * the configured zone's today. A text that is no `YYYY-MM-DD` day is returned as it came.
     */
    public function day(string $ymd): string
    {
        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $ymd, new \DateTimeZone('UTC'));
        if ($day === false || $day->format('Y-m-d') !== $ymd) {
            return $ymd;
        }
        if ($this->format === self::FORMAT_RELATIVE) {
            $today = \DateTimeImmutable::createFromFormat('!Y-m-d', $this->local(time())->format('Y-m-d'), new \DateTimeZone('UTC'));
            $days = $today === false ? 0 : intdiv($day->getTimestamp() - $today->getTimestamp(), 86400);

            return match ($days) {
                0 => 'today',
                1 => 'tomorrow',
                -1 => 'yesterday',
                default => self::relativeDiff(-$days * 86400),
            };
        }
        if ($this->format === self::FORMAT_LOCALE && class_exists(\IntlDateFormatter::class)) {
            $text = new \IntlDateFormatter($this->language ?? \Locale::getDefault(), \IntlDateFormatter::MEDIUM, \IntlDateFormatter::NONE, 'UTC')->format($day);
            if ($text !== false) {
                return $text;
            }
        }

        return $ymd;
    }

    /**
     * The calendar day a source dates something with, such as the day a media server dates an
     * episode, as `YYYY-MM-DD` in every date format, for a file such as a CSV file that a program
     * reads. A source may store the day alone, as Plex does, or the day's midnight, as Jellyfin and
     * Emby do, and either gives its own date, because a dated day names no moment and is never moved
     * into a zone. A value that names no real day is ''.
     */
    public function isoDay(?string $value): string
    {
        if ($value === null || preg_match('/\A(\d{4}-\d{2}-\d{2})(?:[ T]|\z)/', trim($value), $found) !== 1) {
            return '';
        }
        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $found[1], new \DateTimeZone('UTC'));

        return $day !== false && $day->format('Y-m-d') === $found[1] ? $found[1] : '';
    }

    /**
     * A calendar day as a sentence takes it after a verb such as "airs": "on 2026-12-03",
     * "on Dec 3, 2026", "tomorrow", or "in 4 days". See {@see day()}.
     */
    public function onDay(string $ymd): string
    {
        $day = $this->day($ymd);

        return $this->format === self::FORMAT_RELATIVE && $day !== $ymd ? $day : 'on ' . $day;
    }

    /** Today in the configured zone, as `YYYY-MM-DD`. */
    public function today(): string
    {
        return $this->local(time())->format('Y-m-d');
    }

    /**
     * A day that has passed, after "on", as a sentence says when something ended: "on 2026-12-03"
     * or "on Dec 3, 2026", and in Relative the whole date, "on December 3, 2026", because "on 2 days
     * ago" is no sentence and a day that ended something is read long after. A text that is no day
     * stays as it came.
     */
    public function onPassedDay(string $ymd): string
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $ymd, new \DateTimeZone('UTC'));
        if ($this->format === self::FORMAT_RELATIVE && $date !== false && $date->format('Y-m-d') === $ymd) {
            return 'on ' . $date->format('F j, Y');
        }

        return 'on ' . $this->day($ymd);
    }

    /**
     * A day that has passed, after "since", as a sentence says how long something has held: "since
     * 2026-12-03", "since Dec 3, 2026", and in Relative the whole date, "since December 3, 2026",
     * for the reason {@see onPassedDay()} gives.
     */
    public function sinceDay(string $ymd): string
    {
        return 'since ' . substr($this->onPassedDay($ymd), strlen('on '));
    }

    /**
     * The last day of something as a text takes it after "until": "until 2026-12-03", "until Dec
     * 3, 2026", "until tomorrow", or "until 4 days from now". See {@see day()}. Relative gives a day
     * that has passed as its date, "until December 3", with the year when it is not this year's,
     * because "until yesterday" or "until 2 days ago" reads as if the thing still held until then.
     */
    public function untilDay(string $ymd): string
    {
        $day = $this->day($ymd);
        $today = $this->local(time())->format('Y-m-d');
        if ($this->format === self::FORMAT_RELATIVE && $day !== $ymd && $ymd < $today) {
            $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $ymd, new \DateTimeZone('UTC'));
            if ($date !== false) {
                return 'until ' . $date->format('F j') . ($date->format('Y') === substr($today, 0, 4) ? '' : $date->format(', Y'));
            }
        }

        return 'until ' . ($this->format === self::FORMAT_RELATIVE && str_starts_with($day, 'in ') ? substr($day, 3) . ' from now' : $day);
    }

    /**
     * Always absolute, in the configured timezone. It is for UI text that must not go
     * relative, such as a tooltip or an absolute label, and that still honors the
     * timezone.
     */
    public function absolute(int|string|null $value, string $fallback = '—'): string
    {
        $ts = $this->parseTimestamp($value);
        return $ts === null ? $fallback : $this->absoluteTs($ts);
    }

    /**
     * The same moment as {@see absolute()}, joined by a no-break hyphen and a no-break space,
     * so a browser never ends a line inside it, as it would after "2026-" in a toast or a
     * tooltip that names when a connection became unavailable.
     */
    public function absoluteUnbroken(int|string|null $value, string $fallback = '—'): string
    {
        return strtr($this->absolute($value, $fallback), ['-' => "\u{2011}", ' ' => "\u{00A0}"]);
    }

    /**
     * A moment's date and time as two strings, for a surface that shows both and never a
     * relative time. ISO keeps its own form, and every other setting reads in the locale.
     *
     * @return array{date: string, time: string}|null
     */
    public function dateAndTime(int|string|null $value): ?array
    {
        $ts = $this->parseTimestamp($value);
        if ($ts === null) {
            return null;
        }
        if ($this->format !== self::FORMAT_ISO && class_exists(\IntlDateFormatter::class)) {
            $language = $this->language ?? \Locale::getDefault();
            $date = new \IntlDateFormatter($language, \IntlDateFormatter::MEDIUM, \IntlDateFormatter::NONE, $this->tz)->format($ts);
            $time = new \IntlDateFormatter($language, \IntlDateFormatter::NONE, \IntlDateFormatter::SHORT, $this->tz)->format($ts);
            if ($date !== false && $time !== false) {
                // The locale joins a time to its AM or PM with a narrow space a browser draws as none.
                return ['date' => $date, 'time' => str_replace("\u{202F}", "\u{00A0}", $time)];
            }
        }
        $local = $this->local($ts);

        return ['date' => $local->format('Y-m-d'), 'time' => $local->format('H:i')];
    }

    /**
     * Log text: absolute, in the configured timezone with an explicit numeric UTC offset,
     * as `2026-07-11 14:32:05 +02:00`.
     *
     * This is a self-hosted app whose logs are read by its owner, so log timestamps follow
     * general.timezone, and the offset keeps every line unambiguous across a DST fold
     * without exporting UTC to the reader. It uses the same convention as the file-log
     * sink, so file logs and the UI log viewer agree on the zone.
     */
    public function logLine(int|string|null $value, string $fallback = '-'): string
    {
        $ts = $this->parseTimestamp($value);
        return $ts === null ? $fallback : $this->local($ts)->format('Y-m-d H:i:s P');
    }

    /**
     * Media-table per-column explicit styles, chosen in the column builder.
     *
     * They override the global setting and honor the timezone. The 'default' style, and an
     * unknown one, defer to event().
     */
    public function styled(string $style, int $ts): string
    {
        if ($ts <= 0) {
            return '-';
        }
        $local = $this->local($ts);

        return match ($style) {
            'epoch' => (string) $ts,
            'date' => $local->format('Y-m-d'),
            'friendly_long' => $local->format('F j, Y'),
            'friendly_short' => $local->format('M j, Y'),
            'us_date' => $local->format('m-d-Y'),
            'us_datetime' => $local->format('m-d-Y H:i:s'),
            'iso8601' => $local->format('c'),
            'rfc2822' => $local->format('r'),
            'time_only' => $local->format('H:i:s'),
            'relative' => $this->relative($ts),
            default => $this->event($ts),
        };
    }

    /**
     * The configured zone. The folder-growth chart cuts its calendar periods in it, so a
     * period starts at the local midnight its label names.
     */
    public function timezone(): \DateTimeZone
    {
        return $this->tz;
    }

    /**
     * Folder-growth bucket labels. They are period identifiers, never relative, and they
     * honor the timezone.
     */
    public function periodLabel(int $startTs, int $endTs, string $granularity): string
    {
        $start = $this->local($startTs);

        return match ($granularity) {
            'day', 'week' => $start->format('Y-m-d'),
            'month' => $start->format('Y-m'),
            'year' => $start->format('Y'),
            default => $start->format('Y-m-d'),
        };
    }

    /**
     * A library growth period by its start: `Week of Oct 19`, `Oct 2026` or `2026`. The
     * statistics cut these periods in UTC, and the table filter a period links to names UTC,
     * so the label reads the start in UTC rather than the configured zone.
     */
    public function calendarPeriod(int $startTs, string $granularity): string
    {
        $start = new \DateTimeImmutable('@' . $startTs);

        return match ($granularity) {
            'week' => 'Week of ' . $start->format('M j'),
            'year' => $start->format('Y'),
            default => $start->format('M Y'),
        };
    }

    /**
     * Human-readable relative string ("3 minutes ago", "in 2 days").
     */
    public function relative(int $ts): string
    {
        return self::relativeDiff(time() - $ts);
    }

    /**
     * The text relative() writes for an instant this many seconds ago, which is ahead when the
     * number is below zero.
     */
    private static function relativeDiff(int $diff): string
    {
        $abs = abs($diff);
        $future = $diff < 0;

        $ago = $future ? '' : ' ago';
        $str = match (true) {
            $abs < 60 => 'now',
            $abs < 3600 => CountFormatter::withNoun((int) round($abs / 60), 'minute', 'minutes') . $ago,
            $abs < 86400 => CountFormatter::withNoun((int) round($abs / 3600), 'hour', 'hours') . $ago,
            $abs < 2592000 => CountFormatter::withNoun((int) round($abs / 86400), 'day', 'days') . $ago,
            $abs < 31536000 => CountFormatter::withNoun((int) round($abs / 2592000), 'month', 'months') . $ago,
            default => CountFormatter::withNoun((int) round($abs / 31536000), 'year', 'years') . $ago,
        };

        if ($abs < 60) {
            return $str;
        }

        return $future ? 'in ' . $str : $str;
    }

    /**
     * How long ago an instant was, in one short unit: `5h`, `2d`, `3w`, `4mo` or `2y`, for a
     * badge too small for {@see relative()}. An instant under an hour ago, or ahead, is `now`.
     */
    public function compactAge(int $ts): string
    {
        $age = time() - $ts;

        return match (true) {
            $age < 3600 => 'now',
            $age < 86400 => intdiv($age, 3600) . 'h',
            $age < 7 * 86400 => intdiv($age, 86400) . 'd',
            $age < 30 * 86400 => intdiv($age, 7 * 86400) . 'w',
            $age < 365 * 86400 => intdiv($age, 30 * 86400) . 'mo',
            default => intdiv($age, 365 * 86400) . 'y',
        };
    }

    private function locale(int $ts): string
    {
        if (class_exists(\IntlDateFormatter::class)) {
            $fmt = new \IntlDateFormatter(
                $this->language ?? \Locale::getDefault(),
                \IntlDateFormatter::MEDIUM,
                \IntlDateFormatter::SHORT,
                $this->tz,
            );
            $result = $fmt->format($ts);
            if ($result !== false) {
                return $result;
            }
        }

        return $this->absoluteTs($ts);
    }

    private function absoluteTs(int $ts): string
    {
        return $this->local($ts)->format('Y-m-d H:i:s');
    }

    private function local(int $ts): \DateTimeImmutable
    {
        return (new \DateTimeImmutable('@' . $ts))->setTimezone($this->tz);
    }

    /**
     * String values are naive UTC, as SQLite CURRENT_TIMESTAMP is, and are parsed
     * explicitly as UTC so relative differences against time() stay correct whatever the
     * process's local timezone. A string of digits is a Unix timestamp that went through a
     * cast, which strtotime() would read as nothing or as a date centuries away.
     */
    private function parseTimestamp(int|string|null $value): ?int
    {
        if ($value === null || $value === '' || $value === 0) {
            return null;
        }

        if (is_int($value) || ctype_digit($value)) {
            $ts = (int) $value;
        } else {
            $ts = strtotime($value . ' UTC');
        }
        if ($ts === false || $ts === 0) {
            return null;
        }

        return $ts;
    }
}
