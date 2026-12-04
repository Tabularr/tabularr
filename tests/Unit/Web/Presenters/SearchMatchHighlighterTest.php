<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\SearchMatchHighlighter;
use PHPUnit\Framework\TestCase;

final class SearchMatchHighlighterTest extends TestCase
{
    public function testAnEmptySearchEscapesTheValueAndMarksNothing(): void
    {
        $highlighter = SearchMatchHighlighter::fromQuery('   ');

        self::assertTrue($highlighter->isEmpty());
        self::assertSame('Tom &amp; Jerry.mkv', $highlighter->html('Tom & Jerry.mkv'));
    }

    public function testEveryCaseInsensitiveMatchOfEachTermIsMarked(): void
    {
        self::assertSame(
            '<mark class="filename-match">Winter</mark> Camp - <mark class="filename-match">winter</mark> <mark class="filename-match">Night</mark>.mkv',
            SearchMatchHighlighter::fromQuery('winter night')->html('Winter Camp - winter Night.mkv'),
        );
    }

    public function testAnHtmlLookingSearchIsEscapedAndCannotAddMarkup(): void
    {
        $html = SearchMatchHighlighter::fromQuery('<b>"x"</b>')->html('a <b>"x"</b> & <script>.mkv');

        self::assertSame(
            'a <mark class="filename-match">&lt;b&gt;&quot;x&quot;&lt;/b&gt;</mark> &amp; &lt;script&gt;.mkv',
            $html,
        );
        self::assertStringNotContainsString('<b>', $html);
        self::assertStringNotContainsString('<script>', $html);
    }

    public function testAMarkNeverSplitsAnEscapedEntity(): void
    {
        self::assertSame(
            'Tom &amp; <mark class="filename-match">amp</mark>.mkv',
            SearchMatchHighlighter::fromQuery('amp')->html('Tom & amp.mkv'),
        );
    }

    public function testOverlappingMatchesMergeIntoOneMark(): void
    {
        self::assertSame(
            '<mark class="filename-match">Seasons</mark>.mkv',
            SearchMatchHighlighter::fromQuery('season sons')->html('Seasons.mkv'),
        );
    }

    public function testTheYearIsMarkedWithTheTextTerms(): void
    {
        self::assertSame(
            '<mark class="filename-match">Winter</mark> (<mark class="filename-match">2026</mark>).mkv',
            SearchMatchHighlighter::fromQuery('winter 2026')->html('Winter (2026).mkv'),
        );
    }

    public function testIdentifierSearchesMarkNothing(): void
    {
        self::assertTrue(SearchMatchHighlighter::fromQuery('tvdb:471181')->isEmpty());
        self::assertTrue(SearchMatchHighlighter::fromQuery('imdb:tt1234567 tmdb:42')->isEmpty());
        self::assertTrue(SearchMatchHighlighter::fromQuery('0383d8a3-6f5c-4c8a-9f1e-2b3c4d5e6f70')->isEmpty());
        self::assertSame(
            'Show {tvdb-471181} <mark class="filename-match">Pilot</mark>.mkv',
            SearchMatchHighlighter::fromQuery('tvdb:471181 pilot')->html('Show {tvdb-471181} Pilot.mkv'),
        );
    }

    public function testAMultibyteMatchKeepsItsCharactersWhole(): void
    {
        self::assertSame(
            'Le <mark class="filename-match">Café</mark>.mkv',
            SearchMatchHighlighter::fromQuery('CAFÉ')->html('Le Café.mkv'),
        );
    }

    public function testAPunctuationOnlySearchMarksTheWholeString(): void
    {
        self::assertSame(
            'a<mark class="filename-match">...</mark>b',
            SearchMatchHighlighter::fromQuery('...')->html('a...b'),
        );
    }

    public function testRangesAreSortedAndAdjacentOrNestedTermsMerge(): void
    {
        self::assertSame('<mark class="filename-match">redblue</mark> <mark class="filename-match">green</mark>', SearchMatchHighlighter::fromQuery('green blue red')->html('redblue green'));
        self::assertSame('<mark class="filename-match">seasons</mark> <mark class="filename-match">winter</mark>', SearchMatchHighlighter::fromQuery('season sons winter')->html('seasons winter'));
        self::assertSame('', SearchMatchHighlighter::fromQuery('winter')->html(''));
        self::assertSame("bad\u{FFFD}winter", SearchMatchHighlighter::fromQuery('winter')->html("bad\xFFwinter"));
    }

    /** A word found in another spelling is marked as the name writes it. */
    public function testAnotherSpellingOfATermIsMarked(): void
    {
        self::assertSame(
            'x <mark class="filename-match">Blade Runner</mark>.mkv',
            SearchMatchHighlighter::fromQuery('blade.runner')->html('x Blade Runner.mkv'),
        );
        self::assertSame('<mark class="filename-match">Amelie</mark>.mkv', SearchMatchHighlighter::fromQuery('amélie')->html('Amelie.mkv'));
    }
}
