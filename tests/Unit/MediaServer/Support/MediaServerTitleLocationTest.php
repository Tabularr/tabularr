<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\Support;

use App\Config\Model\PathMapper;
use App\MediaServer\Support\MediaServerTitleLocation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MediaServerTitleLocationTest extends TestCase
{
    /** @param list<string> $expected */
    #[DataProvider('titles')]
    public function testSearchTermsDropTheYearAndFallBackToTheNameBeforeItsPunctuationAndThenItsTwoLongestWords(string $title, array $expected): void
    {
        self::assertSame($expected, MediaServerTitleLocation::searchTerms($title));
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function titles(): iterable
    {
        yield 'plain name' => ['Scrubs', ['Scrubs']];
        yield 'trailing year' => ['Scrubs (2026)', ['Scrubs']];
        yield 'year inside the name' => ['Blade Runner (1982) Final Cut', ['Blade Runner (1982) Final Cut', 'Runner', 'Blade']];
        yield 'dash' => ['Star Trek - Picard', ['Star Trek - Picard', 'Star Trek', 'Picard', 'Star']];
        yield 'colon and year' => ['Star Trek: Picard (2020)', ['Star Trek: Picard', 'Star Trek', 'Picard', 'Star']];
        yield 'hyphenated name' => ['9-1-1', ['9-1-1']];
        yield 'short first segment' => ['24: Legacy', ['24: Legacy', 'Legacy']];
        yield 'only a year' => ['(2020)', ['(2020)', '2020']];
        // The names below missed on the lab's Jellyfin 10.11.11, which matches a term as a
        // substring of its own name, colons and slashes included, on 2026-11-29.
        yield 'a colon the folder name lost' => ['13 The Musical', ['13 The Musical', 'Musical', 'The']];
        yield 'a spaced dash where the server has a colon' => ['9-1-1 - Lone Star', ['9-1-1 - Lone Star', '9-1-1', 'Lone', 'Star']];
        yield 'an ampersand the folder name spelled out' => ['WALL·Es Treasures and Trinkets', ['WALL·Es Treasures and Trinkets', 'Treasures', 'Trinkets']];
        yield 'an ellipsis the folder name cut' => ['Married. with Children Reunion', ['Married. with Children Reunion', 'Children', 'Married']];
        yield 'an apostrophe the folder name lost' => ['Angels Egg', ['Angels Egg', 'Angels', 'Egg']];
        yield 'a word that repeats' => ['Oshiri Tantei Oshiri', ['Oshiri Tantei Oshiri', 'Oshiri', 'Tantei']];
        yield 'the folder name with its year and id' => ['1 1 (2018) {tmdb-413576}', ['1 1']];
        yield 'an id token before the year' => ['Ticker {tmdb-12345} (2001)', ['Ticker']];
        yield 'a bracketed id' => ['Arrival [imdbid-tt2543164]', ['Arrival']];
        yield 'no word of three characters' => ['1 1', ['1 1']];
        yield 'one word' => ['Alien', ['Alien']];
        yield 'a word in another script' => ['進撃の巨人', ['進撃の巨人']];
        yield 'accented longest word' => ['Amélie (2001)', ['Amélie']];
    }

    public function testEachLaterTermIsPartOfTheNameAndNoTermRepeats(): void
    {
        foreach (['Star Trek: Picard (2020)', 'Mission: Impossible - Dead Reckoning', 'The Office (US)', '9-1-1 - Lone Star', 'Spider-Man: No Way Home'] as $title) {
            $terms = MediaServerTitleLocation::searchTerms($title);
            self::assertSame($terms, array_values(array_unique($terms)), $title);
            for ($i = 1, $n = count($terms); $i < $n; $i++) {
                self::assertStringContainsString($terms[$i], $terms[0], $title);
                self::assertGreaterThanOrEqual(3, mb_strlen($terms[$i]), $title);
            }
        }
    }

    public function testATitleWithNoNameIsSearchedForByItsFolderName(): void
    {
        self::assertSame('1 1', MediaServerTitleLocation::searchName(null, '/media/Videos/Movies/1 1 (2018) {tmdb-413576}'));
        self::assertSame('Picard', MediaServerTitleLocation::searchName('  ', '/media/TV/Picard (2020) [tvdbid-364093]/'));
    }

    public function testATitleWithANameIsSearchedForByThatName(): void
    {
        self::assertSame('1+1', MediaServerTitleLocation::searchName('1+1', '/media/Videos/Movies/1 1 (2018) {tmdb-413576}'));
    }

    public function testATitleWithNeitherANameNorAFolderHasNoSearchName(): void
    {
        self::assertNull(MediaServerTitleLocation::searchName(null, ''));
        self::assertNull(MediaServerTitleLocation::searchName(null, '/'));
    }

    public function testAMappedServerFolderMatchesTheTitlePath(): void
    {
        $mapper = new PathMapper([['remote' => '/srv/TV', 'local' => '/media/TV']]);

        self::assertTrue(MediaServerTitleLocation::matches($mapper, ['/srv/TV/Scrubs (2026)/'], '/media/TV/Scrubs (2026)'));
        self::assertFalse(MediaServerTitleLocation::matches($mapper, ['/srv/TV/Scrubs (2001)'], '/media/TV/Scrubs (2026)'));
        self::assertFalse(MediaServerTitleLocation::matches($mapper, [''], ''));
    }
}
