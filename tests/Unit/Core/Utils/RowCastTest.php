<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Utils;

use App\Core\Utils\RowCast;
use PHPUnit\Framework\TestCase;

final class RowCastTest extends TestCase
{
    use \Tests\Support\DataRoot\PinsADataRootForDiagnostics;

    //  int

    public function testIntFromInteger(): void
    {
        $this->assertSame(42, RowCast::int(42));
    }

    public function testIntFromNumericString(): void
    {
        $this->assertSame(42, RowCast::int('42'));
    }

    public function testIntFromFloat(): void
    {
        $this->assertSame(3, RowCast::int(3.14));
    }

    public function testIntFromNull(): void
    {
        $this->assertSame(0, RowCast::int(null));
    }

    public function testIntFromEmptyString(): void
    {
        $this->assertSame(0, RowCast::int(''));
    }

    public function testIntFromNonNumericString(): void
    {
        $this->assertSame(0, RowCast::int('hello'));
    }

    public function testIntFromArray(): void
    {
        $this->assertSame(0, RowCast::int(['a' => 1]));
    }

    //  nullableInt

    public function testNullableIntFromInteger(): void
    {
        $this->assertSame(42, RowCast::nullableInt(42));
    }

    public function testNullableIntFromNumericString(): void
    {
        $this->assertSame(42, RowCast::nullableInt('42'));
    }

    public function testNullableIntFromNull(): void
    {
        $this->assertNull(RowCast::nullableInt(null));
    }

    public function testNullableIntFromEmptyString(): void
    {
        $this->assertNull(RowCast::nullableInt(''));
    }

    public function testNullableIntFromNonNumericString(): void
    {
        $this->assertNull(RowCast::nullableInt('hello'));
    }

    //  string

    public function testStringFromString(): void
    {
        $this->assertSame('hello', RowCast::string('hello'));
    }

    public function testStringFromInteger(): void
    {
        $this->assertSame('42', RowCast::string(42));
    }

    public function testStringFromNull(): void
    {
        $this->assertSame('', RowCast::string(null));
    }

    public function testStringFromArray(): void
    {
        $this->assertSame('', RowCast::string(['a' => 1]));
    }

    //  nullableString

    public function testNullableStringFromString(): void
    {
        $this->assertSame('hello', RowCast::nullableString('hello'));
    }

    public function testNullableStringFromNull(): void
    {
        $this->assertNull(RowCast::nullableString(null));
    }

    public function testNullableStringFromEmptyString(): void
    {
        $this->assertNull(RowCast::nullableString(''));
    }

    public function testNullableStringFromWhitespaceOnly(): void
    {
        $this->assertNull(RowCast::nullableString('   '));
    }

    public function testNullableStringFromInteger(): void
    {
        $this->assertSame('42', RowCast::nullableString(42));
    }

    //  float

    public function testFloatFromFloat(): void
    {
        $this->assertSame(3.14, RowCast::float(3.14));
    }

    public function testFloatFromInteger(): void
    {
        $this->assertSame(42.0, RowCast::float(42));
    }

    public function testFloatFromNumericString(): void
    {
        $this->assertSame(3.14, RowCast::float('3.14'));
    }

    public function testFloatFromNull(): void
    {
        $this->assertSame(0.0, RowCast::float(null));
    }

    public function testFloatFromNonNumericString(): void
    {
        $this->assertSame(0.0, RowCast::float('hello'));
    }

    //  nullableFloat

    public function testNullableFloatFromFloat(): void
    {
        $this->assertSame(3.14, RowCast::nullableFloat(3.14));
    }

    public function testNullableFloatFromNull(): void
    {
        $this->assertNull(RowCast::nullableFloat(null));
    }

    public function testNullableFloatFromEmptyString(): void
    {
        $this->assertNull(RowCast::nullableFloat(''));
    }

    public function testNullableFloatFromNonNumericString(): void
    {
        $this->assertNull(RowCast::nullableFloat('hello'));
    }

    //  bool

    public function testBoolFromIntegerOne(): void
    {
        $this->assertTrue(RowCast::bool(1));
    }

    public function testBoolFromIntegerZero(): void
    {
        $this->assertFalse(RowCast::bool(0));
    }

    public function testBoolFromStringOne(): void
    {
        $this->assertTrue(RowCast::bool('1'));
    }

    public function testBoolFromStringZero(): void
    {
        $this->assertFalse(RowCast::bool('0'));
    }

    public function testBoolFromNull(): void
    {
        $this->assertFalse(RowCast::bool(null));
    }

    public function testBoolFromEmptyString(): void
    {
        $this->assertFalse(RowCast::bool(''));
    }

    public function testBoolFromNonNumericString(): void
    {
        $this->assertFalse(RowCast::bool('yes'));
    }

    /**
     * A real PHP `true` is NOT numeric, so it takes the reject branch and casts to
     * false. That is correct for a DB-column reader. SQLite never hands back a PHP
     * bool. But it makes `RowCast::bool($row['col'] ?? true)` a silently dead
     * default, which is exactly how {@see \App\Web\Models\GeneralSearchResult} lost
     * its "artwork state unknown" fallback. Spell such a default `?? 1`.
     */
    public function testBoolFromARealPhpBooleanIsFalseBecauseABooleanIsNotNumeric(): void
    {
        $this->assertFalse(
            RowCast::bool(true),
            'RowCast::bool reads column values; use 1, not true, as an "assume set" default.',
        );
    }

    //  nullableBool

    public function testNullableBoolFromIntegerOne(): void
    {
        $this->assertTrue(RowCast::nullableBool(1));
    }

    public function testNullableBoolFromIntegerZero(): void
    {
        $this->assertFalse(RowCast::nullableBool(0));
    }

