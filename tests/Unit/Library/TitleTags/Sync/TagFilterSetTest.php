<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags\Sync;

use App\Library\TitleTags\Sync\TagFilterSet;
use PHPUnit\Framework\TestCase;

/** Ordered filters report the row responsible for a match. */
final class TagFilterSetTest extends TestCase
{
    public function testFirstMatchReturnsTheFilterAndPreservesOrder(): void
    {
        $parsed = TagFilterSet::fromArray([
            ['field' => 'name', 'operator' => 'contains', 'value' => 'dl'],
            ['field' => 'titles', 'operator' => 'more_than', 'value' => 3],
        ]);
        self::assertTrue($parsed->isSuccess());
        $set = $parsed->getValue();

        $matched = $set->firstMatch('dont-dl-x265', 10);
        self::assertTrue($matched->isSuccess());
        self::assertSame($set->filters()[0], $matched->getValue());

        $second = $set->firstMatch('nf', 10);
        self::assertTrue($second->isSuccess());
        self::assertSame($set->filters()[1], $second->getValue());
    }

    public function testNoMatchReturnsNull(): void
    {
        $parsed = TagFilterSet::fromArray([]);
        self::assertTrue($parsed->isSuccess());
        $matched = $parsed->getValue()->firstMatch('nf', 0);
        self::assertTrue($matched->isSuccess());
        self::assertNull($matched->getValue());
    }

    public function testInvalidRowNamesItsPosition(): void
    {
        $parsed = TagFilterSet::fromArray([
            ['field' => 'name', 'operator' => 'is', 'value' => 'nf'],
            ['field' => 'name', 'operator' => 'matches', 'value' => '('],
        ]);
        self::assertTrue($parsed->isFailure());
        self::assertStringContainsString('Filter 2', $parsed->getMessage());
    }

    public function testAssociativeRowsAreRejected(): void
    {
        self::assertTrue(TagFilterSet::fromArray(['first' => ['field' => 'name']])->isFailure());
    }

    public function testJsonRoundTripPreservesValidatedRows(): void
    {
        $parsed = TagFilterSet::fromJson('[{"field":"name","operator":"is","value":"nf"},{"field":"titles","operator":"more_than","value":"5"}]');
        self::assertTrue($parsed->isSuccess());
        self::assertSame([
            ['field' => 'name', 'operator' => 'is', 'value' => 'nf'],
            ['field' => 'titles', 'operator' => 'more_than', 'value' => 5],
        ], $parsed->getValue()->toArray());
        self::assertTrue(TagFilterSet::fromJson('{')->isFailure());
        self::assertTrue(TagFilterSet::fromJson('{}')->isFailure());
    }

    public function testRegexRuntimeErrorStopsMatching(): void
    {
        $parsed = TagFilterSet::fromArray([
            ['field' => 'name', 'operator' => 'matches', 'value' => '(b+)+$'],
            ['field' => 'name', 'operator' => 'contains', 'value' => 'b'],
        ]);
        self::assertTrue($parsed->isSuccess());
        self::assertTrue($parsed->getValue()->firstMatch(str_repeat('b', 80) . '!', 0)->isFailure());
    }
}
