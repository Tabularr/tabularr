<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Rename;

use App\Library\Rename\ArrNameFormatter;
use PHPUnit\Framework\TestCase;

final class ArrNameFormatterTest extends TestCase
{
    public function testCleanTitleReplacesAmpersandAndStripsBrackets(): void
    {
        self::assertSame('Tom and Jerry', ArrNameFormatter::cleanTitle('Tom & Jerry'));
        self::assertSame('Show Name', ArrNameFormatter::cleanTitle('Show (Name)'));
    }

    public function testTitleTheMovesTheArticle(): void
    {
        self::assertSame('Office, The', ArrNameFormatter::titleThe('The Office'));
        self::assertSame('Office', ArrNameFormatter::titleThe('Office'));
    }

    public function testTitleYearAppendsWhenMissing(): void
    {
        self::assertSame('Show (2010)', ArrNameFormatter::titleYear('Show', 2010));
        self::assertSame('Show (2010)', ArrNameFormatter::titleYear('Show (2010)', 2011));
        self::assertSame('Show', ArrNameFormatter::titleYear('Show', 0));
        self::assertSame('Show', ArrNameFormatter::titleYear('Show', null));
    }

    public function testTitleWithoutYearStripsATrailingYear(): void
    {
        self::assertSame('Show', ArrNameFormatter::titleWithoutYear('Show (2010)'));
        self::assertSame('Show', ArrNameFormatter::titleWithoutYear('Show'));
    }

    public function testTitleFirstCharacterSkipsPunctuation(): void
    {
        self::assertSame('T', ArrNameFormatter::titleFirstCharacter('The Office'));
        self::assertSame('O', ArrNameFormatter::titleFirstCharacter('!Office'));
        self::assertSame('_', ArrNameFormatter::titleFirstCharacter('!!'));
    }
    /** Article cleanup preserves title text and the trailing year. */
    public function testCleanArticleTitlesRetainTheArticleAndYearSuffix(): void
    {
        self::assertSame('Tom and Jerry, The 2020', ArrNameFormatter::cleanTitleThe('The Tom & Jerry (2020)'));
        self::assertSame('Office, An', ArrNameFormatter::cleanTitleThe('An Office'));
        self::assertSame('Office, A', ArrNameFormatter::cleanTitleThe('A Office'));
        self::assertSame('Tom and Jerry', ArrNameFormatter::cleanTitleThe('Tom & Jerry'));
        self::assertSame('Name, The', ArrNameFormatter::cleanTitleThe('The   Name  '));
        self::assertSame('', ArrNameFormatter::titleThe('   '));
    }

    /** The grouping character follows Unicode boundaries and the two-character search limit. */
    public function testFirstCharacterUsesUnicodeCharactersAndStopsAfterTwo(): void
    {
        self::assertSame('A', ArrNameFormatter::titleFirstCharacter('alpha'));
        self::assertSame('E', ArrNameFormatter::titleFirstCharacter('Élan'));
        self::assertSame('E', ArrNameFormatter::titleFirstCharacter('!éclair'));
        self::assertSame('A', ArrNameFormatter::titleFirstCharacter('中a'));
        self::assertSame('_', ArrNameFormatter::titleFirstCharacter('!!A'));
        self::assertSame('Cafe 中', ArrNameFormatter::foldDiacritics('Café 中'));
    }

}
