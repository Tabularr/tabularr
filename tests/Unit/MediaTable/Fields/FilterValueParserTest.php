<?php

declare(strict_types=1);

namespace Tests\Unit\MediaTable\Fields;

use App\MediaTable\Fields\FilterValueParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * Checks catalog value parsing across unit aliases and invalid input.
 */
final class FilterValueParserTest extends TestCase
{
    /** @return iterable<string, array{string, string|null}> a value and the day it names */
    public static function dayProvider(): iterable
    {
        yield 'a date' => ['2025-08-31', '2025-08-31'];
        yield 'a date in words' => ['Aug 31 2025', '2025-08-31'];
        yield 'a date with spaces' => [' 2025-08-31 ', '2025-08-31'];
        yield 'a date in a zone' => ['2025-08-31[Asia/Tokyo]', '2025-08-31'];
        yield 'a date that names its zone' => ['2025-08-31 UTC', '2025-08-31'];
        yield 'a day after a date' => ['2025-08-31 +1 day', '2025-09-01'];
        yield 'a time' => ['2025-08-31 00:00', null];
        yield 'a time before now' => ['7 days ago', null];
        yield 'now' => ['now', null];
        yield 'midnight' => ['midnight', null];
        yield 'noon today' => ['today noon', null];
        yield 'a time on a named day' => ['yesterday 00:00', null];
        yield 'hours after a date' => ['2025-08-31 +3 hours', null];
        yield 'a Unix time' => ['1756598400', null];
        yield 'an RFC 3339 instant' => ['2025-08-31T00:00:00Z', null];
        yield 'no date' => ['garbage', null];
        yield 'an unknown zone' => ['2025-08-31[Nowhere/Here]', null];
    }

    #[DataProvider('dayProvider')]
    public function testADateWithNoTimeIsADay(string $value, ?string $day): void
    {
        self::assertSame($day, FilterValueParser::span($value)?->day);
    }

    #[TestWith(['today'])]
    #[TestWith(['Yesterday'])]
    #[TestWith(['last monday'])]
    public function testADayNamedFromTodayIsThatDay(string $value): void
    {
        // Read again when midnight came between the two readings.
        do {
            $day = date('Y-m-d', (int) strtotime($value));
            $read = FilterValueParser::span($value)?->day;
        } while ($day !== date('Y-m-d', (int) strtotime($value)));

        self::assertSame($day, $read);
    }

    /** @return iterable<string, array{string, string|null, string|null}> a value, its first day, and the day after it */
    public static function spanProvider(): iterable
    {
        yield 'a month' => ['2025-02', '2025-02-01', '2025-03-01'];
        yield 'a month of one digit' => ['2025-2', '2025-02-01', '2025-03-01'];
        yield 'December into January' => ['2025-12', '2025-12-01', '2026-01-01'];
        yield 'a leap February' => ['2024-02', '2024-02-01', '2024-03-01'];
        yield 'a month in a zone' => ['2025-02[Asia/Tokyo]', '2025-02-01', '2025-03-01'];
        yield 'a month that names its zone' => ['2025-02 UTC', '2025-02-01', '2025-03-01'];
        yield 'a year' => ['2025', '2025-01-01', '2026-01-01'];
        yield 'a year with spaces' => [' 2025 ', '2025-01-01', '2026-01-01'];
        yield 'a year in a zone' => ['2025[Asia/Tokyo]', '2025-01-01', '2026-01-01'];
        yield 'a year that names its zone' => ['2025 UTC', '2025-01-01', '2026-01-01'];
        yield 'the first year' => ['1000', '1000-01-01', '1001-01-01'];
        yield 'the last year' => ['9999', '9999-01-01', '9999-12-32'];
        yield 'the last day' => ['9999-12-31', '9999-12-31', '9999-12-32'];
        yield 'a year before 1000' => ['0999', null, null];
        yield 'three digits' => ['999', null, null];
        yield 'five digits' => ['10000', null, null];
        yield 'a signed number' => ['-2025', null, null];
        yield 'a fraction' => ['2025.0', null, null];
        yield 'no month' => ['2025-13', null, null];
        yield 'month 0' => ['2025-00', null, null];
        yield 'a month in no zone' => ['2025-01 garbage', null, null];
    }

