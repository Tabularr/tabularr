<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Utils;

use App\Core\Utils\Cast;
use PHPUnit\Framework\TestCase;

final class CastTest extends TestCase
{
    // ---------------------------------------------------------------
    //  toInt
    // ---------------------------------------------------------------

    public function testToIntFromInt(): void
    {
        self::assertSame(42, Cast::toInt(42));
    }

    public function testToIntFromFloat(): void
    {
        self::assertSame(3, Cast::toInt(3.99));
    }

    /**
     * A JSON number past the 64 bits of a whole number decodes as a float, and PHP turns such a
     * float into an arbitrary whole number, so it reads as no number at all.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('numbersNoWholeNumberHolds')]
    public function testToIntFromANumberNoWholeNumberHoldsReturnsDefault(mixed $value): void
    {
        self::assertSame(7, Cast::toInt($value, 7));
        self::assertNull(Cast::toIntOrNull($value));
        self::assertNull(Cast::toPositiveIntOrNull($value));
    }

    /** @return iterable<string, array{mixed}> */
    public static function numbersNoWholeNumberHolds(): iterable
    {
        yield 'a float past the range' => [1.0e30];
        yield 'a negative float past the range' => [-1.0e30];
        yield 'the first float past the range' => [9223372036854775808.0];
        yield 'not a number' => [NAN];
        yield 'infinity' => [INF];
        yield 'digits past the range' => ['99999999999999999999'];
        yield 'an exponent past the range' => ['1e30'];
        yield 'what a JSON answer decodes to' => [json_decode('123456789012345678901234567890')];
    }

    public function testToIntKeepsTheLargestAndSmallestWholeNumbers(): void
    {
        self::assertSame(PHP_INT_MAX, Cast::toInt((string) PHP_INT_MAX));
        self::assertSame(PHP_INT_MIN, Cast::toInt((string) PHP_INT_MIN));
        self::assertSame(PHP_INT_MIN, Cast::toIntOrNull(-9223372036854775808.0));
        self::assertSame(1000000000000, Cast::toInt(1.0e12));
        self::assertSame(12, Cast::toInt('12.9'));
    }

    public function testToIntFromNumericString(): void
    {
        self::assertSame(100, Cast::toInt('100'));
    }

    public function testToIntFromNonNumericStringReturnsDefault(): void
    {
        self::assertSame(0, Cast::toInt('hello'));
        self::assertSame(5, Cast::toInt('hello', 5));
    }

    public function testToIntFromNullReturnsDefault(): void
    {
        self::assertSame(0, Cast::toInt(null));
        self::assertSame(99, Cast::toInt(null, 99));
    }

    public function testToIntFromArrayReturnsDefault(): void
    {
        self::assertSame(0, Cast::toInt([1, 2, 3]));
    }

    public function testToIntFromBoolReturnsDefault(): void
    {
        self::assertSame(0, Cast::toInt(true));
    }

    // ---------------------------------------------------------------
    //  toIntOrNull
    // ---------------------------------------------------------------

    public function testToIntOrNullFromInt(): void
    {
        self::assertSame(42, Cast::toIntOrNull(42));
    }

    public function testToIntOrNullFromNumericString(): void
    {
        self::assertSame(100, Cast::toIntOrNull('100'));
    }

    public function testToIntOrNullFromUnconvertibleReturnsNull(): void
    {
        self::assertNull(Cast::toIntOrNull('hello'));
        self::assertNull(Cast::toIntOrNull(null));
        self::assertNull(Cast::toIntOrNull([]));
    }

    // ---------------------------------------------------------------
    //  toPositiveIntOrNull
    // ---------------------------------------------------------------

    public function testToPositiveIntOrNullFromPositiveInt(): void
    {
        self::assertSame(5, Cast::toPositiveIntOrNull(5));
    }

    public function testToPositiveIntOrNullFromZeroReturnsNull(): void
    {
        self::assertNull(Cast::toPositiveIntOrNull(0));
    }

    public function testToPositiveIntOrNullFromNegativeReturnsNull(): void
    {
        self::assertNull(Cast::toPositiveIntOrNull(-1));
    }

    public function testToPositiveIntOrNullFromUnconvertibleReturnsNull(): void
    {
        self::assertNull(Cast::toPositiveIntOrNull('hello'));
        self::assertNull(Cast::toPositiveIntOrNull(null));
    }

