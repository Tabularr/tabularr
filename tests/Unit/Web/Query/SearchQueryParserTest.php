<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Config\SettingsRegistry;
use App\Web\Query\SearchQueryParser;
use PHPUnit\Framework\TestCase;

final class SearchQueryParserTest extends TestCase
{
    private SearchQueryParser $parser;

    protected function setUp(): void
    {
        $this->parser = new SearchQueryParser();
    }

    public function testSingleWordBecomesOneTerm(): void
    {
        $parsed = $this->parser->parse('lionheart');

        self::assertSame(['lionheart'], $parsed->terms);
        self::assertNull($parsed->year);
        self::assertFalse($parsed->hasIdOperator());
    }

    public function testMultipleWordsBecomeAndCombinedTerms(): void
    {
        $parsed = $this->parser->parse('the office us');

        // "the" is leading -> kept; both content words retained.
        self::assertSame(['the', 'office', 'us'], $parsed->terms);
    }

    public function testYearIsExtractedAsSeparateClause(): void
    {
        $parsed = $this->parser->parse('lionheart 1980');

        self::assertSame(['lionheart'], $parsed->terms);
        self::assertSame(1980, $parsed->year);
    }

    public function testYearOnlyQueryStaysTextSearch(): void
    {
        $parsed = $this->parser->parse('1999');

        self::assertSame(['1999'], $parsed->terms);
        self::assertNull($parsed->year);
    }

    public function testAmpersandActsAsSeparator(): void
    {
        $parsed = $this->parser->parse('tom & jerry');

        self::assertSame(['tom', 'jerry'], $parsed->terms);
    }

    public function testCommaActsAsSeparator(): void
    {
        $parsed = $this->parser->parse('beauty, the beast');

        self::assertSame(['beauty', 'beast'], $parsed->terms);
    }

    public function testFilenameDashActsAsSeparatorWithoutChangingHyphenatedNames(): void
    {
        self::assertSame(
            $this->parser->parse('WWE: Unreal')->terms,
            $this->parser->parse('WWE - Unreal')->terms,
        );
        self::assertSame(['Spider-Man'], $this->parser->parse('Spider-Man')->terms);
    }

    public function testInteriorAndIsDropped(): void
    {
        $parsed = $this->parser->parse('Tom and Jerry');

        self::assertSame(['Tom', 'Jerry'], $parsed->terms);
    }

    public function testLeadingAndIsKept(): void
    {
        // "and then" must not collapse to just "then".
        $parsed = $this->parser->parse('and then');

        self::assertSame(['and', 'then'], $parsed->terms);
    }

    public function testInteriorStopwordsDroppedButBothContentWordsKept(): void
    {
        $parsed = $this->parser->parse('beauty and the beast');

        self::assertSame(['beauty', 'beast'], $parsed->terms);
    }

    public function testImdbOperatorWithTtPrefix(): void
    {
        $parsed = $this->parser->parse('imdb:tt0099785');

        self::assertSame('tt0099785', $parsed->imdbId);
        self::assertSame([], $parsed->terms);
    }

    public function testImdbOperatorWithoutTtPrefixIsNormalized(): void
    {
        $parsed = $this->parser->parse('imdb:99785');

        self::assertSame('tt99785', $parsed->imdbId);
    }

    public function testTvdbAndTmdbOperators(): void
    {
        $parsed = $this->parser->parse('tvdb:12345 tmdb:678');

        self::assertSame('12345', $parsed->tvdbId);
        self::assertSame('678', $parsed->tmdbId);
        self::assertSame([], $parsed->terms);
    }

    public function testOperatorIsCaseInsensitive(): void
    {
        $parsed = $this->parser->parse('TVDB:12345');

        self::assertSame('12345', $parsed->tvdbId);
    }

    public function testTermsYearAndOperatorCombined(): void
    {
        $parsed = $this->parser->parse('lionheart 1980 tvdb:12345');

        self::assertSame(['lionheart'], $parsed->terms);
        self::assertSame(1980, $parsed->year);
        self::assertSame('12345', $parsed->tvdbId);
    }

    public function testEdgePunctuationIsTrimmedFromTokens(): void
    {
        $parsed = $this->parser->parse('lionheart (1980)');

        self::assertSame(['lionheart'], $parsed->terms);
        self::assertSame(1980, $parsed->year);
    }

    public function testPunctuationOnlyInputIsEmpty(): void
    {
        $parsed = $this->parser->parse('...');

        self::assertTrue($parsed->isEmpty());
    }

    public function testStopwordsAtBothEdgesRemainAndInteriorStopwordsIgnoreCase(): void
    {
        self::assertSame(['and', 'Tom', 'Jerry', 'of'], $this->parser->parse('and Tom AND THE Jerry of')->terms);
        self::assertSame(['Tom', 'and'], $this->parser->parse('Tom and')->terms);
        self::assertSame(['and', 'the'], $this->parser->parse('and the')->terms);
    }

    public function testOnlyCompleteYearTokensBecomeTheFirstYearClause(): void
    {
        $parsed = $this->parser->parse('film 1980 2001');
        self::assertSame(['film', '2001'], $parsed->terms);
        self::assertSame(1980, $parsed->year);
        self::assertSame(['film', 'x1980', '1980x'], $this->parser->parse('film x1980 1980x')->terms);
        self::assertNull($this->parser->parse('film x1980 1980x')->year);
    }

    public function testAnIdOperatorMustStartAtTheBeginningOfTheToken(): void
    {
        $parsed = $this->parser->parse('ximdb:123');
        self::assertSame(['ximdb:123'], $parsed->terms);
        self::assertNull($parsed->imdbId);
        self::assertSame(['and', 'Tom'], $this->parser->parse('&Tom')->terms);
    }

    public function testAWordTypedTwiceCountsOnce(): void
    {
        self::assertSame(['mkv', 'x265'], $this->parser->parse('mkv MKV x265 mkv Mkv x265')->terms);
        self::assertSame(['École', 'film'], $this->parser->parse('École film école ÉCOLE')->terms);
        self::assertSame(["caf\xE9", "caf\xE8"], $this->parser->parse("caf\xE9 caf\xE8 CAF\xE9")->terms, 'Names that are not UTF-8 stay apart.');
    }

    public function testWordsPastTheMostASearchHoldsAreLeftOut(): void
    {
        $words = array_map(static fn(int $i): string => 'w' . $i, range(1, SettingsRegistry::SEARCH_QUERY_WORDS + 40));
        $parsed = $this->parser->parse(implode(' ', $words) . ' 1999 imdb:tt0133093');

        self::assertSame(array_slice($words, 0, SettingsRegistry::SEARCH_QUERY_WORDS), $parsed->terms);
        self::assertSame(1999, $parsed->year);
        self::assertSame('tt0133093', $parsed->imdbId);
    }
}
