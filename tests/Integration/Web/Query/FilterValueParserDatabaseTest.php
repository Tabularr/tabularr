<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Query;

use App\Core\Database\SqlFragment;
use App\Core\Database\SqlPlaceholderAllocator;
use App\MediaTable\Fields\FilterValueParser;
use App\Web\Query\FilterValueConditions;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Web\SearchDatabaseTest;

/** Pins normalized filter values through bound comparisons with real library rows. */
final class FilterValueParserDatabaseTest extends SearchDatabaseTest
{
    /**
     * @param list<string> $input
     * @param list<string> $expected
     */
    #[DataProvider('values')]
    public function testNormalizedRows(?string $type, bool $strict, array $input, array $expected): void
    {
        $numeric = $strict && $type !== null;
        $size = isset($expected[0]) && is_numeric($expected[0]) ? (float) $expected[0] : 1;
        $this->title(1, 'Filter target', [], $expected[0] ?? 'No normalized value', $size);
        $this->title(2, 'Filter decoy', [], 'Other value', $size + 1);
        $metadata = $type === null ? null : ['type' => $type];
        // The filename fixture stores normalized epoch values rather than datetime text.
        if ($metadata !== null && $type === 'unix_timestamp') {
            $metadata['epoch_stored'] = true;
        }
        $normalized = FilterValueParser::normalizeValuesForField($input, $metadata, $strict);
        $condition = $numeric
            ? FilterValueConditions::buildExpressionCondition('mf.file_size', 'eq', $input, $metadata, new SqlPlaceholderAllocator())
            : FilterValueConditions::buildColumnCondition('mf.filename', 'eq', $input, $metadata, new SqlPlaceholderAllocator());
        $expectedIds = $numeric && $expected === [] ? [1, 2] : [1];
        self::assertSame(
            [$expected, $expectedIds],
            [$normalized, array_column($this->rows($condition ?? SqlFragment::raw('1 = 1'), true), 'id')],
        );
    }