    // ---------------------------------------------------------------
    //  toFloat
    // ---------------------------------------------------------------

    public function testToFloatFromInt(): void
    {
        self::assertSame(42.0, Cast::toFloat(42));
    }

    public function testToFloatFromFloat(): void
    {
        self::assertSame(3.14, Cast::toFloat(3.14));
    }

    public function testToFloatFromNumericString(): void
    {
        self::assertSame(1.5, Cast::toFloat('1.5'));
    }

    public function testToFloatFromUnconvertibleReturnsDefault(): void
    {
        self::assertSame(0.0, Cast::toFloat('hello'));
        self::assertSame(9.5, Cast::toFloat(null, 9.5));
    }

    // ---------------------------------------------------------------
    //  toFloatOrNull
    // ---------------------------------------------------------------

    public function testToFloatOrNullFromNumbers(): void
    {
        self::assertSame(42.0, Cast::toFloatOrNull(42));
        self::assertSame(3.14, Cast::toFloatOrNull(3.14));
    }

    public function testToFloatOrNullFromNumericString(): void
    {
        self::assertSame(7676.251, Cast::toFloatOrNull('7676.251'));
    }

    public function testToFloatOrNullFromUnconvertibleReturnsNull(): void
    {
        self::assertNull(Cast::toFloatOrNull('hello'));
        self::assertNull(Cast::toFloatOrNull(''));
        self::assertNull(Cast::toFloatOrNull(null));
        self::assertNull(Cast::toFloatOrNull([]));
    }

    // ---------------------------------------------------------------
    //  toString
    // ---------------------------------------------------------------

    public function testToStringFromString(): void
    {
        self::assertSame('hello', Cast::toString('hello'));
    }

    public function testToStringFromInt(): void
    {
        self::assertSame('42', Cast::toString(42));
    }

    public function testToStringFromFloat(): void
    {
        self::assertSame('3.14', Cast::toString(3.14));
    }

    public function testToStringFromStringable(): void
    {
        $stringable = new class implements \Stringable {
            public function __toString(): string
            {
                return 'stringable-result';
            }
        };
        self::assertSame('stringable-result', Cast::toString($stringable));
    }

    public function testToStringFromArrayReturnsDefault(): void
    {
        self::assertSame('', Cast::toString([1, 2, 3]));
        self::assertSame('fallback', Cast::toString([], 'fallback'));
    }

    public function testToStringFromNullReturnsDefault(): void
    {
        self::assertSame('', Cast::toString(null));
        self::assertSame('N/A', Cast::toString(null, 'N/A'));
    }

    // ---------------------------------------------------------------
    //  toStringOrNull
    // ---------------------------------------------------------------

    public function testToStringOrNullFromString(): void
    {
        self::assertSame('hello', Cast::toStringOrNull('hello'));
    }

    public function testToStringOrNullFromEmptyStringReturnsNull(): void
    {
        self::assertNull(Cast::toStringOrNull(''));
    }

    public function testToStringOrNullFromUnconvertibleReturnsNull(): void
    {
        self::assertNull(Cast::toStringOrNull(null));
        self::assertNull(Cast::toStringOrNull([]));
    }

    // ---------------------------------------------------------------
    //  toBool
    // ---------------------------------------------------------------

    public function testToBoolFromBool(): void
    {
        self::assertTrue(Cast::toBool(true));
        self::assertFalse(Cast::toBool(false));
    }

    public function testToBoolFromTruthyInt(): void
    {
        self::assertTrue(Cast::toBool(1));
        self::assertTrue(Cast::toBool(42));
        self::assertTrue(Cast::toBool(-1));
    }

    public function testToBoolFromFalsyInt(): void
    {
        self::assertFalse(Cast::toBool(0));
    }

    public function testToBoolFromTruthyStrings(): void
    {
        self::assertTrue(Cast::toBool('1'));
        self::assertTrue(Cast::toBool('true'));
        self::assertTrue(Cast::toBool('yes'));
        self::assertTrue(Cast::toBool('on'));
        self::assertTrue(Cast::toBool('  TRUE  ')); // trim + lower
    }

    public function testToBoolFromNonTruthyStrings(): void
    {
        self::assertFalse(Cast::toBool('0'));
        self::assertFalse(Cast::toBool('false'));
        self::assertFalse(Cast::toBool('no'));
        self::assertFalse(Cast::toBool(''));
    }

