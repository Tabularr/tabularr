<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Utils;

use App\Core\Utils\JsonEquality;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class JsonEqualityTest extends TestCase
{
    #[DataProvider('pairs')]
    public function testSame(bool $expected, mixed $left, mixed $right): void
    {
        self::assertSame($expected, JsonEquality::same($left, $right));
        self::assertSame($expected, JsonEquality::same($right, $left));
    }

    /** @return iterable<string, array{bool, mixed, mixed}> */
    public static function pairs(): iterable
    {
        yield 'key order' => [true, ['a' => 1, 'b' => ['c' => 2, 'd' => 3]], ['b' => ['d' => 3, 'c' => 2], 'a' => 1]];
        yield 'list order' => [false, ['a', 'b'], ['b', 'a']];
        yield 'list and map' => [false, ['a', 'b'], [1 => 'b', 0 => 'a']];
        yield 'another key' => [false, ['a' => null], ['b' => null]];
        yield 'one more key' => [false, ['a' => 1], ['a' => 1, 'b' => 2]];
        yield 'whole float' => [true, 1, 1.0];
        yield 'other number' => [false, 1, 1.5];
        yield 'text and number' => [false, '1', 1];
        yield 'empty text and nothing' => [false, '', null];
        yield 'zero and false' => [false, 0, false];
        yield 'a list and its only value' => [false, ['a'], 'a'];
        yield 'empty list and map' => [true, [], []];
    }
}