    /** @return iterable<string, array{?string, bool, list<string>, list<string>}> */
    public static function values(): iterable
    {
        foreach (['k', 'm', 'g', 't', 'p', 'kb', 'mb', 'gb', 'tb', 'pb', 'kib', 'mib', 'gib', 'tib', 'pib'] as $i => $unit) {
            $power = $i < 10 ? $i % 5 + 1 : $i - 9;
            $base = $i < 10 ? 1000 : 1024;
            yield 'bytes ' . $unit => ['bytes', true, ['1' . strtoupper($unit)], [(string) ($base ** $power)]];
        }
        yield 'bytes remove spaces and commas' => ['bytes', true, [' 1,000.5 KB '], ['1000500']];
        yield 'bytes round numeric' => ['bytes', true, ['1.6'], ['2']];
        foreach (['bps' => '2', 'kbps' => '2000', 'mbps' => '2000000', 'gbps' => '2000000000',
            'kb/s' => '2000', 'kbit/s' => '2000', 'kbits/s' => '2000'] as $unit => $number) {
            yield 'bitrate ' . $unit => ['bitrate', true, ['2' . strtoupper($unit)], [$number]];
        }
        yield 'bitrate numeric rounding' => ['bitrate', true, ['1,234.5'], ['1235']];
        yield 'seconds numeric' => ['seconds', true, ['1.5'], ['1.5']];
        yield 'seconds days hours minutes seconds' => ['seconds', true, ['1d 2h 3m 4s'], ['93784']];
        yield 'minutes numeric remains minutes' => ['minutes', true, ['1.5'], ['1.5']];
        yield 'minutes convert duration' => ['minutes', true, ['1h30m'], ['90']];
        foreach ([
            [['d', 'day', 'days'], '86400', '1440'],
            [['h', 'hr', 'hrs', 'hour', 'hours'], '3600', '60'],
            [['m', 'min', 'mins', 'minute', 'minutes'], '60', '1'],
            [['s', 'sec', 'secs', 'second', 'seconds'], '1', '0.016666666666667'],
        ] as [$units, $seconds, $minutes]) {
            foreach ($units as $unit) {
                yield 'seconds unit ' . $unit => ['seconds', true, ['1' . $unit], [$seconds]];
                yield 'minutes unit ' . $unit => ['minutes', true, ['1' . $unit], [$minutes]];
            }
        }
        foreach ([
            '2mins' => ['120', '2'],
            '3seconds' => ['3', '0.05'],
            '1h30m' => ['5400', '90'],
            '1 hour 30 minutes' => ['5400', '90'],
            '1day2hours3minutes4seconds' => ['93784', '1563.0666666667'],
            ' 1.5 HOURS 30 MINUTES ' => ['7200', '120'],
        ] as $raw => [$seconds, $minutes]) {
            yield 'seconds duration ' . $raw => ['seconds', true, [$raw], [$seconds]];
            yield 'minutes duration ' . $raw => ['minutes', true, [$raw], [$minutes]];
        }
        foreach (['1daysx', 'x1hours', '1hourx30minutes', '1seconds30'] as $raw) {
            yield 'seconds invalid duration ' . $raw => ['seconds', true, [$raw], []];
            yield 'minutes invalid duration ' . $raw => ['minutes', true, [$raw], []];
        }
        yield 'timestamp numeric rounding' => ['unix_timestamp', true, ['1.6'], ['2']];
        yield 'timestamp explicit UTC' => ['unix_timestamp', true, ['1970-01-02 00:00:00 UTC'], ['86400']];
        yield 'default strict numeric' => ['number', true, [' 1.5 '], ['1.5']];
        yield 'missing metadata preserves whitespace' => [null, true, ['  raw  '], ['  raw  ']];
        yield 'empty values' => ['bytes', true, [], []];
        yield 'empty and whitespace' => ['seconds', true, ['', " \t\n "], []];
        foreach (['bytes' => '2XB', 'bitrate' => '2XBPS', 'seconds' => '1hgarbage',
            'minutes' => 'garbage', 'unix_timestamp' => 'not-a-date', 'number' => 'abc'] as $type => $raw) {
            yield $type . ' strict malformed' => [$type, true, [$raw], []];
            yield $type . ' relaxed malformed' => [$type, false, [' ' . $raw . ' '], [$raw]];
        }
        yield 'bytes empty compact value' => ['bytes', true, [','], []];
        yield 'bitrate empty compact value' => ['bitrate', true, [','], []];
        yield 'seconds no duration token' => ['seconds', true, ['invalid'], []];
        yield 'mixed values preserve order' => ['bytes', true, ['bad', '1KB', '', '2KB'], ['1000', '2000']];
        yield 'text SQL payload' => ['text', false, ["x' OR 1=1 --"], ["x' OR 1=1 --"]];
        yield 'text unicode and LIKE characters' => ['text', false, ['東京%_\\'], ['東京%_\\']];
    }

    /**
     * Numeric filters consume normalized byte values and ignore malformed range values.
     * @param list<string> $values
     * @param list<int> $expected
     */
    #[DataProvider('numericFilters')]
    public function testNumericFilterRows(string $operator, array $values, array $expected): void
    {
        $this->title(1, 'Small file', [], null, 2000);
        $this->title(2, 'Large file', [], null, 3000);
        $condition = FilterValueConditions::buildColumnCondition(
            'mf.file_size',
            $operator,
            $values,
            ['type' => 'bytes'],
            new SqlPlaceholderAllocator(),
        ) ?? SqlFragment::raw('1 = 1');
        self::assertSame($expected, array_column($this->rows($condition, true), 'id'));
    }

    /** @return iterable<string, array{string, list<string>, list<int>}> */
    public static function numericFilters(): iterable
    {
        yield 'human units equality' => ['eq', ['2KB'], [1]];
        yield 'human units range' => ['gt', ['2KB'], [2]];
        yield 'negated human units' => ['neq', ['2KB'], [2]];
        yield 'malformed equality matches nothing' => ['eq', ['2XB'], []];
        yield 'malformed range compiles no condition' => ['gt', ['2XB'], [1, 2]];
        yield 'malformed and valid equality' => ['eq', ['2XB', '2KB'], [1]];
    }
}
