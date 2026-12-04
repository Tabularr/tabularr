<?php

declare(strict_types=1);

namespace Tests\Unit\Nfo\Reading;

use App\Nfo\Reading\NfoBlock;
use App\Nfo\Reading\NfoCertification;
use App\Nfo\Reading\NfoLimits;
use App\Nfo\Reading\NfoParser;
use App\Nfo\Reading\NfoPerson;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The rules that turn a tag into a value, and the tags that give none. */
final class NfoBlockReaderTest extends TestCase
{
    /** @return iterable<string, array{0: string, 1: array{0: string|null, 1: int|null, 2: int|null, 3: int|null}}> */
    public static function ids(): iterable
    {
        yield 'a type in any case' => ['<uniqueid type=" IMDB ">tt0078748</uniqueid>', ['tt0078748', null, null, null]];
        yield 'the names in full' => [
            '<uniqueid type="themoviedb">348</uniqueid><uniqueid type="thetvdb">5</uniqueid>', [null, 348, 5, null],
        ];
        yield 'the element names' => [
            '<imdb_id>tt0078748</imdb_id><tmdbid>348</tmdbid><tvdbid>5</tvdbid><tvmazeid>6</tvmazeid>', ['tt0078748', 348, 5, 6],
        ];
        yield 'a type of another tool' => ['<uniqueid type="sonarr">55</uniqueid>', [null, null, null, null]];
        yield 'a bare id of IMDb' => ['<id>tt0078748</id>', ['tt0078748', null, null, null]];
        yield 'a bare number' => ['<id>348</id><uniqueid>5</uniqueid>', [null, null, null, null]];
        yield 'the same id twice' => ['<tmdbid>348</tmdbid><uniqueid type="tmdb">0348</uniqueid>', [null, 348, null, null]];
        yield 'two that differ' => ['<tmdbid>348</tmdbid><uniqueid type="tmdb">349</uniqueid>', [null, null, null, null]];
        yield 'two that differ and one again' => [
            '<tmdbid>348</tmdbid><tmdbid>349</tmdbid><tmdbid>348</tmdbid>', [null, null, null, null],
        ];
        yield 'two of IMDb that differ' => ['<id>tt0078748</id><imdbid>tt0078749</imdbid>', [null, null, null, null]];
        yield 'IMDb in its own spelling' => ['<imdbid>TT78748</imdbid><id>tt0078748</id>', ['tt0078748', null, null, null]];
        yield 'what is no id' => [
            '<imdbid>78748</imdbid><tmdbid>-1</tmdbid><tvdbid>0</tvdbid><tvmazeid>12345678901</tvmazeid>', [null, null, null, null],
        ];
        yield 'a query in place of an id' => ['<tmdbid>348 OR 1=1</tmdbid>', [null, null, null, null]];
    }

    /** @param array{0: string|null, 1: int|null, 2: int|null, 3: int|null} $expected */
    #[DataProvider('ids')]
    public function testIds(string $tags, array $expected): void
    {
        $ids = self::movie($tags)->ids;

        self::assertSame($expected, [$ids->imdb, $ids->tmdb, $ids->tvdb, $ids->tvmaze]);
    }

    /** A rename writes a name into a path, where a folder's token says which work the file is. */
    public function testANameHoldsNoTokenOfAnId(): void
    {
        $movie = self::movie('<title>Alien {tmdb-9} [Cut]</title><originaltitle>{imdb-tt0000009}</originaltitle><english_title>Alien [tvdbid=9]</english_title>'
            . '<sorttitle>{TVDB-9} Alien</sorttitle><set><name>Alien{tmdb-9}Films</name></set><tagline>In {tmdb-9}</tagline>');

        self::assertSame(
            ['Alien [Cut]', null, 'Alien', 'Alien', 'Alien Films', 'In {tmdb-9}'],
            [$movie->title, $movie->originalTitle, $movie->englishTitle, $movie->sortTitle, $movie->setName, $movie->tagline],
        );
    }

