<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Core\Files\TitleFolderCut;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * {@see TitleFolderCut} cuts only the title of a title folder's name, after a whole word with
 * three dots, keeps the most words that make the room asked for, never cuts the year or a tag in
 * brackets or braces, keeps at least its floor of characters, and leaves a name with nothing
 * after its title alone, because Windows keeps no folder name that ends in a dot.
 */
final class TitleFolderCutTest extends TestCase
{
    private const string JOURNEY = 'A Journey Through Another World - Raising Kids W... (2024) {tvdb-442839}';

    /** @return iterable<string, array{int, int, string}> */
    public static function cuts(): iterable
    {
        yield 'two characters keep all but the last word' => [2, 20, 'A Journey Through Another World - Raising Kids... (2024) {tvdb-442839}'];
        yield 'ten characters keep five words' => [10, 20, 'A Journey Through Another World... (2024) {tvdb-442839}'];
        yield 'twenty characters keep four words, 25 characters' => [20, 20, 'A Journey Through Another... (2024) {tvdb-442839}'];
        yield 'a lower floor lets three words do' => [24, 10, 'A Journey Through... (2024) {tvdb-442839}'];
    }

    #[DataProvider('cuts')]
    public function testTheTitleKeepsTheMostWholeWordsThatMakeTheRoom(int $loss, int $floor, string $expected): void
    {
        $cut = TitleFolderCut::cut(self::JOURNEY, $loss, $floor);

        self::assertSame($expected, $cut);
        self::assertGreaterThanOrEqual($loss, mb_strlen(self::JOURNEY) - mb_strlen((string) $cut));
        self::assertStringEndsWith('... (2024) {tvdb-442839}', (string) $cut, 'the year and the tag stay whole');
    }

    /** "A Journey Through" has 17 characters, under the floor of 20, so no cut makes 24 characters of room. */
    public function testACutNeverKeepsFewerCharactersThanItsFloor(): void
    {
        self::assertNull(TitleFolderCut::cut(self::JOURNEY, 24, 20));
    }

    public function testEveryTagAfterTheTitleStays(): void
    {
        self::assertSame(
            'Show Name With a Very Long Title... (2020) [imdb-tt0123456] {tvdb-1}',
            TitleFolderCut::cut('Show Name With a Very Long Title Here and There (2020) [imdb-tt0123456] {tvdb-1}', 10, 20),
        );
    }

    /** Windows keeps no folder name that ends in a dot, so the cut of a folder with nothing after its title has no three dots. */
    public function testAFolderWithNothingAfterItsTitleIsCutWithoutDots(): void
    {
        self::assertSame('Some Long Folder Name Without a Year or Any', TitleFolderCut::cut('Some Long Folder Name Without a Year or Any Tag', 4, 5));
        self::assertSame('Some Long Folder Name', TitleFolderCut::cut('Some Long Folder Name - Without', 5, 5), 'no loose dash is left at the end');
        self::assertNull(TitleFolderCut::cut('Some Long Folder Name', 5, 20), 'its floor still holds');
        self::assertSame(['Some Long Folder Name', ''], TitleFolderCut::split('Some Long Folder Name'), 'its title is the whole name');
    }

    public function testATitleNoLongerThanItsFloorIsNeverCut(): void
    {
        self::assertNull(TitleFolderCut::cut('Short Title Here (2020) {tmdb-1}', 1, 20));
    }

    public function testAnIdTagInParenthesesStays(): void
    {
        self::assertSame('A Journey Through... (tvdb-442839)', TitleFolderCut::cut('A Journey Through Another World (tvdb-442839)', 10, 5));
        self::assertSame(['A Journey', ' (2024) (tmdbid=7)'], TitleFolderCut::split('A Journey (2024) (tmdbid=7)'));
        self::assertSame(['A Journey (Mal-Adjusted)', ''], TitleFolderCut::split('A Journey (Mal-Adjusted)'));
    }

    public function testSplitSeparatesTheTitleFromTheYearAndTags(): void
    {
        self::assertSame(['A Movie', ' (2019) {tmdb-603}'], TitleFolderCut::split('A Movie (2019) {tmdb-603}'));
        self::assertSame(['The Show', ' [imdb-tt1]'], TitleFolderCut::split('The Show [imdb-tt1]'));
    }

    /** A title in a script without spaces is cut after a whole character. */
    public function testATitleWithoutSpacesIsCutAfterACharacter(): void
    {
        self::assertSame('誰も知らない長い旅の終わりについに家に帰って... (2020)', TitleFolderCut::cut('誰も知らない長い旅の終わりについに家に帰ってきたあの夜の物語 (2020)', 5, 20));
    }
}