    public function testToBoolFromUnconvertibleReturnsDefault(): void
    {
        self::assertFalse(Cast::toBool(null));
        self::assertTrue(Cast::toBool(null, true));
        self::assertFalse(Cast::toBool([]));
    }

    // ---------------------------------------------------------------
    //  toBoolOrNull
    // ---------------------------------------------------------------

    public function testToBoolOrNullFromBool(): void
    {
        self::assertTrue(Cast::toBoolOrNull(true));
        self::assertFalse(Cast::toBoolOrNull(false));
    }

    public function testToBoolOrNullFromNumbers(): void
    {
        self::assertTrue(Cast::toBoolOrNull(1));
        self::assertTrue(Cast::toBoolOrNull(42));
        self::assertFalse(Cast::toBoolOrNull(0));
        self::assertFalse(Cast::toBoolOrNull(0.0));
    }

    public function testToBoolOrNullFromTruthyStrings(): void
    {
        self::assertTrue(Cast::toBoolOrNull('1'));
        self::assertTrue(Cast::toBoolOrNull('true'));
        self::assertTrue(Cast::toBoolOrNull('yes'));
        self::assertTrue(Cast::toBoolOrNull('Yes')); // MediaInfo flag
        self::assertTrue(Cast::toBoolOrNull('on'));
        self::assertTrue(Cast::toBoolOrNull('  YES  ')); // trim + lower
    }

    public function testToBoolOrNullFromFalsyStrings(): void
    {
        self::assertFalse(Cast::toBoolOrNull('0'));
        self::assertFalse(Cast::toBoolOrNull('false'));
        self::assertFalse(Cast::toBoolOrNull('no'));
        self::assertFalse(Cast::toBoolOrNull('No')); // MediaInfo flag
        self::assertFalse(Cast::toBoolOrNull('off'));
    }

    public function testToBoolOrNullFromUnrecognizedReturnsNull(): void
    {
        self::assertNull(Cast::toBoolOrNull(null));
        self::assertNull(Cast::toBoolOrNull(''));
        self::assertNull(Cast::toBoolOrNull('   '));
        self::assertNull(Cast::toBoolOrNull('maybe'));
        self::assertNull(Cast::toBoolOrNull([]));
    }

    /**
     * A non-numeric string is not a number, and the caller's default is what it becomes.
     * Both guards have to hold: `is_string() || is_numeric()` casts 'abc' to 0.0, which
     * only differs from the default when the caller asked for one. And every caller that
     * bothers to pass a default did so because zero means something else.
     */
    public function testANonNumericStringFallsBackToTheCallersDefault(): void
    {
        self::assertSame(-1.0, Cast::toFloat('abc', -1.0));
        self::assertSame(-1.0, Cast::toFloat('', -1.0));
        self::assertSame(2.5, Cast::toFloat('2.5', -1.0));
    }

    /**
     * A hexadecimal number past the largest whole number is null, read without the notice PHP 8.6's
     * hexdec() raises for it, so the kernel's vsyscall page in /proc/self/smaps reads quietly.
     */
    public function testHexToIntOrNullReadsWholeNumbersAndRefusesTheRest(): void
    {
        $raised = [];
        set_error_handler(static function (int $level, string $message) use (&$raised): bool {
            $raised[] = $message;

            return true;
        });
        try {
            self::assertSame(0x7f3c00123000, Cast::hexToIntOrNull('7f3c00123000'));
            self::assertSame(PHP_INT_MAX, Cast::hexToIntOrNull('7fffffffffffffff'));
            self::assertSame(PHP_INT_MAX, Cast::hexToIntOrNull('0007FFFFFFFFFFFFFFF'));
            self::assertSame(0, Cast::hexToIntOrNull('0'));
            self::assertNull(Cast::hexToIntOrNull('8000000000000000'));
            self::assertNull(Cast::hexToIntOrNull('ffffffffff600000'));
            self::assertNull(Cast::hexToIntOrNull('1ffffffffffffffff'));
            self::assertNull(Cast::hexToIntOrNull(''));
            self::assertNull(Cast::hexToIntOrNull('0x1f'));
            self::assertNull(Cast::hexToIntOrNull('12g4'));
        } finally {
            restore_error_handler();
        }
        self::assertSame([], $raised);
    }
}
