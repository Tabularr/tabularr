<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Utils;

use App\Core\Utils\ByteFormatter;
use PHPUnit\Framework\TestCase;

final class ByteFormatterTest extends TestCase
{
    /**
     * The rows tests/js/byte-formatter.test.js also reads, so app/byte-formatter and this
     * class cannot drift apart.
     *
     * @return iterable<string, array{int, string, string, string}>
     */
    public static function sharedFormats(): iterable
    {
        $json = file_get_contents(dirname(__DIR__, 3) . '/Fixtures/byte-formats.json');
        self::assertNotFalse($json);
        /** @var list<array{bytes: int, format: string, rounded: string, staged: string}> $rows */
        $rows = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        self::assertCount(24, $rows);
        foreach ($rows as $row) {
            yield (string) $row['bytes'] => [$row['bytes'], $row['format'], $row['rounded'], $row['staged']];
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('sharedFormats')]
    public function testSharedFormats(int $bytes, string $format, string $rounded, string $staged): void
    {
        self::assertSame($format, $this->formatter->format($bytes));
        self::assertSame($rounded, $this->formatter->formatRounded($bytes));
        self::assertSame($staged, $this->formatter->formatStaged($bytes));
    }

    private ByteFormatter $formatter;

    protected function setUp(): void
    {
        parent::setUp();
        $this->formatter = new ByteFormatter();
    }

    /** The memory chip's format: whole units below a gigabyte, one decimal from one up. */
    public function testCompactDropsDecimalsBelowAGigabyteAndKeepsOneAbove(): void
    {
        self::assertSame('0 B', $this->formatter->formatCompact(0));
        self::assertSame('645 MB', $this->formatter->formatCompact((int) (645.4 * 1024 ** 2)));
        self::assertSame('1,023 MB', $this->formatter->formatCompact(1023 * 1024 ** 2));
        self::assertSame('1.0 GB', $this->formatter->formatCompact(1024 ** 3));
        self::assertSame('1.9 GB', $this->formatter->formatCompact((int) (1.86 * 1024 ** 3)));
    }

    public function testZeroAndNegativeAreZeroBytes(): void
    {
        self::assertSame('0 B', $this->formatter->format(0));
        self::assertSame('0 B', $this->formatter->format(-100));
    }

    public function testWholeBytesHaveNoDecimals(): void
    {
        self::assertSame('512 B', $this->formatter->format(512));
    }

    public function testLargerUnitsUseTwoDecimals(): void
    {
        self::assertSame('1.00 KB', $this->formatter->format(1024));
        self::assertSame('1.50 KB', $this->formatter->format(1536));
        self::assertSame('1.00 MB', $this->formatter->format(1024 ** 2));
        self::assertSame('1.00 GB', $this->formatter->format(1024 ** 3));
        self::assertSame('1.00 TB', $this->formatter->format(1024 ** 4));
    }

    public function testRoundedFormatUsesWholeUnits(): void
    {
        self::assertSame('2 KB', $this->formatter->formatRounded(1536));
        self::assertSame('6.46 TB', $this->formatter->format(7_100_000_000_000));
        self::assertSame('6 TB', $this->formatter->formatRounded(7_100_000_000_000));
    }

    public function testCapsAtTerabytes(): void
    {
        // Beyond TB it stays in TB rather than inventing a PB unit.
        self::assertStringEndsWith(' TB', $this->formatter->format(1024 ** 5));
    }

    public function testLastByteBelowAUnitStaysInTheSmallerUnit(): void
    {
        // The byte *below* the boundary is the only input that pins the log base:
        // every value the other tests use floors to the same power whether the base
        // is 1024 or 1023. At 1023 they disagree. 1023 B against a wrong "1.00 KB".
        self::assertSame('1,023 B', $this->formatter->format(1023));

        // And one unit up: a byte under 1 MB reads as "1,024.00 KB", not "1.00 MB".
        self::assertSame('1,024.00 KB', $this->formatter->format((1024 ** 2) - 1));
    }

    public function testNonExactMultipleAtAHighPowerPinsTheDivisor(): void
    {
        // Every other assertion here is an exact power, which is a FIXED POINT: a
        // wrong divisor (1023 or 1025) still rounds back to "1.00 TB" and the test
        // stays green. Only a non-exact multiple, high enough for the error to
        // survive two decimal places, actually holds the divisor.
        self::assertSame('1.50 TB', $this->formatter->format((int) (1.5 * 1024 ** 4)));
    }

    public function testMegabytesUseTwoDecimalsAtEverySize(): void
    {
        self::assertSame('0.00 MB', $this->formatter->formatMegabytes(0));
        self::assertSame('0.00 MB', $this->formatter->formatMegabytes(500));
        self::assertSame('0.50 MB', $this->formatter->formatMegabytes(524288));
        self::assertSame('1024.00 MB', $this->formatter->formatMegabytes(1073741824));
        self::assertSame('1.00 MB', $this->formatter->formatMegabytes(1024 * 1024));
        self::assertSame('2.50 MB', $this->formatter->formatMegabytes((int) (2.5 * 1024 * 1024)));
    }
}
