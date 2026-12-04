<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Utils;

use App\Core\Utils\Cast;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Pins the list and map coercion policies used at untrusted input boundaries. */
final class CastListTest extends TestCase
{
    /** Scalar string input retains the same blanks, order, and coercion as an array. */
    public function testStringListFromScalarOrArray(): void
    {
        self::assertSame([' en '], Cast::toStringListFromScalarOrArray(' en '));
        self::assertSame([''], Cast::toStringListFromScalarOrArray(null));
        self::assertSame(['', ' ', '1', '', ''], Cast::toStringListFromScalarOrArray(['', ' ', true, [], new \stdClass()]));
    }

    /** Trimming precedes empty removal and preserves duplicate strings. */
    public function testTrimmedNonEmptyStringList(): void
    {
        self::assertSame(['en', 'en', '0', '1'], Cast::toTrimmedNonEmptyStringList([' en ', 'en', ' ', '', null, [], new \stdClass(), '0', true]));
        self::assertSame([], Cast::toTrimmedNonEmptyStringList('en'));
        self::assertSame([], Cast::toTrimmedNonEmptyStringList(null));
    }

    /** Empty removal preserves whitespace and duplicate strings. */
    public function testNonEmptyStringList(): void
    {
        self::assertSame([' en ', ' ', 'en', 'en', '0'], Cast::toNonEmptyStringList([' en ', ' ', '', false, [], null, 'en', 'en', '0']));
        self::assertSame([], Cast::toNonEmptyStringList('en'));
        self::assertSame([], Cast::toNonEmptyStringList(null));
    }

    /** Deduplication keeps the first trimmed nonempty value, including numeric labels. */
    public function testUniqueTrimmedNonEmptyStringList(): void
    {
        self::assertSame(['en', '1984', '01984', '0'], Cast::toUniqueTrimmedNonEmptyStringList([' en ', 'en', ' ', [], '1984', 1984, '01984', '0']));
        self::assertSame([], Cast::toUniqueTrimmedNonEmptyStringList('en'));
        self::assertSame([], Cast::toUniqueTrimmedNonEmptyStringList(null));
    }

    /** Positive integer coercion retains first occurrences and accepts more than decimal digits. */
    public function testUniquePositiveIntList(): void
    {
        self::assertSame([4, 3, 5, 90, 6], Cast::toUniquePositiveIntList([4, '04', 3.8, '3', ' 5 ', '9e1', '+6', 0, -1, true, [], null]));
        self::assertSame([], Cast::toUniquePositiveIntList(3));
        self::assertSame([], Cast::toUniquePositiveIntList(null));
    }

    /** Scalar wrapping and array coercion use the same positive integer policy. */
    public function testUniquePositiveIntListFromScalarOrArray(): void
    {
        self::assertSame([3], Cast::toUniquePositiveIntListFromScalarOrArray('3'));
        self::assertSame([4, 3, 5, 90], Cast::toUniquePositiveIntListFromScalarOrArray([4, '04', 3.8, ' 5 ', '9e1', 0, -1, true, [], null]));
        self::assertSame([], Cast::toUniquePositiveIntListFromScalarOrArray(null));
        self::assertSame([], Cast::toUniquePositiveIntListFromScalarOrArray(new \stdClass()));
    }

    /**
     * @param list<string> $expected
     * @param array<string, bool> $options
     */
    #[DataProvider('stringLists')]
    public function testStringLists(mixed $input, array $expected, array $options = []): void
    {
        self::assertSame($expected, Cast::toStringList($input, ...$options));
    }

