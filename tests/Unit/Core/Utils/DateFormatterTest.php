<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Utils;

use App\Core\Utils\DateFormatter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DateFormatterTest extends TestCase
{
    /** @return iterable<string, array{int, string}> */
    public static function compactAges(): iterable
    {
        yield 'a minute ago' => [60, 'now'];
        yield 'five hours ago' => [5 * 3600 + 60, '5h'];
        yield 'two days ago' => [2 * 86400 + 60, '2d'];
        yield 'a week ago' => [7 * 86400 + 60, '1w'];
        yield 'four weeks ago' => [29 * 86400, '4w'];
        yield 'four months ago' => [4 * 30 * 86400 + 60, '4mo'];
        yield 'two years ago' => [2 * 365 * 86400 + 60, '2y'];
        yield 'ahead' => [-3600, 'now'];
    }

    /** A growth period names its UTC start, whatever zone the app is set to. */
    /**
     * The widest texts an event time can take in each format, which a column reserves so it
     * keeps one width on every page. Each is what event() writes for that moment.
     */
    public function testTheWidestEventTimesAreWhatEventWritesForEachFormat(): void
    {
        $iso = (new DateFormatter(DateFormatter::FORMAT_ISO, 'UTC'))->widestEventTimes();
        self::assertCount(12, $iso);
        foreach ($iso as $text) {
            self::assertMatchesRegularExpression('/^\d{4}-(\d{2})-28 22:58:58$/', $text);
        }

        $relative = (new DateFormatter(DateFormatter::FORMAT_RELATIVE, 'UTC'))->widestEventTimes();
        foreach (['59 minutes ago', '23 hours ago', '29 days ago', '11 months ago'] as $text) {
            self::assertContains($text, $relative);
        }
    }

    /**
     * The day a source dates something, such as a media server an episode, is `YYYY-MM-DD` in every
     * date format and zone, whether the source stored the day alone, as Plex does, or the day's
     * midnight, as Jellyfin and Emby do, so a CSV file writes every such day alike. A value that
     * names no day is ''.
     */
    public function testADatedDayIsWrittenAsItsDateWhateverTheSourceStored(): void
    {
        $dates = new DateFormatter(DateFormatter::FORMAT_RELATIVE, 'America/Los_Angeles');

        self::assertSame('2016-10-17', $dates->isoDay('2016-10-17 00:00:00'));
        self::assertSame('2016-10-17', $dates->isoDay('2016-10-17T00:00:00.0000000Z'));
        self::assertSame('2020-07-09', $dates->isoDay('2020-07-09'));
        self::assertSame('', $dates->isoDay(null));
        self::assertSame('', $dates->isoDay(''));
        self::assertSame('', $dates->isoDay('2020-02-30'));
        self::assertSame('', $dates->isoDay('soon'));
    }

    /**
     * A calendar day, such as an episode's air date, follows the date format of Settings: ISO
     * writes the date, Local Format the locale's date with no time, and Relative counts the days
     * from today in the configured zone. A day is never moved into another zone.
     */
    public function testACalendarDayFollowsTheDateFormat(): void
    {
        self::assertSame('2026-12-03', (new DateFormatter(DateFormatter::FORMAT_ISO, 'America/Los_Angeles'))->day('2026-12-03'));
        self::assertSame('on 2026-12-03', (new DateFormatter(DateFormatter::FORMAT_ISO, 'Pacific/Kiritimati'))->onDay('2026-12-03'));
        if (class_exists(\IntlDateFormatter::class)) {
            $local = new DateFormatter(DateFormatter::FORMAT_LOCALE, 'America/Los_Angeles', 'en_US');
            self::assertSame('Dec 3, 2026', $local->day('2026-12-03'));
            self::assertSame('on Dec 3, 2026', $local->onDay('2026-12-03'));
            self::assertSame('3 déc. 2026', (new DateFormatter(DateFormatter::FORMAT_LOCALE, 'UTC', 'fr_FR'))->day('2026-12-03'));
        }

        $zone = new \DateTimeZone('Asia/Tokyo');
        $today = new \DateTimeImmutable('today', $zone);
        $relative = new DateFormatter(DateFormatter::FORMAT_RELATIVE, 'Asia/Tokyo');
        self::assertSame('today', $relative->onDay($today->format('Y-m-d')));
        self::assertSame('tomorrow', $relative->onDay($today->modify('+1 day')->format('Y-m-d')));
        self::assertSame('yesterday', $relative->day($today->modify('-1 day')->format('Y-m-d')));
        self::assertSame('in 4 days', $relative->onDay($today->modify('+4 days')->format('Y-m-d')));
        self::assertSame('3 days ago', $relative->day($today->modify('-3 days')->format('Y-m-d')));
        self::assertSame('in 2 months', $relative->day($today->modify('+60 days')->format('Y-m-d')));
    }

    /**
     * The last day of something reads after "until" in each date format. Relative says how far off a day
     * to come is, and gives a day that has passed as its date, because "until yesterday" reads as if it
     * still held until then.
     */
    public function testTheLastDayOfSomethingFollowsTheDateFormat(): void
    {
        self::assertSame('until 2026-12-03', (new DateFormatter(DateFormatter::FORMAT_ISO, 'UTC'))->untilDay('2026-12-03'));
        if (class_exists(\IntlDateFormatter::class)) {
            self::assertSame('until Dec 3, 2026', (new DateFormatter(DateFormatter::FORMAT_LOCALE, 'UTC', 'en_US'))->untilDay('2026-12-03'));
        }
        $today = new \DateTimeImmutable('today', new \DateTimeZone('UTC'));
        $relative = new DateFormatter(DateFormatter::FORMAT_RELATIVE, 'UTC');
        self::assertSame('until today', $relative->untilDay($today->format('Y-m-d')));
        self::assertSame('until tomorrow', $relative->untilDay($today->modify('+1 day')->format('Y-m-d')));
        self::assertSame('until 4 days from now', $relative->untilDay($today->modify('+4 days')->format('Y-m-d')));
        $passed = $today->modify('-3 days');
        self::assertSame('until ' . $passed->format('F j') . ($passed->format('Y') === $today->format('Y') ? '' : $passed->format(', Y')), $relative->untilDay($passed->format('Y-m-d')));
        $yesterday = $today->modify('-1 day');
        self::assertSame('until ' . $yesterday->format('F j') . ($yesterday->format('Y') === $today->format('Y') ? '' : $yesterday->format(', Y')), $relative->untilDay($yesterday->format('Y-m-d')));
        self::assertSame('until December 3, 2025', $relative->untilDay('2025-12-03'));
        self::assertSame('until soon', $relative->untilDay('soon'));
    }

    /**
     * A day that has passed, after "on", keeps its whole date in every format, because "on 2 days
     * ago" is no sentence, and today is the configured zone's today.
     */
    public function testAPassedDayKeepsItsDate(): void
    {
        self::assertSame('on 2026-12-03', (new DateFormatter(DateFormatter::FORMAT_ISO, 'UTC'))->onPassedDay('2026-12-03'));
        if (class_exists(\IntlDateFormatter::class)) {
            self::assertSame('on Dec 3, 2026', (new DateFormatter(DateFormatter::FORMAT_LOCALE, 'UTC', 'en_US'))->onPassedDay('2026-12-03'));
        }
        $relative = new DateFormatter(DateFormatter::FORMAT_RELATIVE, 'UTC');
        self::assertSame('on December 3, 2025', $relative->onPassedDay('2025-12-03'));
        $today = new \DateTimeImmutable('today', new \DateTimeZone('UTC'));
        $passed = $today->modify('-3 days');
        self::assertSame('on ' . $passed->format('F j, Y'), $relative->onPassedDay($passed->format('Y-m-d')));
        self::assertSame($today->format('Y-m-d'), $relative->today());
        self::assertSame((new \DateTimeImmutable('now', new \DateTimeZone('Pacific/Kiritimati')))->format('Y-m-d'), (new DateFormatter(DateFormatter::FORMAT_ISO, 'Pacific/Kiritimati'))->today());
    }

    /** A value that is no `YYYY-MM-DD` day is shown as it came. */
    public function testATextThatIsNoDayStaysAsItIs(): void
    {
        $formatter = new DateFormatter(DateFormatter::FORMAT_RELATIVE, 'UTC');

        self::assertSame('soon', $formatter->day('soon'));
        self::assertSame('on 2026-13-45', $formatter->onDay('2026-13-45'));
        self::assertSame('', $formatter->day(''));
    }

    public function testCalendarPeriodNamesTheUtcStart(): void
    {
        $formatter = new DateFormatter(DateFormatter::FORMAT_ISO, 'America/Los_Angeles');
        $start = (int) strtotime('2026-10-19 00:00:00 UTC');

        self::assertSame('Week of Oct 19', $formatter->calendarPeriod($start, 'week'));
        self::assertSame('Oct 2026', $formatter->calendarPeriod($start, 'month'));
        self::assertSame('2026', $formatter->calendarPeriod($start, 'year'));
    }

    #[DataProvider('compactAges')]
    public function testCompactAgeNamesOneUnit(int $secondsAgo, string $expected): void
    {
        self::assertSame($expected, (new DateFormatter())->compactAge(time() - $secondsAgo));
    }

    // ---------------------------------------------------------------
    //  event(). Absolute (iso) mode
    // ---------------------------------------------------------------

    public function testTimezoneIsTheConfiguredZoneOrUtcForAnUnknownOne(): void
    {
        self::assertSame('America/Los_Angeles', (new DateFormatter(DateFormatter::FORMAT_ISO, 'America/Los_Angeles'))->timezone()->getName());
        self::assertSame('UTC', (new DateFormatter(DateFormatter::FORMAT_ISO, 'Mars/Olympus'))->timezone()->getName());
    }

    public function testEventIsoFromTimestamp(): void
    {
        $formatter = new DateFormatter(DateFormatter::FORMAT_ISO);
        $result = $formatter->event(1718400000);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $result);
    }

    public function testEventIsoFromStringDate(): void
    {
        $formatter = new DateFormatter(DateFormatter::FORMAT_ISO);
        $result = $formatter->event('2024-06-15 12:00:00');
        self::assertSame('2024-06-15 12:00:00', $result);
    }

    public function testEventLocaleFallsBackToAbsoluteWhenNoIntl(): void
    {
        // In the absence of intl this returns absolute; with intl it returns a
        // locale string. Either way it must be a non-empty string, not a fallback.
        $formatter = new DateFormatter(DateFormatter::FORMAT_LOCALE);
        $result = $formatter->event(1718400000);
        self::assertNotSame('—', $result);
        self::assertNotSame('', $result);
    }

    // ---------------------------------------------------------------
    //  Null / empty / zero / invalid → fallback
    // ---------------------------------------------------------------

    public function testEventNullReturnsFallback(): void
    {
        self::assertSame('—', (new DateFormatter())->event(null));
    }

    public function testEventEmptyStringReturnsFallback(): void
    {
        self::assertSame('—', (new DateFormatter())->event(''));
    }

    public function testEventZeroIntReturnsFallback(): void
    {
        self::assertSame('—', (new DateFormatter())->event(0));
    }

    public function testEventCustomFallback(): void
    {
        self::assertSame('N/A', (new DateFormatter())->event(null, 'N/A'));
    }

    public function testEventInvalidStringReturnsFallback(): void
    {
        self::assertSame('—', (new DateFormatter())->event('not-a-date'));
    }

    public function testAbsoluteNullReturnsFallback(): void
    {
        self::assertSame('—', (new DateFormatter())->absolute(null));
    }

    public function testLogLineNullReturnsFallback(): void
    {
        self::assertSame('-', (new DateFormatter())->logLine(null));
    }

    // ---------------------------------------------------------------
    //  event(). Relative mode
    // ---------------------------------------------------------------

    public function testEventRelativeJustNow(): void
    {
        $formatter = new DateFormatter(DateFormatter::FORMAT_RELATIVE);
        self::assertSame('now', $formatter->event(time() - 30));
    }

    public function testEventRelativeMinutesAgo(): void
    {
        $formatter = new DateFormatter(DateFormatter::FORMAT_RELATIVE);
        $result = $formatter->event(time() - 300);
        self::assertStringContainsString('minute', $result);
        self::assertStringContainsString('ago', $result);
    }

    public function testEventRelativeHoursAgo(): void
    {
        $formatter = new DateFormatter(DateFormatter::FORMAT_RELATIVE);
        $result = $formatter->event(time() - 7200);
        self::assertStringContainsString('hour', $result);
        self::assertStringContainsString('ago', $result);
    }

    public function testEventRelativeDaysAgo(): void
    {
        // Asserted whole rather than by substring: 'day' is in every wrong answer this
        // arm can give ('0 day', '172800 days', '1 days'), so the count and the plural
        // were unheld while the test read as covering them.
        $formatter = new DateFormatter(DateFormatter::FORMAT_RELATIVE);
        self::assertSame('2 days ago', $formatter->event(time() - 172800));
    }

    public function testEventRelativeFuture(): void
    {
        $formatter = new DateFormatter(DateFormatter::FORMAT_RELATIVE);
        $result = $formatter->event(time() + 3600);
        self::assertStringContainsString('in ', $result);
        self::assertStringNotContainsString('ago', $result);
    }

    public function testEventRelativeSingularMinute(): void
    {
        $formatter = new DateFormatter(DateFormatter::FORMAT_RELATIVE);
        self::assertSame('1 minute ago', $formatter->event(time() - 60));
    }

    // ---------------------------------------------------------------
    //  eventHtml(). <time> element + tooltip swap + escaping
    // ---------------------------------------------------------------

    public function testEventHtmlRelativeModeCarriesAbsoluteTitle(): void
    {
        $formatter = new DateFormatter(DateFormatter::FORMAT_RELATIVE, 'UTC');
        $result = $formatter->eventHtml('2024-06-15 12:00:00');
        self::assertStringContainsString('<time datetime="2024-06-15T12:00:00Z"', $result);
        self::assertStringContainsString('data-tooltip="2024-06-15 12:00:00"', $result);
        self::assertStringEndsWith('</time>', $result);
    }

    public function testEventHtmlIsoModeCarriesRelativeTitle(): void
    {
        $formatter = new DateFormatter(DateFormatter::FORMAT_ISO, 'UTC');
        $result = $formatter->eventHtml(time() - 3600);
        self::assertStringContainsString('<time datetime="', $result);
        self::assertStringContainsString('hour', $result); // relative form in title
    }

    public function testEventHtmlNullReturnsEscapedFallback(): void
    {
        $formatter = new DateFormatter(DateFormatter::FORMAT_RELATIVE);
        self::assertSame('—', $formatter->eventHtml(null));
    }

    // ---------------------------------------------------------------
    //  Timezone handling
    // ---------------------------------------------------------------

    public function testAbsoluteHonorsTimezone(): void
    {
        $utc = new DateFormatter(DateFormatter::FORMAT_ISO, 'UTC');
        $berlin = new DateFormatter(DateFormatter::FORMAT_ISO, 'Europe/Berlin');
        // 2024-06-15 12:00:00 UTC → 14:00:00 in Berlin (CEST, +2).
        self::assertSame('2024-06-15 12:00:00', $utc->absolute('2024-06-15 12:00:00'));
        self::assertSame('2024-06-15 14:00:00', $berlin->absolute('2024-06-15 12:00:00'));
    }

    /**
     * A time in a toast broke after "2026-", so the unbroken form joins its parts with
     * characters a browser never breaks at, and reads the same.
     */
    public function testAbsoluteUnbrokenJoinsTheDateAndTimeWithNoBreakCharacters(): void
    {
        $formatter = new DateFormatter(DateFormatter::FORMAT_ISO, 'UTC');
        self::assertSame("2026\u{2011}12\u{2011}10\u{00A0}23:56:52", $formatter->absoluteUnbroken('2026-12-10 23:56:52'));
        self::assertSame('—', $formatter->absoluteUnbroken(null));
    }

    public function testInvalidTimezoneFallsBackToUtc(): void
    {
        $formatter = new DateFormatter(DateFormatter::FORMAT_ISO, 'Not/AZone');
        self::assertSame('2024-06-15 12:00:00', $formatter->absolute('2024-06-15 12:00:00'));
    }

    // ---------------------------------------------------------------
    //  logLine(). Absolute, in the configured timezone with explicit offset
    // ---------------------------------------------------------------

    public function testLogLineUsesConfiguredTimezoneWithOffset(): void
    {
        // Naive-UTC input rendered in Europe/Berlin, which is CEST (+02:00) in June.
        $formatter = new DateFormatter(DateFormatter::FORMAT_RELATIVE, 'Europe/Berlin');
        self::assertSame('2024-06-15 14:00:00 +02:00', $formatter->logLine('2024-06-15 12:00:00'));
    }

    public function testLogLineUsesUtcOffsetWhenTimezoneIsUtc(): void
    {
        $formatter = new DateFormatter(DateFormatter::FORMAT_RELATIVE, 'UTC');
        self::assertSame('2024-06-15 12:00:00 +00:00', $formatter->logLine('2024-06-15 12:00:00'));
    }

    // ---------------------------------------------------------------
    //  styled(). Per-column explicit styles
    // ---------------------------------------------------------------

    public function testStyledUsDate(): void
    {
        $formatter = new DateFormatter(DateFormatter::FORMAT_RELATIVE, 'UTC');
        self::assertSame('06-15-2024', $formatter->styled('us_date', 1718452800)); // 2024-06-15 12:00 UTC
    }

    public function testStyledEpoch(): void
    {
        $formatter = new DateFormatter();
        self::assertSame('1718452800', $formatter->styled('epoch', 1718452800));
    }

    public function testStyledRelative(): void
    {
        $formatter = new DateFormatter(DateFormatter::FORMAT_ISO);
        self::assertSame('now', $formatter->styled('relative', time() - 10));
    }

    public function testStyledUnknownFallsBackToEvent(): void
    {
        $formatter = new DateFormatter(DateFormatter::FORMAT_ISO, 'UTC');
        self::assertSame('2024-06-15 12:00:00', $formatter->styled('nonsense', 1718452800));
    }

    public function testStyledZeroReturnsDash(): void
    {
        self::assertSame('-', (new DateFormatter())->styled('date', 0));
    }

    /**
     * Every style the column-builder picker offers, pinned to one instant.
     *
     * These arms had no assertion at all: `us_date`, `epoch`, `relative` and the
     * unknown-style fallback were covered and the other seven were not, so any of
     * them could be changed. Or deleted. With the suite still green. This is the
     * single date/time authority; a wrong `iso8601` reaches the API.
     */
    public function testStyledCoversEveryOfferedStyle(): void
    {
        $formatter = new DateFormatter(DateFormatter::FORMAT_RELATIVE, 'UTC');
        $ts = 1718452800; // 2024-06-15 12:00:00 UTC

        self::assertSame('2024-06-15', $formatter->styled('date', $ts));
        self::assertSame('June 15, 2024', $formatter->styled('friendly_long', $ts));
        self::assertSame('Jun 15, 2024', $formatter->styled('friendly_short', $ts));
        self::assertSame('06-15-2024 12:00:00', $formatter->styled('us_datetime', $ts));
        self::assertSame('2024-06-15T12:00:00+00:00', $formatter->styled('iso8601', $ts));
        self::assertSame('Sat, 15 Jun 2024 12:00:00 +0000', $formatter->styled('rfc2822', $ts));
        self::assertSame('12:00:00', $formatter->styled('time_only', $ts));
    }

    public function testRelativeRoundsRatherThanTruncates(): void
    {
        // Every other relative() test sits in the middle of its bucket, where round(),
        // floor() and ceil() all agree. So none of them pinned which one is used. These
        // straddle the half: 89s must read "1 minute" (ceil would say 2) and 91s must
        // read "2 minutes" (floor would say 1). Same pair an hour up.
        $formatter = new DateFormatter(DateFormatter::FORMAT_RELATIVE, 'UTC');

        self::assertSame('1 minute ago', $formatter->relative(time() - 89));
        self::assertSame('2 minutes ago', $formatter->relative(time() - 91));
        self::assertSame('1 hour ago', $formatter->relative(time() - 5399));
        self::assertSame('2 hours ago', $formatter->relative(time() - 5401));
    }

    /**
     * The same half-boundary pair as above for the three long buckets, which had none:
     * the minute and hour arms were pinned and days, months and years were not, so their
     * divisors, their `round()` and their singular/plural test could each be changed with
     * the suite green. Each pair straddles the bucket's half. One second below it must
     * read singular, the half itself must read plural.
     */
    public function testRelativeRoundsAtEveryBucketBoundary(): void
    {
        $formatter = new DateFormatter(DateFormatter::FORMAT_RELATIVE, 'UTC');

        // Days: 1.5 days is 129,600s.
        self::assertSame('1 day ago', $this->renderRelative($formatter, 129599));
        self::assertSame('2 days ago', $this->renderRelative($formatter, 129600));

        // Months (30-day buckets): 1.5 months is 3,888,000s.
        self::assertSame('1 month ago', $this->renderRelative($formatter, 3887999));
        self::assertSame('2 months ago', $this->renderRelative($formatter, 3888000));

        // Years (365-day buckets): 1.5 years is 47,304,000s.
        self::assertSame('1 year ago', $this->renderRelative($formatter, 47303999));
        self::assertSame('2 years ago', $this->renderRelative($formatter, 47304000));
    }

    /**
     * `relative()` reads `time()` itself, so an assertion that straddles a bucket boundary
     * by one second would flip if the clock ticked between the test's call and the
     * subject's. Re-rendering while the second is unstable removes that without putting a
     * clock seam into the app's single date/time authority.
     *
     * @param int $secondsAgo Negative for a timestamp in the future.
     */
    private function renderRelative(DateFormatter $formatter, int $secondsAgo): string
    {
        do {
            $now = time();
            $rendered = $formatter->relative($now - $secondsAgo);
        } while ($now !== time());

        return $rendered;
    }

    /**
     * The bucket edges themselves. A day is where the hour arm stops. Read inclusively it
     * reports '24 hours ago' for a day-old file, which is the arm boundary nothing pinned.
     */
    public function testRelativeSwitchesBucketAtTheBoundaryItself(): void
    {
        $formatter = new DateFormatter(DateFormatter::FORMAT_RELATIVE, 'UTC');

        self::assertSame('59 minutes ago', $this->renderRelative($formatter, 3540));
        self::assertSame('1 hour ago', $this->renderRelative($formatter, 3600));
        self::assertSame('23 hours ago', $this->renderRelative($formatter, 82800));
        self::assertSame('1 day ago', $this->renderRelative($formatter, 86400));
    }

    /**
     * The future prefix and the 'now' shortcut. A timestamp inside the one-minute window
     * is 'now' in both directions, never 'in now'. One exactly on the minute boundary is
     * past the shortcut, so it takes the prefix.
     */
    public function testTheJustNowWindowIsNeverPrefixedButTheMinuteBoundaryIs(): void
    {
        $formatter = new DateFormatter(DateFormatter::FORMAT_RELATIVE, 'UTC');

        self::assertSame('now', $this->renderRelative($formatter, -30));
        self::assertSame('now', $this->renderRelative($formatter, 30));
        self::assertSame('in 1 minute', $this->renderRelative($formatter, -60));
        self::assertSame('1 minute ago', $this->renderRelative($formatter, 60));
    }

    public function testRelativeMonthsAndYears(): void
    {
        // The month and year arms of relative() were unasserted. The existing tests
        // stop at days, so the two longest buckets could return anything.
        $formatter = new DateFormatter(DateFormatter::FORMAT_RELATIVE, 'UTC');

        self::assertSame('1 month ago', $formatter->relative(time() - 2592000));
        self::assertSame('2 months ago', $formatter->relative(time() - 5184000));
        self::assertSame('1 year ago', $formatter->relative(time() - 31536000));
        self::assertSame('2 years ago', $formatter->relative(time() - 63072000));
        self::assertSame('in 2 months', $formatter->relative(time() + 5184000));
        self::assertSame('in 2 years', $formatter->relative(time() + 63072000));
    }

    // ---------------------------------------------------------------
    //  periodLabel(). Bucket labels
    // ---------------------------------------------------------------

    public function testPeriodLabelDay(): void
    {
        $formatter = new DateFormatter(DateFormatter::FORMAT_RELATIVE, 'UTC');
        self::assertSame('2024-06-15', $formatter->periodLabel(1718452800, 1718539200, 'day'));
    }

    public function testPeriodLabelWeek(): void
    {
        // Week buckets read as a single (start) date. The "2024-06-15 → 2024-06-16"
        // range form was noisy in the chart legend and folder table.
        $formatter = new DateFormatter(DateFormatter::FORMAT_RELATIVE, 'UTC');
        self::assertSame('2024-06-15', $formatter->periodLabel(1718452800, 1718539200, 'week'));
    }

    public function testPeriodLabelMonth(): void
    {
        $formatter = new DateFormatter(DateFormatter::FORMAT_RELATIVE, 'UTC');
        self::assertSame('2024-06', $formatter->periodLabel(1718452800, 1718539200, 'month'));
    }

    public function testPeriodLabelYear(): void
    {
        $formatter = new DateFormatter(DateFormatter::FORMAT_RELATIVE, 'UTC');
        self::assertSame('2024', $formatter->periodLabel(1718452800, 1718539200, 'year'));
    }

    /**
     * The granularity arrives as a string from the chart's query parameters, so an
     * unrecognized one must fall back to the day label rather than throw. A `match` with
     * no default is an unhandled-match error on the request thread.
     */
    public function testPeriodLabelFallsBackToTheDayLabelForAnUnknownGranularity(): void
    {
        $formatter = new DateFormatter(DateFormatter::FORMAT_RELATIVE, 'UTC');
        self::assertSame('2024-06-15', $formatter->periodLabel(1718452800, 1718539200, 'fortnight'));
    }

    // ---------------------------------------------------------------
    //  The pieces the tests above reached but never asserted whole
    // ---------------------------------------------------------------

    /**
     * The whole element, not three separate substrings: the visible text is the one part
     * of a `<time>` that a reader actually sees, and it could be dropped entirely with
     * the datetime attribute, the title and the closing tag all still asserted.
     */
    public function testEventHtmlRendersTheCompleteTimeElement(): void
    {
        $formatter = new DateFormatter(DateFormatter::FORMAT_ISO, 'UTC');

        self::assertSame(
            '<time datetime="2024-06-15T12:00:00Z" data-tooltip="'
            . $formatter->relative(1718452800)
            . '">2024-06-15 12:00:00</time>',
            $formatter->eventHtml('2024-06-15 12:00:00'),
        );
    }

    /**
     * `event()` in locale mode must actually use the Intl formatter when there is one.
     * the whole point of the mode. The existing test only asserts the result is not the
     * fallback dash, which the absolute form also satisfies.
     */
    public function testLocaleModeUsesIntlWhenItIsAvailable(): void
    {
        if (!class_exists(\IntlDateFormatter::class)) {
            self::markTestSkipped('ext-intl is not loaded, so locale mode is the absolute form by design.');
        }

        $ts = 1718452800;
        $locale = new DateFormatter(DateFormatter::FORMAT_LOCALE, 'UTC');
        $absolute = (new DateFormatter(DateFormatter::FORMAT_ISO, 'UTC'))->event($ts);

        self::assertSame('2024-06-15 12:00:00', $absolute, 'the absolute form this must differ from');
        self::assertNotSame($absolute, $locale->event($ts));
        self::assertNotSame('—', $locale->event($ts));
    }

    /**
     * A Unix timestamp cast to a string is still that instant. strtotime() reads 1793673986 as
     * nothing and 1730490795 as a date in the year 0795, which is what File History showed as a
     * version's modified time.
     */
    public function testAStringOfDigitsIsAUnixTimestamp(): void
    {
        $formatter = new DateFormatter(DateFormatter::FORMAT_ISO, 'UTC');

        foreach ([1793673986, 1730490795, 1718452800] as $ts) {
            self::assertSame($formatter->absolute($ts), $formatter->absolute((string) $ts));
        }
        self::assertSame('2024-06-15 12:00:00', $formatter->absolute('1718452800'));
        self::assertSame('—', $formatter->absolute('0'));
    }

    /**
     * Zero means "absent" and is the only integer that does: it is how this codebase
     * spells an unset SQLite timestamp column. A negative one is a real instant before
     * the epoch and is rendered, not swallowed. The guard is `=== 0`, not `<= 0`.
     */
    public function testZeroIsAbsentButANegativeTimestampIsARealInstant(): void
    {
        $formatter = new DateFormatter(DateFormatter::FORMAT_ISO, 'UTC');

        self::assertSame('—', $formatter->absolute(0));
        self::assertSame('1969-12-31 23:59:59', $formatter->absolute(-1));
    }

    /**
     * String timestamps are naive UTC (SQLite's `CURRENT_TIMESTAMP`) and are parsed as UTC
     * whatever the process's own timezone is. Nothing held that: the development host runs with
     * `date.timezone=UTC`, so dropping the explicit ' UTC' changes no result here and
     * silently shifts every stored date on a deployment set to anything else.
     */
    public function testAStringTimestampIsReadAsUtcRegardlessOfTheProcessTimezone(): void
    {
        $original = date_default_timezone_get();
        date_default_timezone_set('America/New_York');

        try {
            $formatter = new DateFormatter(DateFormatter::FORMAT_ISO, 'UTC');

            self::assertSame('2024-06-15 12:00:00', $formatter->absolute('2024-06-15 12:00:00'));
            self::assertSame(
                '2024-06-15 14:00:00',
                (new DateFormatter(DateFormatter::FORMAT_ISO, 'Europe/Berlin'))->absolute('2024-06-15 12:00:00'),
            );
        } finally {
            date_default_timezone_set($original);
        }
    }

    public function testDateAndTimeNeverReadsRelative(): void
    {
        $moment = '2026-11-21 22:32:00';
        self::assertSame(['date' => '2026-11-21', 'time' => '14:32'], (new DateFormatter(DateFormatter::FORMAT_ISO, 'America/Los_Angeles'))->dateAndTime($moment));
        self::assertNull((new DateFormatter())->dateAndTime(''));

        $relative = (new DateFormatter(DateFormatter::FORMAT_RELATIVE, 'America/Los_Angeles', 'en-US'))->dateAndTime($moment);
        self::assertNotNull($relative);
        self::assertSame(class_exists(\IntlDateFormatter::class) ? 'Nov 21, 2026' : '2026-11-21', $relative['date']);
    }

    /** The Schedules page names a next run's weekday and date in the configured zone, and the year only when it is another one. */
    public function testWeekdayDateNamesTheLocalWeekdayAndAddsTheYearOnlyForAnotherYear(): void
    {
        $formatter = new DateFormatter(DateFormatter::FORMAT_RELATIVE, 'America/Los_Angeles');
        $thisYear = (int) gmdate('Y');

        // 08:30 UTC on the 1st is 00:30 or 01:30 on the 1st in Los Angeles, so pick a winter day.
        self::assertSame(
            (new \DateTimeImmutable($thisYear . '-01-05 00:30', new \DateTimeZone('America/Los_Angeles')))->format('l, F j') . ' at 00:30',
            $formatter->weekdayDate($thisYear . '-01-05 08:30:00'),
        );
        self::assertSame('Monday, January 7, 2030 at 00:30', $formatter->weekdayDate('2030-01-07 08:30:00'));
        self::assertSame('—', $formatter->weekdayDate(''));
    }

    /** A schedule's next run as the local calendar date, which the schedule editor starts a new choice on. */
    public function testLocalDateIsTheCalendarDateInTheConfiguredZone(): void
    {
        $formatter = new DateFormatter(DateFormatter::FORMAT_RELATIVE, 'America/Los_Angeles');

        self::assertSame('2026-11-30', $formatter->localDate('2026-11-30 08:30:00'));
        self::assertSame('2026-11-29', $formatter->localDate('2026-11-30 07:59:00'), 'The UTC date is a day ahead of the local one.');
        self::assertSame('', $formatter->localDate(null));
        self::assertSame('', $formatter->localDate('not a time'));
    }
}
