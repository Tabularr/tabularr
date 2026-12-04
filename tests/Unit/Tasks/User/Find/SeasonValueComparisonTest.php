<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Find;

use App\Tasks\User\Find\SeasonValueComparison;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Season comparisons exclude ignored values and preserve tied leaders. */
final class SeasonValueComparisonTest extends TestCase
{
    /** @return iterable<string, array{list<string>, ?string, bool, ?string, list<bool>}> */
    public static function seasons(): iterable
    {
        yield 'one odd file' => [['A', 'B', 'A'], null, true, 'A', [false, true, false]];
        yield 'plurality' => [['A', 'A', 'A', 'B', 'B', 'C', 'C'], null, true, 'A', [false, false, false, true, true, true, true]];
        yield 'tie' => [['A', 'B'], null, true, null, [true, true]];
        yield 'tie with minority' => [['A', 'A', 'B', 'B', 'C'], null, true, null, [true, true, true, true, true]];
        yield 'uniform' => [['A', 'A'], null, false, 'A', [false, false]];
        yield 'empty' => [[], null, false, null, []];
        yield 'unknown counted' => [['unknown', 'unknown', 'A'], null, true, 'unknown', [false, false, true]];
        yield 'unknown excluded' => [['unknown', 'unknown', 'A'], 'unknown', false, 'A', [false, false, false]];
        yield 'unknown in flagged season' => [['A', 'B', 'A', 'unknown'], 'unknown', true, 'A', [false, true, false, false]];
        yield 'unknown in tied season' => [['A', 'B', 'unknown'], 'unknown', true, null, [true, true, false]];
        yield 'all ignored' => [['unknown', 'unknown'], 'unknown', false, null, [false, false]];
        yield 'empty layout' => [['', '', 'EN'], null, true, '', [false, false, true]];
        yield 'numeric group' => [['123', '123', '456'], null, true, '123', [false, false, true]];
    }

    /** @param list<string> $values
     * @param list<bool> $matches
     */
    #[DataProvider('seasons')]
    public function testSeasonMembership(array $values, ?string $ignored, bool $mixed, ?string $majority, array $matches): void
    {
        $comparison = new SeasonValueComparison($values, $ignored);

        self::assertSame($mixed, $comparison->isMixed);
        self::assertSame($majority, $comparison->majority);
        self::assertSame($matches, array_map($comparison->matches(...), $values));
    }

    public function testOnlyTheIgnoredValueIsLeftOutOfTheComparison(): void
    {
        self::assertSame([true, false], array_map((new SeasonValueComparison(['unknown', 'A'], 'unknown'))->ignores(...), ['unknown', 'A']));
        self::assertFalse((new SeasonValueComparison(['unknown', 'A']))->ignores('unknown'));
    }

    /** A season of unknown values only has nothing to compare, so Ignore Unknown leaves none of them out. */
    public function testASeasonOfTheIgnoredValueOnlyLeavesNothingOut(): void
    {
        $comparison = new SeasonValueComparison(['unknown', 'unknown'], 'unknown');
        self::assertFalse($comparison->ignores('unknown'));
        self::assertFalse($comparison->leftOutAny);
        self::assertTrue((new SeasonValueComparison(['unknown', 'A'], 'unknown'))->leftOutAny);
        self::assertFalse((new SeasonValueComparison(['A', 'A'], 'unknown'))->leftOutAny);
    }
}