    #[DataProvider('spanProvider')]
    public function testAMonthAndAYearAreWholeSpans(string $value, ?string $first, ?string $after): void
    {
        $span = FilterValueParser::span($value);

        self::assertSame([$first, $after], [$span?->day, $span?->nextDay]);
    }

    /** A plain number that is no year is a Unix time, and a month that is none is no date. */
    public function testAnyOtherNumberIsAUnixTime(): void
    {
        $read = static fn(string $value): ?string => FilterValueParser::normalizeValuesForField([$value], ['type' => 'unix_timestamp'], true)[0] ?? null;

        self::assertSame(['999', '999', '10000', '2025', '1756598400', null, null], array_map($read, ['999', '0999', '10000', '2025.0', '1756598400', '2025-13', '2025-00']));
        self::assertSame((string) gmmktime(0, 0, 0, 1, 1, 2025), $read('2025 UTC'));
    }

    /**
     * Every zone PHP has, with the old names. Debian's PHP lists the system's zone files, which may
     * lack an old name and hold `leapseconds`, a file that is no zone.
     *
     * @return array<string, \DateTimeZone>
     */
    private static function zones(): array
    {
        $zones = [];
        foreach (\DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC) as $name) {
            $zone = @timezone_open($name);
            if ($zone === false) {
                self::assertNotContains($name, \DateTimeZone::listIdentifiers());
                continue;
            }
            $zones[$name] = $zone;
        }