    /** @return iterable<string, array{mixed, list<string>, 2?: array<string, bool>}> */
    public static function stringLists(): iterable
    {
        yield 'non-array string' => ['en', []];
        yield 'non-array number' => [3, []];
        yield 'null' => [null, []];
        yield 'object' => [new \stdClass(), []];
        yield 'empty list' => [[], []];
        yield 'keys and duplicates' => [[5 => 'en', 'a' => 'en', -1 => 'fr'], ['en', 'en', 'fr']];
        yield 'empty and whitespace retained' => [['', ' ', "\t", ' en '], ['', ' ', "\t", ' en ']];
        yield 'scalar coercion and invalid entries' => [[1, 2.5, true, false, null, [], new \stdClass()], ['1', '2.5', '1', '', '', '', '']];
        yield 'trim retains empties' => [[' en ', ' ', ''], ['en', '', ''], ['trim' => true]];
        yield 'drop empty without trim' => [['', ' ', [], false, '0'], [' ', '0'], ['dropEmpty' => true]];
        yield 'trim then drop empty' => [[' en ', ' ', "\t", null, [], '0'], ['en', '0'], ['trim' => true, 'dropEmpty' => true]];
        yield 'distinct strings in first order' => [['b', 'a', 'b', '1', '01', 1], ['b', 'a', '1', '01'], ['unique' => true]];
        yield 'trim before deduplication' => [[' en ', 'en', 'fr', ' fr '], ['en', 'fr'], ['trim' => true, 'unique' => true]];
        yield 'distinct empties' => [['', null, false], [''], ['unique' => true]];
        yield 'scalar wrapping' => [' en ', ['en'], ['wrapNonArray' => true, 'trim' => true]];
        yield 'number wrapping' => [3, ['3'], ['wrapNonArray' => true]];
        yield 'null wrapping retains placeholder' => [null, [''], ['wrapNonArray' => true]];
        yield 'object wrapping retains placeholder' => [new \stdClass(), [''], ['wrapNonArray' => true]];
        yield 'no comma split' => [['en,fr', 'fr'], ['en,fr', 'fr']];
        yield 'strict strings retain blanks' => [[1, true, null, ['en'], '', ' ', 'en', 'en'], ['', ' ', 'en', 'en'], ['stringsOnly' => true]];
        yield 'strict strings can normalize' => [[' en ', 1, 'en', ' '], ['en'], ['stringsOnly' => true, 'trim' => true, 'dropEmpty' => true, 'unique' => true]];
        yield 'no count cap' => [array_fill(0, 101, 'en'), array_fill(0, 101, 'en')];
    }

    public function testStringableValuesFollowScalarCast(): void
    {
        $value = new class implements \Stringable {
            public function __toString(): string
            {
                return ' en ';
            }
        };

        self::assertSame(['en'], Cast::toStringList([$value], trim: true, dropEmpty: true));
        self::assertSame([' en '], Cast::toStringList($value, wrapNonArray: true));
        self::assertSame([], Cast::toStringList([$value], stringsOnly: true));
    }

    /**
     * @param list<int> $expected
     * @param array<string, bool> $options
     */
    #[DataProvider('integerLists')]
    public function testPositiveIntegerLists(mixed $input, array $expected, array $options = []): void
    {
        self::assertSame($expected, Cast::toPositiveIntList($input, ...$options));
    }

    /** @return iterable<string, array{mixed, list<int>, 2?: array<string, bool>}> */
    public static function integerLists(): iterable
    {
        yield 'non-array scalar' => [3, []];
        yield 'non-array string' => ['3', []];
        yield 'null' => [null, []];
        yield 'object' => [new \stdClass(), []];
        yield 'empty' => [[], []];
        yield 'positive numeric coercion' => [[3, '4', 5.9, '6.9', ' 7 ', '+8', '9e1'], [3, 4, 5, 6, 7, 8, 90]];
        yield 'invalid and nonpositive' => [[0, -1, '-2', '', ' ', 'oops', true, false, null, [], ['1'], new \stdClass()], []];
        yield 'keys and duplicates' => [['a' => 4, 20 => '3', 0 => 4], [4, 3, 4]];
        yield 'stable distinct integers' => [[4, '3', '04', 3.8, 5], [4, 3, 5], ['unique' => true]];
        yield 'wrapped scalar' => ['3', [3], ['wrapNonArray' => true]];
        yield 'wrapped null' => [null, [], ['wrapNonArray' => true]];
        yield 'wrapped object is not its properties' => [(object) ['id' => 3], [], ['wrapNonArray' => true]];
        yield 'digits only' => [[3, '04', ' 5 ', '+6', '7.0', '8e1', 9.5, true, '0', '-2', '10'], [3, 4, 10], ['digitsOnly' => true]];
        yield 'digits only distinct' => [[3, '03', '4', 4], [3, 4], ['digitsOnly' => true, 'unique' => true]];
        yield 'no csv parsing' => ['3,4', [], ['wrapNonArray' => true]];
    }