    /** @return iterable<string, array{0: string, 1: list<NfoCertification>}> */
    public static function certifications(): iterable
    {
        yield 'plain' => ['<mpaa>TV-MA</mpaa>', [new NfoCertification('TV-MA')]];
        yield 'with Rated' => ['<mpaa>Rated PG-13 for some violence</mpaa>', [new NfoCertification('PG-13')]];
        yield 'not rated' => ['<mpaa>Not Rated</mpaa>', [new NfoCertification('Not Rated')]];
        yield 'a country in words' => ['<mpaa>Australia:MA</mpaa>', [new NfoCertification('MA', 'Australia')]];
        yield 'a country before a slash' => ['<mpaa>de/16</mpaa>', [new NfoCertification('16', 'de')]];
        yield 'several' => [
            '<mpaa>Germany:FSK 16 / USA:R / USA:Rated R</mpaa>',
            [new NfoCertification('FSK 16', 'Germany'), new NfoCertification('R', 'USA')],
        ];
        yield 'certification when mpaa is empty' => ['<mpaa/><certification>US:R</certification>', [new NfoCertification('R', 'US')]];
        yield 'mpaa before certification' => ['<certification>US:R</certification><mpaa>NC-17</mpaa>', [new NfoCertification('NC-17')]];
        yield 'a colon that names no country' => ['<mpaa>TV-MA: Violence</mpaa>', [new NfoCertification('TV-MA: Violence')]];
        yield 'Rated with a colon' => ['<mpaa>Rated:R</mpaa>', [new NfoCertification('R')]];
        yield 'several without spaces' => ['<mpaa>USA:R/Germany:16</mpaa>', [new NfoCertification('R', 'USA'), new NfoCertification('16', 'Germany')]];
        yield 'a sentence' => ['<mpaa>' . str_repeat('long ', 20) . '</mpaa>', []];
    }

    /** @param list<NfoCertification> $expected */
    #[DataProvider('certifications')]
    public function testCertifications(string $tags, array $expected): void
    {
        self::assertEquals($expected, self::movie($tags)->certifications);
    }

    /** @return iterable<string, array{0: string, 1: array<string, float>}> */
    public static function ratings(): iterable
    {
        yield 'a site with its own top' => ['<rating name="imdb" max="10"><value>7.5</value></rating>', ['imdb' => 7.5]];
        yield 'another top' => ['<rating name="themoviedb" max="100"><value>75</value></rating>', ['tmdb' => 7.5]];
        yield 'a percentage' => ['<rating name="metacritic" max="100"><value>81</value></rating>', ['metacritic' => 81.0]];
        yield 'a percentage of ten' => ['<rating name="tomatometerallaudience" max="10"><value>9.1</value></rating>', ['rt_audience' => 91.0]];
        yield 'no top' => [
            '<rating name="imdb"><value>7</value></rating><rating name="metacritic"><value>70</value></rating>',
            ['imdb' => 7.0, 'metacritic' => 70.0],
        ];
        yield 'the first of two' => [
            '<rating name="imdb"><value>7</value></rating><rating name="IMDB"><value>8</value></rating>', ['imdb' => 7.0],
        ];
        yield 'none' => ['<rating name="imdb"><value>0.0</value></rating><rating name="tmdb"><value/></rating>', []];
        yield 'above its top' => ['<rating name="imdb" max="10"><value>11</value></rating>', []];
        yield 'a top of nothing' => ['<rating name="imdb" max="0"><value>5</value></rating>', []];
        yield 'what is no number' => ['<rating name="imdb"><value>1e9</value></rating><rating name="tmdb"><value>NAN</value></rating>', []];
        yield 'another site' => ['<rating name="trakt"><value>7</value></rating>', []];
        yield 'no name' => ['<rating><value>7</value></rating>', []];
    }

    /** @param array<string, float> $expected */
    #[DataProvider('ratings')]
    public function testRatings(string $ratings, array $expected): void
    {
        self::assertSame($expected, self::movie('<ratings>' . $ratings . '</ratings>')->ratings);
    }

    public function testABareRatingIsNotRead(): void
    {
        self::assertSame([], self::movie('<rating>7.5</rating><ratings><imdb>8</imdb></ratings>')->ratings);
    }