        return $zones;
    }

    /** Every zone cuts a month and a year at its own midnights, so they end where the next start. */
    public function testEveryTimeZoneCutsItsOwnMonthAndYear(): void
    {
        foreach (self::zones() as $name => $zone) {
            foreach (['2025-12' => ['2025-12-01', '2026-01-01'], '2025-03' => ['2025-03-01', '2025-04-01'], '2025' => ['2025-01-01', '2026-01-01']] as $value => [$first, $after]) {
                $span = FilterValueParser::span(FilterValueParser::dateInZone((string) $value, $zone));
                self::assertSame(
                    [(new \DateTimeImmutable($first, $zone))->getTimestamp(), (new \DateTimeImmutable($after, $zone))->getTimestamp()],
                    [$span?->from, $span?->before],
                    $value . ' in ' . $name,
                );
            }
        }
    }

    /** Every zone an install may use cuts the day at its own midnights. */
    public function testEveryTimeZoneCutsItsOwnDay(): void
    {
        foreach (self::zones() as $name => $zone) {
            $day = FilterValueParser::span(FilterValueParser::dateInZone('2025-08-31', $zone));
            $start = new \DateTimeImmutable('2025-08-31 00:00:00', $zone);
            $end = new \DateTimeImmutable('2025-09-01 00:00:00', $zone);

            self::assertSame(
                [$start->getTimestamp(), $end->getTimestamp(), '2025-08-31', '2025-09-01'],
                [$day?->from, $day?->before, $day?->day, $day?->nextDay],
                $name,
            );
        }
    }

    /** Where the clocks change at midnight, the day starts at the first second it has. */
    public function testADayWithNoMidnightStartsAtItsFirstSecond(): void
    {
        $zone = new \DateTimeZone('America/Sao_Paulo');
        $changed = FilterValueParser::span(FilterValueParser::dateInZone('2018-11-04', $zone));
        $before = FilterValueParser::span(FilterValueParser::dateInZone('2018-11-03', $zone));

        self::assertNotNull($changed);
        self::assertNotNull($before);
        self::assertSame(23 * 3600, $changed->before - $changed->from);
        self::assertSame(24 * 3600, $before->before - $before->from);
        self::assertSame($before->before, $changed->from);
    }

    public function testAValueNamesTheZoneItIsReadInOnce(): void
    {
        $zone = new \DateTimeZone('America/Los_Angeles');

        self::assertSame('2025-08-31 14:30[America/Los_Angeles]', FilterValueParser::dateInZone('2025-08-31 14:30', $zone));
        self::assertSame((string) gmmktime(21, 30, 0, 8, 31, 2025), FilterValueParser::normalizeValuesForField(['2025-08-31 14:30[America/Los_Angeles]'], ['type' => 'unix_timestamp'], true)[0]);
        foreach (['2025-08-31[UTC]', '2025-08-31 UTC', '2025-08-31T00:00:00Z', '1756598400', 'garbage', ''] as $value) {
            self::assertSame($value, FilterValueParser::dateInZone($value, $zone));
        }
        self::assertSame(
            ['2025-08-31 UTC', '2025-08-31 +02:00', '2025-08-31', '2025-01', '2025-01 UTC', '2025', null],
            array_map(FilterValueParser::spanText(...), ['2025-08-31 UTC', '2025-08-31 +02:00', 'Aug 31 2025[America/Los_Angeles]', '2025-1[UTC]', '2025-01 UTC', '2025[America/Los_Angeles]', '2025-08-31 14:30']),
        );
    }

    #[DataProvider('quantityProvider')]
    public function testDisplayQuantitiesBecomeStoredValues(string $type, string $input, string $expected): void
    {
        self::assertSame([$expected], FilterValueParser::normalizeValuesForField([$input], ['type' => $type], true));
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function quantityProvider(): iterable
    {
        yield 'raw byte rounding down' => ['bytes', '12.4', '12'];
        yield 'raw byte rounding up' => ['bytes', '12.6', '13'];
        yield 'byte grouping and case' => ['bytes', ' 1,250 KB ', '1250000'];
        foreach ([
            'k' => '1500', 'm' => '1500000', 'g' => '1500000000',
            't' => '1500000000000', 'p' => '1500000000000000',
            'kb' => '1500', 'mb' => '1500000', 'gb' => '1500000000',
            'tb' => '1500000000000', 'pb' => '1500000000000000',
            'kib' => '1536', 'mib' => '1572864', 'gib' => '1610612736',
            'tib' => '1649267441664', 'pib' => '1688849860263936',
        ] as $unit => $expected) {
            yield 'bytes ' . $unit => ['bytes', '1.5' . $unit, $expected];
        }
        yield 'raw bitrate rounding' => ['bitrate', '12.6', '13'];
        yield 'bitrate grouping and case' => ['bitrate', ' 1,250 Kbps ', '1250000'];
        foreach (['k' => '1500', 'm' => '1500000', 'g' => '1500000000'] as $unit => $expected) {
            foreach (['', 'bps', 'b/s', 'bit/s', 'bits/s'] as $suffix) {
                yield 'bitrate ' . $unit . $suffix => ['bitrate', '1.5' . $unit . $suffix, $expected];
            }
        }
        yield 'unscaled bitrate' => ['bitrate', '12.6bps', '13'];
        yield 'raw fractional seconds' => ['seconds', '1.25', '1.25'];
        yield 'raw fractional minutes' => ['minutes', '1.25', '1.25'];
        yield 'compound duration' => ['seconds', '1d 2h 3m 4.5s', '93784.5'];
        yield 'compound minutes' => ['minutes', '1h 30m 30s', '90.5'];
        foreach ([
            'd' => '129600', 'day' => '129600', 'days' => '129600',
            'h' => '5400', 'hr' => '5400', 'hrs' => '5400', 'hour' => '5400', 'hours' => '5400',
            'm' => '90', 'min' => '90', 'mins' => '90', 'minute' => '90', 'minutes' => '90',
            's' => '1.5', 'sec' => '1.5', 'secs' => '1.5', 'second' => '1.5', 'seconds' => '1.5',
        ] as $unit => $expected) {
            yield 'seconds ' . $unit => ['seconds', '1.5' . $unit, $expected];
        }
        yield 'negative epoch rounding' => ['unix_timestamp', '-12.6', '-13'];
        yield 'UTC date' => ['unix_timestamp', '1970-01-02T00:00:00Z', '86400'];
        yield 'unknown numeric type' => ['integer', ' -2.5 ', '-2.5'];
        // A value past the largest stored number keeps its sign, so a size above it matches nothing.
        yield 'bytes past the largest number' => ['bytes', '10000PB', (string) PHP_INT_MAX];
        yield 'raw bytes past the largest number' => ['bytes', '1e20', (string) PHP_INT_MAX];
        yield 'bitrate past the largest number' => ['bitrate', '99999999999G', (string) PHP_INT_MAX];
        yield 'epoch past the smallest number' => ['unix_timestamp', '-1e20', (string) PHP_INT_MIN];
    }

    #[DataProvider('invalidProvider')]
    public function testInvalidQuantitiesAreRejectedOnlyForNumericComparisons(string $type, string $input): void
    {
        self::assertSame([], FilterValueParser::normalizeValuesForField([$input], ['type' => $type], true));
        self::assertSame([trim($input)], FilterValueParser::normalizeValuesForField([$input], ['type' => $type], false));
    }

    /** @return iterable<string, array{string, string}> */
    public static function invalidProvider(): iterable
    {
        yield 'unknown byte unit' => ['bytes', ' 2XB '];
        yield 'byte leading garbage' => ['bytes', 'x1KB'];
        yield 'byte trailing garbage' => ['bytes', '1KBx'];
        yield 'unknown bitrate unit' => ['bitrate', '2tbps'];
        yield 'duration leading garbage' => ['seconds', 'x1h'];
        yield 'duration trailing garbage' => ['seconds', '1hx'];
        yield 'duration interior garbage' => ['seconds', '1hX2m'];
        yield 'duration no unit' => ['seconds', 'not-a-duration'];
        yield 'invalid minutes' => ['minutes', '1hx'];
        yield 'invalid date' => ['unix_timestamp', 'not-a-date'];
        yield 'unknown nonnumeric type' => ['unknown', 'word'];
    }

    /** A date rule takes a day, or a time by how far it is from now, and nothing else PHP reads. */
    public function testOnlyADateIsADate(): void
    {
        $reads = static fn(string $value): bool => FilterValueParser::normalizeValuesForField([$value], ['type' => 'unix_timestamp'], true) !== [];
        foreach ([
            '2025-01-10', '2025-01-10 14:30', '2025-01-10T14:30:00Z', '2025-01-10T14:30:00+02:00', '2025-01-10 Europe/Paris', '2025-01-10[Europe/Paris]', '2025-01', '2025', '2025 UTC',
            '10 Jan 2025', 'Jan 10', 'July 4th', '10/11/2025', '1.2.2025', '2025W05', '20250110T101010', 'Thu, 21 Dec 2000 16:07:07 +0200', '@1700000000',
            'now', 'today', 'midnight', 'noon', 'yesterday noon', 'tomorrow', '7 days ago', '1 hour ago[Europe/Paris]', '+1 week', 'last monday', 'sun', 'first day of next month', 'last day of february', '0', '-5', '1.5',
        ] as $date) {
            self::assertTrue($reads($date), $date);
        }
        foreach ([
            'x', 'X', 'z', 'UTC', 'est', 'Europe/Paris', '+05:00', 'gmt+5', '1080p', '1080i', '2160p', '720p', '4K', '2025x', 'h264', '10:30', '4am', 'T1030', 'back of 7pm', 'January', 'may', 'a year ago', 'ago',
            '2025-02-30', '2025-13', '0000-00-00', '2025-00-10', 'x[Europe/Paris]', '1080p[UTC]', '10:30[UTC]', 'garbage', '',
        ] as $text) {
            self::assertFalse($reads($text), $text);
            self::assertNull(FilterValueParser::span($text), $text);
        }
    }

    public function testNormalizationRetainsOrderAndSkipsEmptyOrInvalidValues(): void
    {
        $values = [' ', ' 1KB ', 'bad', '', ' 2KB '];

        self::assertSame(['1000', '2000'], FilterValueParser::normalizeValuesForField($values, ['type' => 'bytes'], true));
        self::assertSame(['1000', 'bad', '2000'], FilterValueParser::normalizeValuesForField($values, ['type' => 'bytes'], false));
        self::assertSame(['word', '42'], FilterValueParser::normalizeValuesForField([' word ', ' 42 '], [], false));
        self::assertSame(['42'], FilterValueParser::normalizeValuesForField([' word ', ' 42 '], [], true));
    }

    public function testMissingMetadataPreservesTheOriginalValuesAndKeys(): void
    {
        $values = [4 => ' ', 9 => ' 1KB '];

        self::assertSame($values, FilterValueParser::normalizeValuesForField($values, null, true));
        self::assertSame([], FilterValueParser::normalizeValuesForField([], ['type' => 'bytes'], true));
    }

    public function testFractionalUnitsRoundOnBothSidesOfTheHalfBoundary(): void
    {
        self::assertSame(['1', '2'], FilterValueParser::normalizeValuesForField(['0.0014KB', '0.0016KB'], ['type' => 'bytes'], true));
        self::assertSame(['1', '2'], FilterValueParser::normalizeValuesForField(['1.4bps', '1.6bps'], ['type' => 'bitrate'], true));
        self::assertSame(['1.5'], FilterValueParser::normalizeValuesForField(['1.50'], ['type' => 'seconds'], true));
        self::assertSame(['5400'], FilterValueParser::normalizeValuesForField(['1.5 HOURS'], ['type' => 'seconds'], true));
        self::assertSame([], FilterValueParser::normalizeValuesForField([','], ['type' => 'bytes'], true));
        self::assertSame([], FilterValueParser::normalizeValuesForField([','], ['type' => 'bitrate'], true));
    }

    /** @return iterable<string, array{string, int|null}> a value and how many years before this one it names */
    public static function relativeYearProvider(): iterable
    {
        yield 'this year' => ['this year', 0];
        yield 'last year' => ['last year', 1];
        yield 'one year ago' => ['1 year ago', 1];
        yield 'five years ago' => ['5 years ago', 5];
        yield 'any case and spaces' => ['  5   Years  AGO ', 5];
        yield 'in a zone' => ['5 years ago[America/Los_Angeles]', 5];
        yield 'no number' => ['years ago', null];
        yield 'no ago' => ['5 years', null];
        yield 'a fraction' => ['1.5 years ago', null];
        yield 'a negative number' => ['-5 years ago', null];
        yield 'one years' => ['1 years ago', null];
        yield 'five year' => ['5 year ago', null];
        yield 'days' => ['5 days ago', null];
        yield 'a year' => ['2020', null];
        yield 'an unknown zone' => ['5 years ago[Nowhere/Here]', null];
    }

    /** A relative year names this year, last year, or a whole number of years before this one. */
    #[DataProvider('relativeYearProvider')]
    public function testARelativeYearNamesAYearBeforeThisOne(string $value, ?int $back): void
    {
        $now = (int) gmmktime(12, 0, 0, 6, 15, 2026);

        self::assertSame($back === null ? null : 2026 - $back, FilterValueParser::relativeYear($value, $now));
    }

    /** This year is the year of the zone the value names, so a moment that is already next year there counts as next year. */
    public function testARelativeYearIsTheYearOfItsZone(): void
    {
        $newYearInTokyo = (int) gmmktime(16, 0, 0, 12, 31, 2026);

        self::assertSame(2027, FilterValueParser::relativeYear('this year[Asia/Tokyo]', $newYearInTokyo));
        self::assertSame(2026, FilterValueParser::relativeYear('this year[America/Los_Angeles]', $newYearInTokyo));
        self::assertSame(2022, FilterValueParser::relativeYear('5 years ago[Asia/Tokyo]', $newYearInTokyo));
    }

    /** A year field reads a relative year as the year it names, and a field that holds no year does not. */
    public function testAYearFieldReadsARelativeYear(): void
    {
        $year = ['type' => 'integer', 'year' => true];
        $thisYear = (int) date('Y');

        self::assertSame([(string) ($thisYear - 5), '2020'], FilterValueParser::normalizeValuesForField(['5 years ago', '2020'], $year, true));
        self::assertSame([(string) $thisYear], FilterValueParser::normalizeValuesForField(['this year'], $year, false));
        self::assertSame([], FilterValueParser::normalizeValuesForField(['5 years ago'], ['type' => 'integer'], true));
        self::assertSame([], FilterValueParser::normalizeValuesForField(['5 days ago'], $year, true));
    }

    /** A relative year names another year as the clock moves, so a count kept for it is kept under that time. */
    public function testARelativeYearNamesATimeFromNow(): void
    {
        $now = (int) gmmktime(12, 0, 0, 6, 15, 2026);

        self::assertNotNull(FilterValueParser::timeFromNow('5 years ago', $now));
        self::assertNotNull(FilterValueParser::timeFromNow('this year', $now));
        self::assertNotNull(FilterValueParser::timeFromNow('last year', $now));
    }
}
