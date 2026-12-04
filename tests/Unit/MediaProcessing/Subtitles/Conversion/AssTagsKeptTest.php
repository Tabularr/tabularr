<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Conversion;

use App\MediaProcessing\Subtitles\Conversion\AssTagsKept;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Which ASS override tags a conversion keeps, by the Keep Position Tags switch and the listed tags. */
final class AssTagsKeptTest extends TestCase
{
    /** @return iterable<string, array{AssTagsKept, string, bool}> */
    public static function tags(): iterable
    {
        $positions = new AssTagsKept(positions: true);
        foreach (range(1, 9) as $n) {
            yield "an{$n} with positions kept" => [$positions, "an{$n}", true];
        }
        yield 'an0 is no position' => [$positions, 'an0', false];
        yield 'the legacy a6 is not kept with positions' => [$positions, 'a6', false];
        yield 'pos is not kept with positions alone' => [$positions, 'pos(20,30)', false];
        yield 'an8 with nothing kept' => [new AssTagsKept(), 'an8', false];
        yield 'a listed name keeps every value' => [new AssTagsKept(tags: ['pos']), 'pos(20,30)', true];
        yield 'a listed tag with its value keeps that value' => [new AssTagsKept(tags: ['fs20']), 'fs20', true];
        yield 'a listed tag with its value keeps no other value' => [new AssTagsKept(tags: ['fs20']), 'fs30', false];
        yield 'a listed name keeps no longer name' => [new AssTagsKept(tags: ['fs']), 'fscx120', false];
        yield 'a listed tag keeps its braces and backslash out' => [new AssTagsKept(tags: ['{\\fs20}']), 'fs20', true];
        yield 'the drawing tag is never kept' => [new AssTagsKept(tags: ['p', 'p1']), 'p1', false];
    }

    #[DataProvider('tags')]
    public function testKeeps(AssTagsKept $kept, string $tag, bool $expected): void
    {
        self::assertSame($expected, $kept->keeps($tag));
    }

    public function testKeepsAnyOnlyWhenSomethingIsKept(): void
    {
        self::assertFalse((new AssTagsKept())->keepsAny());
        self::assertFalse((new AssTagsKept(tags: [' ', '{}', '\\']))->keepsAny(), 'A blank listed tag keeps nothing.');
        self::assertTrue((new AssTagsKept(positions: true))->keepsAny());
        self::assertTrue((new AssTagsKept(tags: ['pos']))->keepsAny());
    }

    public function testATagRepeatedInTheListIsListedOnce(): void
    {
        self::assertSame(['pos', 'fs20'], (new AssTagsKept(tags: ['pos', '\\pos', '{\\fs20}', 'fs20']))->tags);
    }

    public function testNameOfDropsTheValue(): void
    {
        self::assertSame('pos', AssTagsKept::nameOf('pos(10,20)'));
        self::assertSame('1c', AssTagsKept::nameOf('1c&H00FF00&'));
        self::assertSame('fscx', AssTagsKept::nameOf('fscx120'));
        self::assertSame('an', AssTagsKept::nameOf('an8'));
        self::assertSame('override', AssTagsKept::nameOf('('));
    }
}