    /** @return iterable<string, array{0: string, 1: string|null, 2: int|null}> */
    public static function dates(): iterable
    {
        yield 'a date' => ['<premiered>2001-02-03</premiered>', '2001-02-03', 2001];
        yield 'a date with a time' => ['<premiered>2001-02-03 10:00:00</premiered>', '2001-02-03', 2001];
        yield 'the year of its own' => ['<premiered>2001-02-03</premiered><year>2000</year>', '2001-02-03', 2000];
        yield 'the next date when one is no date' => ['<premiered>2001-02-30</premiered><releasedate>2001-03-01</releasedate>', '2001-03-01', 2001];
        yield 'a year alone' => ['<year>1979</year>', null, 1979];
        yield 'no year' => ['<year>0</year>', null, null];
        yield 'zeros' => ['<premiered>0000-00-00</premiered>', null, null];
        yield 'another form' => ['<premiered>03.02.2001</premiered>', null, null];
        yield 'a date no tool knows' => ['<premiered>9999-12-31</premiered><releasedate>2001-03-01</releasedate>', '2001-03-01', 2001];
        yield 'a date no tool knows alone' => ['<premiered>9999-12-31</premiered>', null, null];
    }

    #[DataProvider('dates')]
    public function testDates(string $tags, ?string $date, ?int $year): void
    {
        $movie = self::movie($tags);

        self::assertSame([$date, $year], [$movie->releaseDate, $movie->year]);
    }

    public function testAnEpisodesOwnDateComesFirst(): void
    {
        self::assertSame('2001-02-03', self::block('episodedetails', '<premiered>2000-01-01</premiered><aired>2001-02-03</aired>')->releaseDate);
    }

    /** @return iterable<string, array{0: string, 1: int|null}> */
    public static function runtimes(): iterable
    {
        yield 'minutes' => ['117', 117];
        yield 'minutes with a unit' => ['117 min', 117];
        yield 'none' => ['0', null];
        yield 'hours' => ['1:57', null];
        yield 'seconds' => ['70200', null];
    }

    #[DataProvider('runtimes')]
    public function testRuntimes(string $text, ?int $minutes): void
    {
        self::assertSame($minutes, self::movie('<runtime>' . $text . '</runtime>')->runtimeMinutes);
    }

    public function testListsSplitOnKodisSeparatorAndCountEqualEntriesOnce(): void
    {
        $movie = self::movie('<genre>Drama / Science Fiction</genre><genre>drama</genre><genre>Action/Adventure</genre><genre/>');

        self::assertSame(['Drama', 'Science Fiction', 'Action/Adventure'], $movie->genres);
    }

    public function testAListIsCutShort(): void
    {
        $tags = '';
        for ($i = 0; $i < NfoLimits::LIST_ENTRIES + 5; $i++) {
            $tags .= '<tag>T' . $i . '</tag>';
        }

        self::assertCount(NfoLimits::LIST_ENTRIES, self::movie($tags)->tags);
    }

    public function testPeopleAreCutShort(): void
    {
        $tags = '';
        for ($i = 0; $i < NfoLimits::PEOPLE + 5; $i++) {
            $tags .= '<actor><name>A' . $i . '</name></actor>';
        }

        self::assertCount(NfoLimits::PEOPLE, self::movie($tags)->actors);
    }

    public function testThePeopleOfTwoTagsOfOneKindAreMerged(): void
    {
        $movie = self::movie('<credits>Wes Writer / Wren Writer</credits><writer>WES WRITER</writer><director>D</director><actor><role>No name</role></actor>');

        self::assertEquals([new NfoPerson('Wes Writer'), new NfoPerson('Wren Writer')], $movie->writers);
        self::assertEquals([new NfoPerson('D')], $movie->directors);
        self::assertSame([], $movie->actors);
    }

    public function testOneActorInTwoRolesStandsTwice(): void
    {
        $movie = self::movie('<actor><name>A</name><role>One</role></actor><actor><name>A</name><role>Two</role></actor>');

        self::assertEquals([new NfoPerson('A', 'One'), new NfoPerson('A', 'Two')], $movie->actors);
    }