    /**
     * @param array<array-key, mixed> $expected
     * @param array<string, bool> $options
     */
    #[DataProvider('maps')]
    public function testStringKeyedMaps(mixed $input, array $expected, array $options = []): void
    {
        self::assertSame($expected, Cast::toStringKeyedArray($input, ...$options));
    }

    /** @return iterable<string, array{mixed, array<array-key, mixed>, 2?: array<string, bool>}> */
    public static function maps(): iterable
    {
        yield 'string' => ['a', []];
        yield 'number' => [3, []];
        yield 'null' => [null, []];
        yield 'object' => [(object) ['a' => 3], []];
        yield 'empty' => [[], []];
        yield 'filter integer keys' => [[2 => 'int', 'a' => 3, '' => false, '02' => 'padded'], ['a' => 3, '' => false, '02' => 'padded']];
        yield 'numeric string keys become integers' => [['2' => 'numeric', 'a' => 'text'], ['a' => 'text']];
        yield 'cast integer keys follow php semantics' => [[2 => 'int', 'a' => 3, '' => false, '02' => 'padded'], [2 => 'int', 'a' => 3, '' => false, '02' => 'padded'], ['castIntegerKeys' => true]];
        yield 'drop empty keys without trimming keys' => [['' => 1, ' ' => 2, ' a ' => 3, 4 => 4], [' ' => 2, ' a ' => 3], ['dropEmptyKeys' => true]];
        yield 'cast integer keys and drop empty' => [['' => 1, 3 => 2, 'a' => 3], [3 => 2, 'a' => 3], ['castIntegerKeys' => true, 'dropEmptyKeys' => true]];
        yield 'nested values are untouched' => [['a' => [0 => 'int', '' => null, 'b' => ['x']], 'b' => null], ['a' => [0 => 'int', '' => null, 'b' => ['x']], 'b' => null]];
        yield 'duplicate values retain keys and order' => [['b' => 'same', 'a' => 'same'], ['b' => 'same', 'a' => 'same']];
    }

    /** @param list<mixed> $expected */
    #[DataProvider('plainLists')]
    public function testPlainLists(mixed $input, array $expected): void
    {
        self::assertSame($expected, Cast::toList($input));
    }

    /** @return iterable<string, array{mixed, list<mixed>}> */
    public static function plainLists(): iterable
    {
        yield 'scalar string' => ['a', []];
        yield 'scalar number' => [3, []];
        yield 'null' => [null, []];
        yield 'object' => [(object) ['a' => 3], []];
        yield 'empty' => [[], []];
        yield 'all values and order' => [['a' => '', 5 => ' ', 'b' => null, -1 => ['a'], 2 => ''], ['', ' ', null, ['a'], '']];
    }

    /** @param list<mixed> $expected */
    #[DataProvider('postedLists')]
    public function testJsonOrCsvLists(mixed $input, array $expected): void
    {
        self::assertSame($expected, Cast::toListFromJsonOrCsv($input));
    }

    /** @return iterable<string, array{mixed, list<mixed>}> */
    public static function postedLists(): iterable
    {
        yield 'number' => [3, []];
        yield 'bool' => [true, []];
        yield 'null' => [null, []];
        yield 'object' => [new \stdClass(), []];
        yield 'blank' => [' ', []];
        yield 'empty' => ['', []];
        yield 'array' => [['a' => ' ', 5 => '', 'b' => ['x'], 8 => 3, 'c' => 3], [' ', '', ['x'], 3, 3]];
        yield 'json array' => ['[3,"",[4],3]', [3, '', [4], 3]];
        yield 'json object' => ['{"b":3,"a":" "}', [3, ' ']];
        yield 'empty json array' => ['[]', []];
        yield 'empty json object' => ['{}', []];
        yield 'csv preserves blanks and repeats' => [' 3,,3, ', [' 3', '', '3', ' ']];
        yield 'json scalar uses original csv text' => ['"a,b"', ['"a', 'b"']];
        yield 'numeric text uses original csv text' => ['3', ['3']];
        yield 'json null uses original csv text' => ['null', ['null']];
        yield 'malformed json uses csv' => ['[a,b]', ['[a', 'b]']];
    }
}
