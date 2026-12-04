<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Api\V1\Http;

use App\Web\Api\V1\Http\MergePatch;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * {@see MergePatch} follows the examples of RFC 7396, section 3.
 */
final class MergePatchTest extends TestCase
{
    /**
     * @param array<string, mixed> $target
     * @param array<string, mixed> $patch
     * @param array<string, mixed> $expected
     */
    #[DataProvider('examples')]
    public function testItAppliesTheRfcExamples(array $target, array $patch, array $expected): void
    {
        self::assertSame($expected, MergePatch::apply($target, $patch));
    }

    /** @return iterable<string, array{array<string, mixed>, array<string, mixed>, array<string, mixed>}> */
    public static function examples(): iterable
    {
        yield 'a member replaces' => [['a' => 'b'], ['a' => 'c'], ['a' => 'c']];
        yield 'a member is added' => [['a' => 'b'], ['b' => 'c'], ['a' => 'b', 'b' => 'c']];
        yield 'null removes' => [['a' => 'b'], ['a' => null], []];
        yield 'null removes one of two' => [['a' => 'b', 'b' => 'c'], ['a' => null], ['b' => 'c']];
        yield 'a list replaces whole' => [['a' => ['b']], ['a' => 'c'], ['a' => 'c']];
        yield 'a value becomes a list' => [['a' => 'c'], ['a' => ['b']], ['a' => ['b']]];
        yield 'an object merges' => [['a' => ['b' => 'c']], ['a' => ['b' => 'd', 'c' => null]], ['a' => ['b' => 'd']]];
        yield 'a list of objects replaces whole' => [['a' => [['b' => 'c']]], ['a' => [1]], ['a' => [1]]];
        yield 'a null inside a new object is dropped' => [[], ['a' => ['bb' => ['ccc' => null]]], ['a' => ['bb' => []]]];
    }
}