    public function testAValueThatIsTooLongIsLeftOut(): void
    {
        $movie = self::movie(
            '<title>' . str_repeat('é', NfoLimits::SHORT_TEXT) . '</title><tagline>' . str_repeat('é', NfoLimits::SHORT_TEXT + 1) . '</tagline>'
            . '<plot>' . str_repeat('é', NfoLimits::LONG_TEXT + 1) . '</plot><outline>' . str_repeat('é', NfoLimits::LONG_TEXT) . '</outline>',
        );

        self::assertSame(NfoLimits::SHORT_TEXT, mb_strlen((string) $movie->title));
        self::assertNull($movie->tagline);
        self::assertSame(NfoLimits::LONG_TEXT, mb_strlen((string) $movie->plot));
    }

    public function testAPlotKeepsItsLinesAndATitleHasOne(): void
    {
        $movie = self::movie("<title>\n  A\r\n  B </title><plot>One\r\nTwo\rThree\n</plot>");

        self::assertSame(['A B', "One\nTwo\nThree"], [$movie->title, $movie->plot]);
    }

    public function testAnEmptyTagGivesWayToTheNextOfItsName(): void
    {
        self::assertSame('B', self::movie('<title/><title>B</title><title>C</title>')->title);
    }

    public function testThePlotComesBeforeTheOutline(): void
    {
        self::assertSame('P', self::movie('<outline>O</outline><plot>P</plot>')->plot);
        self::assertSame('O', self::movie('<outline>O</outline><plot> </plot>')->plot);
    }

    public function testASetIsANameOrATagThatHoldsOne(): void
    {
        self::assertSame('S', self::movie('<set>S</set>')->setName);
        self::assertSame('S', self::movie('<set tmdbcolid="5"><name>S</name><overview>O</overview></set>')->setName);
        self::assertNull(self::movie('<set><name/></set>')->setName);
    }

    public function testNumbersOfAShowAreTotals(): void
    {
        $show = self::block('tvshow', '<season>7</season><episode>120</episode><displayseason>1</displayseason>');

        self::assertSame([null, null, null], [$show->seasonNumber, $show->episodeNumber, $show->displaySeason]);
    }

    public function testMinusOneIsNoNumber(): void
    {
        $episode = self::block('episodedetails', '<season>-1</season><episode>0</episode><displayafterseason>2</displayafterseason>');

        self::assertSame([null, 0, 2], [$episode->seasonNumber, $episode->episodeNumber, $episode->displayAfterSeason]);
    }

    public function testABlockOfOneEpisodeKeepsItsTitle(): void
    {
        $tags = '<title>A</title><originaltitle>O</originaltitle><episode>3</episode><episodenumberend>%d</episodenumberend>';
        $one = self::block('episodedetails', sprintf($tags, 3));
        $several = self::block('episodedetails', sprintf($tags, 4));

        self::assertSame(['A', 'O', null], [$one->title, $one->originalTitle, $one->lastEpisodeNumber]);
        self::assertSame([null, null, 4], [$several->title, $several->originalTitle, $several->lastEpisodeNumber]);
    }

    public function testAnEpisodesSortTitleIsNotRead(): void
    {
        self::assertNull(self::block('episodedetails', '<sorttitle>One,  Two</sorttitle>')->sortTitle);
        self::assertSame('S', self::movie('<sorttitle>S</sorttitle>')->sortTitle);
    }

    public function testNumbersOfTooManyDigitsAreNone(): void
    {
        $episode = self::block('episodedetails', '<season>100000</season><episode>99999</episode>');

        self::assertSame([null, 99999], [$episode->seasonNumber, $episode->episodeNumber]);
    }

    public function testSeasonNamesAreCutShort(): void
    {
        $tags = '';
        for ($i = 0; $i < NfoLimits::LIST_ENTRIES + 5; $i++) {
            $tags .= '<namedseason number="' . $i . '">S</namedseason><seasonplot number="' . $i . '">P</seasonplot>';
        }
        $show = self::block('tvshow', $tags);

        self::assertCount(NfoLimits::LIST_ENTRIES, $show->seasonNames);
        self::assertCount(NfoLimits::LIST_ENTRIES, $show->seasonPlots);
    }

    public function testSeasonsWithoutANumberAreLeftOut(): void
    {
        $show = self::block('tvshow', '<namedseason number="0">Extras</namedseason><namedseason>X</namedseason><namedseason number="-1">Y</namedseason>');

        self::assertSame([0 => 'Extras'], $show->seasonNames);
    }

