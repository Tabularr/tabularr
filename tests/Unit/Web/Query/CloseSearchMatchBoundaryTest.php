<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Web\Query\CloseSearchMatch;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Checks article normalization and shared edit budgets for close title matches.
 */
final class CloseSearchMatchBoundaryTest extends TestCase
{
    /** @param list<string> $words */
    #[DataProvider('titleProvider')]
    public function testCompleteTitlesAllowOneLeadingArticle(array $words, string $name, bool $expected): void
    {
        self::assertSame($expected, (new CloseSearchMatch())->matchesTitle($words, $name));
    }

    /** @return iterable<string, array{list<string>, string, bool}> */
    public static function titleProvider(): iterable
    {
        yield 'plain title' => [['dark', 'knight'], 'Dark Knight', true];
        yield 'the article' => [['dark', 'knight'], 'The Dark Knight', true];
        yield 'a article' => [['dark', 'knight'], 'A Dark Knight', true];
        yield 'an article' => [['dark', 'knight'], 'An Dark Knight', true];
        yield 'query includes article' => [['the', 'dark', 'knight'], 'The Dark Knight', true];
        yield 'interior connectors' => [['dark', 'knight'], 'Dark and the Knight', true];
        yield 'empty query' => [[], 'Dark Knight', false];
        yield 'empty name' => [['dark'], '', false];
        yield 'punctuation name' => [['dark'], '...', false];
        yield 'extra word' => [['dark'], 'The Dark Knight', false];
        yield 'different first word' => [['dark'], 'Other Dark', false];
    }

    /** @param list<string> $words */
    #[DataProvider('distanceProvider')]
    public function testEditBudgetAndClosestCandidateSelection(array $words, string $name, ?int $expected): void
    {
        self::assertSame($expected, (new CloseSearchMatch())->distance($words, $name));
    }

    /** @return iterable<string, array{list<string>, string, ?int}> */
    public static function distanceProvider(): iterable
    {
        yield 'seven letters reject two edits' => [['abcdefg'], 'abxdxfg', null];
        yield 'eight letters accept two edits' => [['abcdefgh'], 'abxdxfgh', 2];
        yield 'two short words exceed total budget' => [['dark', 'knight'], 'dork knighx', null];
        yield 'long word shares total budget' => [['abcdefgh', 'dark'], 'abcxefgh dork', 2];
        yield 'exact later candidate' => [['abcdefgh'], 'abxdxfgh abcdefgh', 0];
        yield 'better later candidate' => [['abcdefgh'], 'abxdxfgh abcxefgh', 1];
        yield 'worse later candidate' => [['abcdefgh'], 'abcxefgh abxdxfgh', 1];
        yield 'last adjacent pair' => [['abcdef'], 'abcdfe', 1];
        yield 'first adjacent pair' => [['abcdef'], 'bacdef', 1];
        yield 'prefix across multiple words' => [['dark', 'kni'], 'The Dark Knight', 0];
        yield 'candidate too long' => [['dark'], 'abcdefghijklmnop', null];
        yield 'empty query' => [[], 'Dark', null];
        yield 'empty name' => [['dark'], '', null];
    }

    public function testWordsNormalizeCaseAndSplitPunctuation(): void
    {
        $matcher = new CloseSearchMatch();

        self::assertSame(['dark', 'knight', '42'], $matcher->words(' Dark-Knight:42 '));
        self::assertSame([], $matcher->words('...'));
    }
}
