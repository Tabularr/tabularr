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
        self::assertSame(['', 'Some Long Folder Name', ''], TitleFolderCut::parts('Some Long Folder Name'), 'its title is the whole name');
    }

    public function testATitleNoLongerThanItsFloorIsNeverCut(): void
    {
        self::assertNull(TitleFolderCut::cut('Short Title Here (2020) {tmdb-1}', 1, 20));
    }

    public function testAnIdTagInParenthesesStays(): void
    {
        self::assertSame('A Journey Through... (tvdb-442839)', TitleFolderCut::cut('A Journey Through Another World (tvdb-442839)', 10, 5));
        self::assertSame(['', 'A Journey', ' (2024) (tmdbid=7)'], TitleFolderCut::parts('A Journey (2024) (tmdbid=7)'));
        self::assertSame(['', 'A Journey (Mal-Adjusted)', ''], TitleFolderCut::parts('A Journey (Mal-Adjusted)'));
    }

    public function testPartsSeparateTheTitleFromTheYearAndTags(): void
    {
        self::assertSame(['', 'A Movie', ' (2019) {tmdb-603}'], TitleFolderCut::parts('A Movie (2019) {tmdb-603}'));
        self::assertSame(['', 'The Show', ' [imdb-tt1]'], TitleFolderCut::parts('The Show [imdb-tt1]'));
    }

    /** A title in a script without spaces is cut after a whole character. */
    public function testATitleWithoutSpacesIsCutAfterACharacter(): void
    {
        self::assertSame('誰も知らない長い旅の終わりについに家に帰って... (2020)', TitleFolderCut::cut('誰も知らない長い旅の終わりについに家に帰ってきたあの夜の物語 (2020)', 5, 20));
    }

    /** @return iterable<string, array{string}> */
    public static function replacements(): iterable
    {
        foreach (['_', '-', '.', '~', '+', '!', '#', '=', '\'', ',', '[', '{', '★', '・', '--', '_-', 'x', 'é', 'and'] as $replacement) {
            yield $replacement => [$replacement];
        }
    }

    /**
     * Replace Special Characters writes the year as `_2024_` when "(" and ")" are among its extra
     * characters, and the cut keeps such a year where it keeps one in parentheses, whichever symbols
     * the person replaces them with.
     */
    #[DataProvider('replacements')]
    public function testAYearWrittenWithAReplacementCharacterStays(string $replacement): void
    {
        $year = $replacement . '2024' . $replacement;
        $name = 'A Journey Through Another World - Raising Kids While Adventuring ' . $year . ' {tvdb-442839}';

        self::assertSame(['', 'A Journey Through Another World - Raising Kids While Adventuring', ' ' . $year . ' {tvdb-442839}'], TitleFolderCut::parts($name));
        self::assertSame('A Journey Through Another World... ' . $year . ' {tvdb-442839}', TitleFolderCut::cut($name, 30, 20));
        self::assertSame('A Journey Through... ' . $year, TitleFolderCut::cut('A Journey Through Another World ' . $year, 10, 5), 'a year that ends the name stays too');
        self::assertSame(['', 'A Journey Through Another World', ' ' . $year . ' {tvdb-442839}'], TitleFolderCut::parts('A Journey Through Another World ' . $year . ' {tvdb-442839}'));
        self::assertSame(['', 'A Journey', $year . '{tvdb-1}'], TitleFolderCut::parts('A Journey' . $year . '{tvdb-1}'), 'a name without spaces keeps it too');
    }

    /** Only the year in the place the naming puts it counts, so a number in the title that only looks like one is title text. */
    public function testANumberInTheTitleThatLooksLikeAYearIsTitleText(): void
    {
        self::assertSame(['', 'Blade Runner 2049', ' _2017_ {tmdb-335984}'], TitleFolderCut::parts('Blade Runner 2049 _2017_ {tmdb-335984}'));
        self::assertSame(['', '1917', ' _2019_'], TitleFolderCut::parts('1917 _2019_'));
        self::assertSame(['', 'Blade Runner _2049_', ' _2017_ {tmdb-335984}'], TitleFolderCut::parts('Blade Runner _2049_ _2017_ {tmdb-335984}'));
        self::assertSame(['', 'Some Title _1999_', ' (2024) {tvdb-1}'], TitleFolderCut::parts('Some Title _1999_ (2024) {tvdb-1}'), 'a year in parentheses is the year');
        self::assertSame(['', 'Some Title _1999_ Remastered', ' {tvdb-1}'], TitleFolderCut::parts('Some Title _1999_ Remastered {tvdb-1}'), 'a number with words after it is title text');
        self::assertSame(['', 'Dusk Sky-', '-2014-'], TitleFolderCut::parts('Dusk Sky--2014-'), 'a sign of the title stays in it');
        self::assertSame(['', 'S.W.A.T.', ' .2017. {tvdb-328687}'], TitleFolderCut::parts('S.W.A.T. .2017. {tvdb-328687}'));
        self::assertSame(['', 'Agent', ' x2024x'], TitleFolderCut::parts('Agent x2024x'), 'a letter can be the replacement');
        self::assertSame(['', 'Blade Runner 2049', ' 2017 {tmdb-335984}'], TitleFolderCut::parts('Blade Runner 2049 2017 {tmdb-335984}'), 'a space or a blank replacement leaves the year alone');
        self::assertSame(['', '1917', ' 2019'], TitleFolderCut::parts('1917 2019'));
        self::assertSame(['', 'Monster Musume', ' .2015'], TitleFolderCut::parts('Monster Musume .2015'), 'a dot replacement loses its last dot at the end of a name');
        self::assertSame(['', 'Akiba\'s Trip - The...', '2017'], TitleFolderCut::parts('Akiba\'s Trip - The...2017'), 'the dots of a cut stay with the title');
        self::assertSame(['', 'Becoming an...', '1984.[tmdbid-335984]'], TitleFolderCut::parts('Becoming an...1984.[tmdbid-335984]'));
        self::assertSame('A Journey Through... 2024 {tvdb-442839}', TitleFolderCut::cut('A Journey Through Another World 2024 {tvdb-442839}', 10, 5));
        self::assertSame(['', '1917', ''], TitleFolderCut::parts('1917'), 'a name that is only a number is its title');
        self::assertSame(['', 'Gintama the Movie 2026...', ' {tvdbid=373124}'], TitleFolderCut::parts('Gintama the Movie 2026... {tvdbid=373124}'), 'a number a cut ended at is no year');
        self::assertSame(['', 'Gintama the Movie -2026-...', ' {tvdbid=373124}'], TitleFolderCut::parts('Gintama the Movie -2026-... {tvdbid=373124}'));
        self::assertSame(['', 'Resolution 1080', ' {tvdb-1}'], TitleFolderCut::parts('Resolution 1080 {tvdb-1}'), 'a number that is no year stays in the title');
        self::assertSame(['', 'Wonder Woman', ' 1984 {tmdb-464052}'], TitleFolderCut::parts('Wonder Woman 1984 {tmdb-464052}'), 'with no year in the name, its last number is kept as the year');
        self::assertSame(['', 'Agent x2024', ''], TitleFolderCut::parts('Agent x2024'), 'the same text stands on both sides');
        self::assertSame(['', '_2024_', ''], TitleFolderCut::parts('_2024_'), 'a name that is only the year is its title');
    }

    /** A title cut once, with its three dots before the year, is not cut again. */
    #[DataProvider('replacements')]
    public function testACutNameIsNotCutAgain(string $replacement): void
    {
        $cut = 'A Journey Through Another World...' . $replacement . '2024' . $replacement . '{tvdb-442839}';

        self::assertSame(['', 'A Journey Through Another World...', $replacement . '2024' . $replacement . '{tvdb-442839}'], TitleFolderCut::parts($cut));
        self::assertSame('A Journey Through Another World...', TitleFolderCut::toMostCharacters(TitleFolderCut::parts($cut)[1], 34, false));
    }

    /**
     * Shorten the Title Folder reads a name as Shorten Long Titles does, so a tag that stands apart
     * from the next with a dash, and what follows the year, stay whole too.
     */
    public function testTagsApartWithDashesAndWhatFollowsTheYearStay(): void
    {
        self::assertSame(
            'As a Reincarnated Aristocrat, I\'ll Use My Appraisal...{tvdb-434704}-(tmdbid-237150)',
            TitleFolderCut::cut('As a Reincarnated Aristocrat, I\'ll Use My Appraisal Skill to Rise in the World-{tvdb-434704}-(tmdbid-237150)', 20, 5),
        );
        self::assertSame(
            'Fireproof But Much... (2008) - {tvdb-8092} - [tmdbid=14438]',
            TitleFolderCut::cut('Fireproof But Much Longer Than It Was (2008) - {tvdb-8092} - [tmdbid=14438]', 10, 5),
        );
        self::assertSame('The Long Movie Title... (2019) - Bluray-1080p', TitleFolderCut::cut('The Long Movie Title Goes On (2019) - Bluray-1080p', 5, 5));
    }
}
