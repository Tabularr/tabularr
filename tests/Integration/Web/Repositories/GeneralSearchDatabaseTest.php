<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Repositories;

use App\Core\Utils\TitleNormalizer;
use App\Web\Models\GeneralSearchResult;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Sqlite\StatementCount;
use Tests\Support\Web\SearchDatabaseTest;

/** Pins what the list's first part finds, on the migrated schema and its indexes. */
final class GeneralSearchDatabaseTest extends SearchDatabaseTest
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->title(1, 'Red Moon', ['release_year' => 2001, 'imdb_id' => 'tt123', 'tvdb_id' => 456, 'tmdb_id' => 789]);
        $this->title(2, 'Moon Red', ['release_year' => 2002, 'kind' => 'series']);
        $this->title(3, 'Red Blue Moon', ['kind' => 'album', 'artist' => 'Red Artist', 'release_year' => 2000]);
        $this->title(4, 'Café ÉTOILE 東京');
        $this->title(5, 'Literal%_\\Path');
        $this->title(6, "O'Brien");
        $this->title(7, 'Red Moonlight', ['kind' => null]);
        foreach ([2, 3] as $id) {
            $this->insert('media_volumes', ['id' => $id, 'media_title_id' => $id, 'number' => 1]);
            $this->insert('media_entries', ['id' => $id, 'media_title_id' => $id, 'media_volume_id' => $id,
                'number' => 1, 'name' => 'Red Entry', 'release_date' => $id === 2 ? '2001-01-01' : null]);
        }
        $this->insert('people', ['id' => 1, 'name' => 'Red Person']);
        $this->insert('people', ['id' => 2, 'name' => 'Red Uncredited']);
        $this->insert('media_title_people', ['media_title_id' => 1, 'person_id' => 1, 'role_kind' => 'actor']);
    }

    /**
     * @param list<string> $types
     * @param list<string> $expected
     * @param list<string> $hidden
     */
    #[DataProvider('searches')]
    public function testSearchRows(string $term, array $types, array $expected, int $limit = 100, array $hidden = []): void
    {
        $actual = self::keys($this->search($term, $types, $limit, $hidden));
        sort($actual);
        sort($expected);
        self::assertSame($expected, $actual);
    }

    /** @return iterable<string, array{0: string, 1: list<string>, 2: list<string>, 3?: int, 4?: list<string>}> */
    public static function searches(): iterable
    {
        $titles = ['movie', 'series', 'album'];
        $red = ['movie:1', 'series:2', 'album:3', 'movie:7'];
        yield 'AND terms and automatic prefix' => ['red moon', $titles, $red];
        yield 'quotes currently split terms' => ['"red moon"', $titles, $red];
        yield 'minus currently strips punctuation' => ['red -blue', $titles, ['album:3']];
        yield 'known year scope' => ['red 2001', $titles, ['movie:1']];
        yield 'imdb scope' => ['imdb:123', $titles, ['movie:1']];
        yield 'tvdb scope' => ['tvdb:456', $titles, ['movie:1']];
        yield 'tmdb scope' => ['tmdb:789', $titles, ['movie:1']];
        yield 'scope intersection' => ['red imdb:123 tvdb:456 tmdb:789', $titles, ['movie:1']];
        yield 'malformed id falls back to literal text' => ['imdb:garbage', $titles, []];
        yield 'unknown field is text' => ['title:red', $titles, []];
        yield 'asterisk stays inside FTS quoted atom' => ['red*', $titles, $red];
        yield 'FTS punctuation separators' => ['Literal%_\\Path', $titles, ['movie:5']];
        yield 'a percent sign no name starts with' => ['%', $titles, []];
        yield 'an underscore no name starts with' => ['_', $titles, []];
        yield 'a backslash no name starts with' => ['\\', $titles, []];
        yield 'folded accents and case' => ['CAFE etoile', $titles, ['movie:4']];
        yield 'unicode token' => ['東京', $titles, ['movie:4']];
        yield 'apostrophe' => ["O'Brien", $titles, ['movie:6']];
        yield 'sql injection stays text' => ["x' OR 1=1 --", $titles, []];
        yield 'empty input' => ['', $titles, []];
        yield 'whitespace input' => [" \t\n ", $titles, []];
        yield 'no selected types' => ['red', [], []];
        yield 'unsupported selected type' => ['red', ['unknown'], []];
        yield 'negative limit clamps to one' => ['Red Moon', ['movie'], ['movie:1'], -1];
        yield 'hidden title directory' => ['red', $titles, ['series:2', 'album:3', 'movie:7'], 100, ['/library/1']];
        yield 'empty hidden roots' => ['red', $titles, $red, 100, ['', ' ']];
        yield 'episode and track families' => ['red', ['episode', 'track'], ['episode:2', 'track:3']];
        yield 'entry release date year' => ['red 2001', ['episode', 'track'], ['episode:2']];
        yield 'entry parent year fallback' => ['red 2000', ['track'], ['track:3']];
        yield 'artist column scope' => ['red', ['artist'], ['artist:3']];
        yield 'person needs a credit' => ['red', ['person'], ['person:1']];
        yield 'a whole tvdb id' => ['456', $titles, ['movie:1']];
        yield 'a whole tmdb id' => ['789', $titles, ['movie:1']];
        yield 'part of an id' => ['45', $titles, []];
        yield 'a whole id of a type that is off' => ['456', ['series'], []];
        yield 'a whole id after a word' => ['red 456', $titles, []];
        yield 'a whole id before a word' => ['456 red', $titles, []];
        yield 'structured only skips non title branches' => ['imdb:123', ['episode', 'artist', 'person'], []];
    }

    /** Each UUID lookup includes its canonical owner and excludes a title containing the UUID as text. */
    #[DataProvider('musicBrainzColumns')]
    public function testMusicBrainzRows(string $table, string $column, string $type, string $expected): void
    {
        $uuid = 'AAAAAAAA-1111-4111-8111-AAAAAAAAAAAA';
        $extra = $table === 'media_titles' ? [$column => $uuid] : [];
        $this->title(8, 'UUID owner', $extra + ['kind' => 'album', 'artist' => 'UUID Artist']);
        if ($table === 'people') {
            $this->insert('people', ['id' => 8, 'name' => 'UUID Person', $column => $uuid]);
            $this->insert('media_entry_people', ['media_entry_id' => 3, 'person_id' => 8, 'role_kind' => 'performer']);
        } elseif ($table === 'media_entries') {
            $this->insert('media_volumes', ['id' => 8, 'media_title_id' => 8, 'number' => 1]);
            $this->insert('media_entries', ['id' => 8, 'media_title_id' => 8, 'media_volume_id' => 8,
                'number' => 1, 'name' => 'UUID Entry', $column => $uuid]);
        }
        $this->title(9, strtolower($uuid), ['kind' => 'album', 'artist' => strtolower($uuid)]);
        self::assertSame([$expected], self::keys($this->search(' ' . strtolower($uuid) . ' ', [$type])));
    }

    /** @return iterable<string, array{string, string, string, string}> */
    public static function musicBrainzColumns(): iterable
    {
        foreach (['artist', 'release_group', 'release'] as $column) {
            yield 'title ' . $column => ['media_titles', 'musicbrainz_' . $column . '_id', 'album', 'album:8'];
        }
        foreach (['recording', 'track', 'work'] as $column) {
            yield 'title from entry ' . $column => ['media_entries', 'musicbrainz_' . $column . '_id', 'album', 'album:8'];
            yield 'entry ' . $column => ['media_entries', 'musicbrainz_' . $column . '_id', 'track', 'track:8'];
        }
        yield 'artist' => ['media_titles', 'musicbrainz_artist_id', 'artist', 'artist:8'];
        yield 'person' => ['people', 'musicbrainz_artist_id', 'person', 'person:8'];
    }

    /** An IMDb id is found with and without its prefix, and its digits only at their full length. */
    public function testAWholeImdbIdFindsItsTitle(): void
    {
        $this->title(8, 'Numbered', ['imdb_id' => 'tt0903747']);
        $find = fn(string $term): array => array_column($this->search($term, ['movie']), 'entityId');

        self::assertSame([[8], [8], [8], []], [$find('tt0903747'), $find('TT0903747'), $find('0903747'), $find('903747')]);
    }

    /** A title found by its id alone follows the titles found by a name. */
    public function testATitleFoundByItsIdFollowsTheTitlesFoundByAName(): void
    {
        $this->title(8, 'Room 456');

        self::assertSame(['movie:8', 'movie:1'], self::keys($this->search('456', ['movie'])));
    }

    /** A year in a title's or an entry's own name counts as that year, whenever it came out. */
    public function testAYearInANameIsFoundBesideItsReleaseYear(): void
    {
        $this->title(8, 'Blade Runner 2049', ['release_year' => 2017]);
        $this->title(9, 'Blade Runner', ['release_year' => 2049]);
        $this->title(10, 'Blade Runner', ['release_year' => 1982]);
        $this->insert('media_entries', ['id' => 8, 'media_title_id' => 2, 'media_volume_id' => 2, 'number' => 2,
            'name' => 'Blade 2049', 'release_date' => '2017-01-01']);
        $found = self::keys($this->search('blade 2049', ['movie', 'episode']));
        sort($found);

        self::assertSame(['episode:8', 'movie:8', 'movie:9'], $found);
    }

    /** User values change bindings while the executable SQL keeps the same shape. */
    public function testSearchValuesStayBound(): void
    {
        $sql = function (string $term): array {
            $this->db->forget();
            $this->search($term, ['movie'], 100, ["/hidden%_' OR 1=1 --"]);

            return array_map(static fn(StatementCount $count): string => $count->sql, $this->db->counts);
        };

        self::assertSame($sql('Nobody Here'), $sql("x' OR 1=1 --"));
    }

    /** The exact name leads, then the names that start with the letters, then those that hold them. */
    public function testTheExactNameLeadsThenTheStartsThenTheRest(): void
    {
        $this->title(8, 'Moonlit Night');
        $this->title(9, 'Moonlit');
        $this->title(10, 'A Moonlit Walk');
        $this->title(11, 'Moonlit Album', ['kind' => 'album', 'artist' => 'Someone']);
        $this->title(12, 'Moonlit Zebra');

        self::assertSame(
            ['movie:9', 'movie:8', 'movie:12', 'album:11', 'movie:10'],
            self::keys($this->search('moonlit', ['movie', 'series', 'album'])),
        );
    }

    /** Metacharacters of LIKE and FTS5 are letters of a name. */
    public function testMetacharactersInANameAreLiteral(): void
    {
        $this->title(8, 'Literal%_\\Path Extended');
        $this->title(9, 'LiteralZZPath Literal Path');

        self::assertSame(['movie:5', 'movie:8', 'movie:9'], self::keys($this->search('Literal%_\\Path', ['movie'])));
    }

    /** Each kind's best hit in turn, so no kind fills the page alone. */
    public function testEveryKindTakesItsTurn(): void
    {
        self::assertSame(
            ['movie:1', 'artist:3', 'person:1', 'episode:2', 'file:3'],
            array_slice(self::keys($this->search('red', ['movie', 'artist', 'person', 'episode', 'file'])), 0, 5),
        );
    }

    /** A hit names the library that holds its folder, which tells two copies of one series apart. */
    public function testAHitNamesTheLibraryThatHoldsIt(): void
    {
        $this->title(40, 'The Office (US)', ['kind' => 'series', 'title_path' => '/tv/FOREIGN/The Office (US) (2005) (Spanish)']);
        $this->title(41, 'The Office (US)', ['kind' => 'series', 'title_path' => '/tv/TV-SHOW/The Office (US) (2005)']);
        $this->title(42, 'The Office (US) Outside', ['kind' => 'series', 'title_path' => '/elsewhere/The Office (US) Outside']);
        $found = $this->searchRepository(libraries: ['FOREIGN' => '/tv/FOREIGN', 'TV-SHOW' => '/tv/TV-SHOW'])->search('the office us', ['series'], 10);
        self::assertTrue($found->isSuccess(), $found->getMessage());
        $libraries = [];
        foreach ($found->getValue()['items'] as $hit) {
            $libraries[$hit->entityId] = $hit->libraryName;
        }
        ksort($libraries);

        self::assertSame([40 => 'FOREIGN', 41 => 'TV-SHOW', 42 => ''], $libraries);
    }

    /** An entry's own name leads to no other, and what it is part of comes beside it. */
    public function testAnEntryHitCarriesWhatItIsPartOf(): void
    {
        $hit = $this->search('red entry', ['track'])[0];

        self::assertSame(
            ['Red Entry', 'Red Blue Moon', 'Red Artist', 1, 1],
            [$hit->title, $hit->parentTitle, $hit->artist, $hit->volumeNumber, $hit->entryNumber],
        );
    }

    /** An entry with no name keeps none, since its parent's would list a season as one name. */
    public function testAnUnnamedEntryDoesNotTakeItsParentsName(): void
    {
        $this->insert('media_entries', ['id' => 9, 'media_title_id' => 2, 'media_volume_id' => 2, 'number' => 7, 'name' => '',
            'musicbrainz_recording_id' => 'b1a9c0de-1111-4222-8333-444455556666']);
        $hits = $this->search('b1a9c0de-1111-4222-8333-444455556666', ['episode']);

        self::assertSame(['episode:9'], self::keys($hits));
        self::assertSame(['', 'Moon Red'], [$hits[0]->title, $hits[0]->parentTitle]);
    }

    /** A title is found by any name a source gives it, and is listed once. */
    #[DataProvider('otherNames')]
    public function testATitleIsFoundByItsOtherNames(string $term): void
    {
        $this->title(8, 'The Melancholy of Haruhi Suzumiya', ['kind' => 'series']);
        $this->otherName(8, '涼宮ハルヒの憂鬱');
        $this->otherName(8, 'Die Melancholie der Haruhi Suzumiya');
        $this->otherName(8, 'Suzumiya Haruhi no Yuuutsu');

        self::assertSame(['series:8'], self::keys($this->search($term, ['movie', 'series'])));
    }

    /** @return iterable<string, array{string}> */
    public static function otherNames(): iterable
    {
        yield 'its main title and its names' => ['haruhi'];
        yield 'a word of another name' => ['yuuutsu'];
        yield 'the start of another name' => ['die melanch'];
        yield 'the start of a name in kanji and kana' => ['涼宮ハルヒ'];
        yield 'a word of kanji inside it' => ['憂鬱'];
        yield 'two words of one name' => ['suzumiya haruhi no'];
    }

    /** A main title leads a title found by another name of the same rank, and an exact other name leads both. */
    public function testAnotherNameRanksAfterAMainTitleOfTheSameRank(): void
    {
        $this->title(8, 'The Melancholy of Haruhi Suzumiya', ['kind' => 'series']);
        $this->otherName(8, 'Suzumiya Haruhi no Yuuutsu');
        $this->title(9, 'Suzumiya Fan Club and Friends of It', ['kind' => 'series']);

        self::assertSame(['series:9', 'series:8'], self::keys($this->search('suzumiya', ['series'])));
        self::assertSame('series:8', self::keys($this->search('Suzumiya Haruhi no Yuuutsu', ['series']))[0]);
    }

    /** One artist owns many albums and is listed once, under its name. */
    public function testAnArtistIsListedOnce(): void
    {
        foreach ([8 => 'Daft Punk', 9 => 'daft punk', 10 => 'Daft Punk Tribute', 11 => 'The Daft'] as $id => $artist) {
            $this->title($id, 'Album ' . $id, ['kind' => 'album', 'artist' => $artist]);
        }
        $this->title(12, 'A movie', ['artist' => 'Daft Director']);

        self::assertSame(['Daft Punk', 'Daft Punk Tribute', 'The Daft'], array_column($this->search('daft', ['artist']), 'title'));
    }

    /** A name that changes is found by its new letters alone, in both kinds of index. */
    public function testTheIndexesFollowAChangedName(): void
    {
        $this->db->exec("UPDATE people SET name = 'Jonathan Green' WHERE id = 1");

        self::assertSame([], $this->search('red person', ['person']));
        self::assertSame(['person:1'], self::keys($this->search('green', ['person'])));
        self::assertSame(['person:1'], self::keys($this->search('jona', ['person'])));
    }

    /** A title whose names two kinds of match find is there once, and a word of one letter counts too. */
    public function testEveryWordOfTheQueryCounts(): void
    {
        $this->title(8, 'Plan B Returns');
        $this->title(9, 'Plan C Returns');

        self::assertSame(['movie:8'], self::keys($this->search('returns b', ['movie'])));
        self::assertSame([], $this->search('returns q', ['movie']));
    }

    /** A title of a word so common that its names are read in one pass is found all the same. */
    public function testATitleAmongManyThatHoldTheWordIsFound(): void
    {
        $this->db->exec(
            "WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < 400)
             INSERT INTO media_titles (id, title, title_normalized, title_path, kind, created_at, updated_at)
             SELECT 1000 + i, 'Very Long Winded Story ' || i, 'very long winded story ' || i, '/l/' || i, 'movie', '2026', '2026' FROM n",
        );
        $this->title(2000, 'My Story');
        $this->title(2001, 'History');

        $found = self::keys($this->search('story', ['movie'], 10));
        self::assertSame('movie:2000', $found[0]);
        self::assertCount(10, $found);
        self::assertNotContains('movie:2001', self::keys($this->search('story', ['movie'], 500)));
    }

    /** With an id operator a title has to hold the words too, in any of its names. */
    public function testAnIdOperatorKeepsItsWords(): void
    {
        $this->otherName(1, 'Roter Mond');

        self::assertSame(['movie:1'], self::keys($this->search('tvdb:456 mond', ['movie'])));
        self::assertSame(['movie:1'], self::keys($this->search('tvdb:456 moon', ['movie'])));
        self::assertSame([], $this->search('tvdb:456 sun', ['movie']));
    }

    /** A year beside a word is tested on a title found by another name too. */
    public function testAYearIsTestedOnATitleFoundByAnotherName(): void
    {
        $this->otherName(1, 'Lune Rouge');
        $this->otherName(2, 'Lune Autre');

        self::assertSame(['movie:1'], self::keys($this->search('lune 2001', ['movie', 'series'])));
    }

    /** A name that only a connection that is off gave a title finds nothing, and finds the title again when it is on. */
    #[DataProvider('namesOfAConnection')]
    public function testANameOfAConnectionThatIsOffFindsNothing(string $term): void
    {
        $this->title(8, 'Red Moon', ['kind' => 'series']);
        $this->insert('connections', ['id' => 4, 'config_key' => 'sonarr-main', 'name' => 'Sonarr Main', 'type' => 'sonarr']);
        $this->otherName(8, 'Suzumiya Haruhi no Yuuutsu', 4);

        self::assertSame(['series:8'], self::keys($this->search($term, ['movie', 'series'])));
        self::assertTrue($this->db->exec('UPDATE connections SET enabled = 0 WHERE id = 4'));
        self::assertSame([], $this->search($term, ['movie', 'series']));
        self::assertTrue($this->db->exec("UPDATE connections SET enabled = 1, deleted_at = '2026-11-30 00:00:00' WHERE id = 4"));
        self::assertSame([], $this->search($term, ['movie', 'series']));
    }

    /** @return iterable<string, array{string}> */
    public static function namesOfAConnection(): iterable
    {
        yield 'a word of the name' => ['yuuutsu'];
        yield 'the start of the name' => ['suzumiya haru'];
        yield 'the whole name' => ['Suzumiya Haruhi no Yuuutsu'];
    }

    private function otherName(int $titleId, string $name, ?int $connectionId = null): void
    {
        $this->insert('media_title_names', ['media_title_id' => $titleId, 'connection_id' => $connectionId, 'kind' => 'alternate',
            'language' => null, 'name' => $name, 'name_normalized' => TitleNormalizer::normalize($name)]);
    }

    /**
     * @param list<string> $types
     * @param list<string> $workFolders
     * @return list<GeneralSearchResult>
     */
    private function search(string $term, array $types, int $limit = 100, array $workFolders = []): array
    {
        $found = $this->searchRepository(workFolders: array_values(array_filter($workFolders, static fn(string $path): bool => trim($path) !== '')))
            ->search($term, $types, max(1, $limit));
        self::assertTrue($found->isSuccess(), $found->getMessage());

        return $found->getValue()['items'];
    }
}