    public function testTheActiveOrderComesBeforeTheDisplayOrder(): void
    {
        $groups = '<episode_groups><group id="AIRED"/><group id="DVD" active="true"/></episode_groups>';

        self::assertSame('dvd', self::block('tvshow', '<displayorder>absolute</displayorder>' . $groups)->episodeOrder);
        self::assertSame('absolute', self::block('tvshow', '<displayorder>Absolute</displayorder>')->episodeOrder);
        self::assertNull(self::block('tvshow', '<displayorder>x y</displayorder>')->episodeOrder);
        self::assertNull(self::block('tvshow', '<displayorder>' . str_repeat('a', 33) . '</displayorder>')->episodeOrder);
        self::assertNull(self::movie($groups)->episodeOrder);
    }

    /** Only an active group says what the files are numbered in. A display order is what a player shows. */
    public function testTheActiveGroupIsKeptWithItsName(): void
    {
        $named = self::block('tvshow', '<episode_groups><group id="AIRED" name="Aired"/><group active="true" id="ALTERNATE" name=" Netflix  Cut "/><group active="true" id="DVD"/></episode_groups>');
        self::assertSame(['alternate', 'Netflix Cut'], [$named->episodeGroup, $named->episodeGroupName]);

        $unnamed = self::block('tvshow', '<episode_groups><group active="true" id="DVD" name=""/></episode_groups>');
        self::assertSame(['dvd', null], [$unnamed->episodeGroup, $unnamed->episodeGroupName]);

        $display = self::block('tvshow', '<displayorder>dvd</displayorder><episode_groups><group id="AIRED"/><group active="true" id="x y"/></episode_groups>');
        self::assertSame(['dvd', null, null], [$display->episodeOrder, $display->episodeGroup, $display->episodeGroupName]);
        self::assertNull(self::movie('<episode_groups><group active="true" id="DVD"/></episode_groups>')->episodeGroup);
    }

    /** @return iterable<string, array{0: string, 1: bool}> */
    public static function locks(): iterable
    {
        yield 'lockdata' => ['<lockdata>True</lockdata>', true];
        yield 'tmm_locked' => ['<tmm_locked>true</tmm_locked>', true];
        yield 'lockedfields' => ['<lockedfields>Name|Genres</lockedfields>', true];
        yield 'lockedfields of any length' => ['<lockedfields>' . str_repeat('Name|', 200) . '</lockedfields>', true];
        yield 'none' => ['<lockdata>false</lockdata><tmm_locked/><lockedfields/>', false];
    }

    #[DataProvider('locks')]
    public function testLocks(string $tags, bool $locked): void
    {
        self::assertSame($locked, self::movie($tags)->locked);
    }

    public function testTextIsKeptAsItIsWritten(): void
    {
        $hostile = '"><script>alert(1)</script>\'); DROP TABLE media_files; -- $(id) `id` %s';

        self::assertSame($hostile, self::movie('<title>' . htmlspecialchars($hostile, ENT_XML1) . '</title>')->title);
    }

    /**
     * The original titles of two films as Radarr wrote them on the live server. A joiner after a virama
     * at the end of a word draws the Malayalam chillu and the visible Telugu virama, so it stays.
     */
    public function testAnIndicTitleKeepsTheJoinerAfterAViramaAtTheEndOfAWord(): void
    {
        $malayalam = "ആര്\u{200D}ഡിഎക്സ്: റോബര്\u{200D}ട്ട് ഡോണി സേവ്യര്\u{200D}";
        $telugu = "సలార్: పార్ట్\u{200C} 1 – సీజ్\u{200C}ఫైర్\u{200C}";

        self::assertSame($malayalam, self::movie('<originaltitle>' . $malayalam . '</originaltitle>')->originalTitle);
        self::assertSame($telugu, self::movie('<originaltitle>' . $telugu . '</originaltitle>')->originalTitle);
    }

    private static function movie(string $tags): NfoBlock
    {
        return self::block('movie', $tags);
    }

    private static function block(string $root, string $tags): NfoBlock
    {
        $document = NfoParser::parse('<' . $root . '>' . $tags . '</' . $root . '>');
        self::assertCount(1, $document->blocks, $document->problem->name ?? $document->state->name);

        return $document->blocks[0];
    }
}