    public function testNullableBoolFromNull(): void
    {
        $this->assertNull(RowCast::nullableBool(null));
    }

    public function testNullableBoolFromEmptyString(): void
    {
        $this->assertNull(RowCast::nullableBool(''));
    }

    public function testNullableBoolFromNonNumericString(): void
    {
        $this->assertNull(RowCast::nullableBool('yes'));
    }

    //  jsonToMap

    public function testJsonToMapFromValidJson(): void
    {
        $this->assertSame(['key' => 'value'], RowCast::jsonToMap('{"key":"value"}', $jsonProblem));
    }

    public function testJsonToMapFromNull(): void
    {
        $this->assertSame([], RowCast::jsonToMap(null, $jsonProblem));
    }

    public function testJsonToMapFromEmptyString(): void
    {
        $this->assertSame([], RowCast::jsonToMap('', $jsonProblem));
    }

    public function testJsonToMapFromWhitespaceString(): void
    {
        $this->assertSame([], RowCast::jsonToMap('   ', $jsonProblem));
    }

    public function testJsonToMapFromInvalidJson(): void
    {
        $this->assertSame([], RowCast::jsonToMap('not-json', $jsonProblem));
    }

    public function testJsonToMapFromNonString(): void
    {
        $this->assertSame([], RowCast::jsonToMap(42, $jsonProblem));
    }

    //  mapToJson

    public function testMapToJson(): void
    {
        $this->assertSame('{"key":"value"}', RowCast::mapToJson(['key' => 'value']));
    }

    public function testMapToJsonFromEmptyArray(): void
    {
        $this->assertSame('[]', RowCast::mapToJson([]));
    }
    //  null-vs-zero boundaries found unheld by mutation testing

    /**
     * The nullable casts distinguish three outcomes. A value, null for an absent
     * column, and null for a present-but-unparseable one. Only the first was
     * asserted, so each `return null` on the non-numeric path could be deleted.
     */
    public function testNullableCastsSeparateAbsentFromUnparseable(): void
    {
        self::assertNull(RowCast::nullableInt(null));
        self::assertNull(RowCast::nullableInt(''));
        self::assertNull(RowCast::nullableInt('abc'), 'non-numeric text is null, not 0');
        self::assertSame(0, RowCast::nullableInt('0'), 'a real zero is not null');

        self::assertNull(RowCast::nullableFloat(null));
        self::assertNull(RowCast::nullableFloat(''));
        self::assertNull(RowCast::nullableFloat('abc'));
        self::assertSame(0.0, RowCast::nullableFloat('0'));

        self::assertNull(RowCast::nullableString(null));
        self::assertNull(RowCast::nullableString('   '), 'whitespace-only trims to null');
        self::assertSame('x', RowCast::nullableString('  x  '));

        self::assertNull(RowCast::nullableBool(null));
        self::assertNull(RowCast::nullableBool(''));
        self::assertNull(RowCast::nullableBool('abc'));
        self::assertFalse(RowCast::nullableBool('0'));
        self::assertTrue(RowCast::nullableBool('1'));
    }

    /** Only 1 is true. SQLite writes 0/1, and 2 is not a truthy row value. */
    public function testBoolIsExactlyOneAndNothingElse(): void
    {
        self::assertTrue(RowCast::bool('1'));
        self::assertTrue(RowCast::bool(1));
        self::assertFalse(RowCast::bool('0'));
        self::assertFalse(RowCast::bool('2'));
        self::assertFalse(RowCast::bool(2));
        self::assertFalse(RowCast::bool(''));
        self::assertFalse(RowCast::bool(null));
        self::assertFalse(RowCast::bool('yes'), 'non-numeric text is false, never true');

        self::assertFalse(RowCast::nullableBool('2'));
    }

    /** A float column keeps its fraction. It is not truncated to int on the way out. */
    public function testFloatKeepsItsFraction(): void
    {
        self::assertSame(1.5, RowCast::float('1.5'));
        self::assertSame(1.5, RowCast::nullableFloat('1.5'));
    }

    public function testJsonToMapRejectsAnythingThatIsNotAJsonArray(): void
    {
        self::assertSame([], RowCast::jsonToMap(null, $jsonProblem));
        self::assertSame([], RowCast::jsonToMap('', $jsonProblem));
        self::assertSame([], RowCast::jsonToMap('   ', $jsonProblem), 'whitespace-only is empty, not invalid JSON');
        self::assertSame([], RowCast::jsonToMap('not json', $jsonProblem));
        self::assertSame([], RowCast::jsonToMap('"a string"', $jsonProblem), 'valid JSON that is not an array');
        self::assertSame([], RowCast::jsonToMap('42', $jsonProblem));
        self::assertSame(['a' => 1], RowCast::jsonToMap('{"a":1}', $jsonProblem));
    }

    /** A decoded map comes back whole, not truncated to its first entry. */
    public function testJsonToMapReturnsEveryKey(): void
    {
        self::assertSame(
            ['a' => 1, 'b' => 2, 'c' => 3],
            RowCast::jsonToMap('{"a":1,"b":2,"c":3}', $jsonProblem),
        );
    }

    /** Slashes and non-ASCII stay readable in the stored column. */
    public function testMapToJsonLeavesSlashesAndUnicodeUnescaped(): void
    {
        self::assertSame('{"path":"/a/b"}', RowCast::mapToJson(['path' => '/a/b']));
        self::assertSame('{"name":"café"}', RowCast::mapToJson(['name' => 'café']));
    }

    public function testStoredJsonKeepsTheBytesOfAPath(): void
    {
        $json = RowCast::mapToJson(['path' => "/media/\xE9"]);

        self::assertSame("{\"path\":\"/media/\xE9\"}", $json);
    }
}
