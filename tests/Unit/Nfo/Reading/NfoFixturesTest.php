<?php

declare(strict_types=1);

namespace Tests\Unit\Nfo\Reading;

use App\Nfo\Reading\NfoBlock;
use App\Nfo\Reading\NfoDocument;
use App\Nfo\Reading\NfoMusic;
use App\Nfo\Reading\NfoParser;
use App\Nfo\Reading\NfoPerson;
use App\Nfo\Reading\NfoRoot;
use App\Nfo\Reading\NfoState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What the reader makes of the files Sonarr, Radarr, Jellyfin, Emby, and tinyMediaManager
 * write. `tests/Fixtures/Nfo` holds one file per kind and tool, recorded in the lab with
 * invented titles, or built from the tool's source for tinyMediaManager.
 */
final class NfoFixturesTest extends TestCase
{
    private const string DIRECTORY = __DIR__ . '/../../../Fixtures/Nfo';

    /** The fixtures that hold an address and no XML. */
    private const array ADDRESS_ONLY = ['sonarr-tvshow-url-only', 'sonarr5-tvshow-url-only'];

    private const string ARTIST_ID = '11111111-1111-4111-8111-111111111111';

    private const string RELEASE_ID = '22222222-2222-4222-8222-222222222222';

    private const string GROUP_ID = '33333333-3333-4333-8333-333333333333';

    /** The fixtures that hold two blocks. */
    private const array DOUBLE = [
        'emby-double-episode', 'sonarr-double-episode', 'sonarr5-double-episode', 'tinymediamanager-double-episode',
    ];

    /** @return iterable<string, array{0: string}> */
    public static function fixtures(): iterable
    {
        $paths = glob(self::DIRECTORY . '/*.nfo');
        foreach ($paths === false ? [] : $paths as $path) {
            yield basename($path, '.nfo') => [basename($path, '.nfo')];
        }
    }

    public function testEveryToolHasItsFixtures(): void
    {
        $names = array_keys(iterator_to_array(self::fixtures()));

        self::assertCount(48, $names);
        foreach (['sonarr-', 'sonarr5-', 'radarr-', 'radarr7-', 'jellyfin-', 'emby-', 'tinymediamanager-', 'lidarr-', 'kodi-'] as $tool) {
            self::assertNotEmpty(array_filter($names, static fn(string $name): bool => str_starts_with($name, $tool)), $tool);
        }
    }

    #[DataProvider('fixtures')]
    public function testEveryFixtureIsReadWithItsRootAndItsBlocks(string $name): void
    {
        $document = self::read($name);
        $blocks = match (true) {
            in_array($name, self::ADDRESS_ONLY, true) => 0,
            in_array($name, self::DOUBLE, true) => 2,
            default => 1,
        };
        $root = match (true) {
            str_contains($name, 'tvshow') => NfoRoot::Show,
            str_contains($name, 'movie') => NfoRoot::Movie,
            str_contains($name, 'season') => NfoRoot::Season,
            str_contains($name, 'album') => NfoRoot::Album,
            str_contains($name, 'artist') => NfoRoot::Artist,
            default => NfoRoot::Episode,
        };

        self::assertSame(NfoState::Read, $document->state);
        self::assertNull($document->problem);
        self::assertCount($blocks, $document->blocks);
        foreach ($document->blocks as $block) {
            self::assertSame($root, $block->root);
        }
    }

    #[DataProvider('fixtures')]
    public function testNoFixtureSkipsATagTheAppHasAUseFor(string $name): void
    {
        self::assertSame(
            [],
            array_diff(array_keys(self::read($name)->skippedTags), [
                'x-unknown', 'airsbefore_season', 'airsbefore_episode',
                // What no page of the app shows of an album and an artist.
                'artistdesc', 'boxset', 'compilation', 'disambiguation', 'duration', 'gender', 'instruments', 'mood', 'releasestatus', 'runtime', 'theme', 'videourl', 'yearsactive',
            ]),
        );
    }

    /** @return iterable<string, array{0: string}> */
    public static function sonarrVersions(): iterable
    {
        yield 'Sonarr 4' => ['sonarr'];
        yield 'Sonarr 5' => ['sonarr5'];
    }

    #[DataProvider('sonarrVersions')]
    public function testSonarrsShow(string $tool): void
    {
        $document = self::read($tool . '-tvshow-with-url');
        $show = self::only($document);

        self::assertSame('Lab & Invented', $show->title);
        self::assertSame('An invented plot with an & sign, a "quote", and a ’curly’ one – é.', $show->plot);
        self::assertSame(['TV-14' => null], array_column($show->certifications, 'country', 'rating'));
        self::assertSame([99900001, 99900002, 'tt9990003', 180], [$show->ids->tvdb, $show->ids->tmdb, $show->ids->imdb, $show->ids->tvmaze]);
        self::assertSame(['Adventure', 'Drama', 'Science Fiction'], $show->genres);
        self::assertSame('Ended', $show->status);
        self::assertSame(['2002-09-20', 2002], [$show->releaseDate, $show->year]);
        self::assertSame(['Lab Studio'], $show->studios);
        self::assertCount(9, $show->actors);
        self::assertEquals(new NfoPerson('Actor 1', 'Role 1'), $show->actors[0]);
        self::assertSame([], $show->ratings, 'a rating with no name is of no known site');
        self::assertSame(99900001, $document->addressIds->tvdb);
    }

    #[DataProvider('sonarrVersions')]
    public function testSonarrsAddressAlone(string $tool): void
    {
        $document = self::read($tool . '-tvshow-url-only');

        self::assertSame([99900001, null], [$document->addressIds->tvdb, $document->addressIds->tmdb]);
    }

    #[DataProvider('sonarrVersions')]
    public function testSonarrsDoubleEpisode(string $tool): void
    {
        [$first, $second] = self::read($tool . '-double-episode')->blocks;

        self::assertSame([1, 5, '2002-10-25', 99910001], self::numbers($first));
        self::assertSame([1, 6, '2002-11-01', 99910002], self::numbers($second));
        self::assertSame(['Lab & Invented', 'Lab & Invented'], [$first->title, $second->title]);
    }

    #[DataProvider('sonarrVersions')]
    public function testSonarrsSpecial(string $tool): void
    {
        self::assertSame([0, 2, '2006-07-28', 99910001], self::numbers(self::only(self::read($tool . '-special'))));
    }

    /** @return iterable<string, array{0: string}> */
    public static function radarrVersions(): iterable
    {
        yield 'Radarr 6' => ['radarr'];
        yield 'Radarr 7' => ['radarr7'];
    }

    #[DataProvider('radarrVersions')]
    public function testRadarrsMovie(string $tool): void
    {
        $document = self::read($tool . '-movie-with-url');
        $movie = self::only($document);

        self::assertSame(['Lab & Invented', 'Lab Invented', 'lab invented'], [$movie->title, $movie->originalTitle, $movie->sortTitle]);
        self::assertSame(['imdb' => 8.4, 'tmdb' => 8.176, 'rt_critic' => 93.0], $movie->ratings);
        self::assertSame([117, '1979-05-28', 1979], [$movie->runtimeMinutes, $movie->releaseDate, $movie->year]);
        self::assertSame(['tt9992002', 99920001], [$movie->ids->imdb, $movie->ids->tmdb]);
        self::assertSame(['Lab Collection', 'Released'], [$movie->setName, $movie->status]);
        self::assertEquals([[new NfoPerson('Dana Director')], [new NfoPerson('Wren Writer')]], [$movie->directors, $movie->writers]);
        self::assertSame([], $movie->countries);
        self::assertNull($movie->tagline);
        self::assertSame(['tt9992002', 99920001], [$document->addressIds->imdb, $document->addressIds->tmdb]);
    }

    public function testJellyfinsShow(): void
    {
        $show = self::only(self::read('jellyfin-tvshow'));

        self::assertSame(['Lab Show', 'Orig title', 'Sort title'], [$show->title, $show->originalTitle, $show->sortTitle]);
        self::assertSame(['Show plot (edited)', 'The tagline'], [$show->plot, $show->tagline]);
        self::assertSame(['MA' => 'Australia'], array_column($show->certifications, 'country', 'rating'));
        self::assertSame([['StudioA', 'StudioB'], ['Canada'], ['One', 'Two'], ['NfoTag']], [$show->studios, $show->countries, $show->genres, $show->tags]);
        self::assertSame([99900001, 99900002, 'tt9990003', 99900004], [$show->ids->tvdb, $show->ids->tmdb, $show->ids->imdb, $show->ids->tvmaze]);
        self::assertSame(['imdb' => 7.5, 'tmdb' => 6.1], $show->ratings);
        self::assertEquals([new NfoPerson('Ann Actor', 'Pilot'), new NfoPerson('Bo Guest', 'Cook', guest: true)], $show->actors);
        self::assertEquals([new NfoPerson('Wes Writer'), new NfoPerson('Wren Writer')], $show->writers);
        self::assertEquals([new NfoPerson('Pru Producer')], $show->producers);
        self::assertSame([1 => 'Named One'], $show->seasonNames);
        self::assertSame([null, null], [$show->seasonNumber, $show->episodeNumber]);
        self::assertSame(44, $show->runtimeMinutes);
        self::assertFalse($show->locked);
    }

    /**
     * Jellyfin and Emby write a producer and a guest star as an actor with a type, and a writer twice. Both
     * files were written by the servers' own NFO savers on 2026-11-26, from people put in their editors.
     */
    #[DataProvider('peopleWriters')]
    public function testAnActorsTypeSaysWhatThePersonDid(string $tool): void
    {
        $block = self::read($tool . '-episode-people')->blocks[0];
        $names = self::names(...);

        self::assertNotContains('Gareth Davies', $names($block->actors), 'A producer is no actor.');
        self::assertSame(['Gareth Davies'], $names($block->producers));
        self::assertSame(['Joss Whedon'], $names($block->directors));
        self::assertEqualsCanonicalizing(['Joss Whedon', 'Tim Minear'], $names($block->writers));
        self::assertEqualsCanonicalizing(['Ron Glass', 'Björk Guðmundsdóttir'], $names(array_values(array_filter($block->actors, static fn(NfoPerson $person): bool => $person->guest))));
        self::assertContains('渡辺 信一郎', $names($block->actors));
        self::assertContains('Hoban <Wash> Washburne & co', array_map(static fn(NfoPerson $person): ?string => $person->role, $block->actors));
    }

    /**
     * @param list<NfoPerson> $people
     * @return list<string>
     */
    private static function names(array $people): array
    {
        return array_map(static fn(NfoPerson $person): string => $person->name, $people);
    }

    /** @return iterable<string, array{string}> */
    public static function peopleWriters(): iterable
    {
        yield 'jellyfin' => ['jellyfin'];
        yield 'emby' => ['emby'];
    }

    /**
     * Kodi 20 exports 1970-01-01 and 1970 for a date it does not know, and they are none. Both files are
     * Kodi's own export of Emby's, read with its local information scraper on 2026-11-26.
     */
    public function testKodisDateOfNoneIsNone(): void
    {
        foreach (['kodi-episode-people', 'kodi-tvshow-no-date'] as $name) {
            $block = self::read($name)->blocks[0];
            self::assertSame([null, null], [$block->releaseDate, $block->year], $name);
        }
        $episode = self::read('kodi-episode-people')->blocks[0];
        self::assertSame(['Serenity', 22], [$episode->title, $episode->runtimeMinutes]);
        self::assertSame(['Tim Minear', 'Joss Whedon'], array_map(static fn(NfoPerson $person): string => $person->name, $episode->writers));
        self::assertSame('Nathan Fillion', ($episode->actors[0] ?? null)?->name, 'Kodi keeps the order it was given.');

        $of = static fn(string $tags): NfoBlock => NfoParser::parse('<movie><title>A</title>' . $tags . '</movie>')->blocks[0];
        self::assertSame([null, 1970], [$of('<year>1970</year>')->releaseDate, $of('<year>1970</year>')->year], 'A year alone is a year.');
        self::assertSame(['1970-01-02', 1970], [$of('<premiered>1970-01-02</premiered><year>1970</year>')->releaseDate, $of('<premiered>1970-01-02</premiered><year>1970</year>')->year]);
        self::assertSame(['1999-03-31', 1999], [$of('<premiered>1970-01-01</premiered><releasedate>1999-03-31</releasedate><year>1999</year>')->releaseDate, $of('<premiered>1970-01-01</premiered><year>1999</year>')->year]);
    }

    /** Any other kind, as Jellyfin's composer or lyricist, is crew with its kind as the job. */
    public function testAnActorOfAnotherKindIsCrew(): void
    {
        $block = NfoParser::parse('<episodedetails><title>A</title><season>1</season><episode>1</episode>'
            . '<actor><name>Bear McCreary</name><type>Composer</type></actor><actor><name>Wash</name><type>Actor</type></actor>'
            . '<actor><name>Kaylee</name></actor><actor><name>Jayne</name><type>Writer</type></actor><actor><name>Inara</name><type>director</type></actor>'
            . '</episodedetails>')->blocks[0];

        self::assertSame(['Wash', 'Kaylee'], array_map(static fn(NfoPerson $person): string => $person->name, $block->actors));
        self::assertSame([['Bear McCreary', 'Composer']], array_map(static fn(NfoPerson $person): array => [$person->name, $person->role], $block->crew));
        self::assertSame(['Jayne'], array_map(static fn(NfoPerson $person): string => $person->name, $block->writers));
        self::assertSame(['Inara'], array_map(static fn(NfoPerson $person): string => $person->name, $block->directors));
    }

    public function testJellyfinsDoubleEpisodeGivesNoJoinedText(): void
    {
        $episode = self::only(self::read('jellyfin-double-episode'));

        self::assertSame([1, 2, 3], [$episode->seasonNumber, $episode->episodeNumber, $episode->lastEpisodeNumber]);
        self::assertNull($episode->title);
        self::assertNull($episode->plot);
        self::assertSame('2011-01-02', $episode->releaseDate);
    }

    public function testJellyfinsSeason(): void
    {
        $season = self::only(self::read('jellyfin-season'));

        self::assertSame([1, 'From season.nfo', 'Season plot (edited)'], [$season->seasonNumber, $season->title, $season->plot]);
    }

    public function testEmbysDoubleEpisodeKeepsItsCdataWhole(): void
    {
        [$first, $second] = self::read('emby-double-episode')->blocks;

        self::assertSame([1, 2, '2011-01-02', 99910003], self::numbers($first));
        self::assertSame([1, 3, '2011-01-02', null], self::numbers($second));
        self::assertSame(['NFO plot 1x2', 'NFO plot 1x3 (edited)'], [$first->plot, $second->plot]);
        self::assertSame(['Double one', 'Double two'], [$first->title, $second->title]);
        self::assertSame([null, null], [$first->sortTitle, $second->sortTitle]);
    }

    public function testEmbysShowNamesItsOrder(): void
    {
        $show = self::only(self::read('emby-tvshow'));

        self::assertSame(['aired', null], [$show->episodeOrder, $show->episodeGroup], 'Its groups name no active one.');
        self::assertSame('Show plot (edited)', $show->plot);
    }

    public function testTinyMediaManagersMovie(): void
    {
        $movie = self::only(self::read('tinymediamanager-movie'));

        self::assertSame(['R' => 'US'], array_column($movie->certifications, 'country', 'rating'));
        self::assertSame(['DIRECTORS_CUT', 'BLURAY'], [$movie->edition, $movie->source]);
        self::assertSame(['English', 'French'], $movie->languages);
        self::assertSame(['Lab Invented Movie', 'lab.invented.movie.mkv'], [$movie->englishTitle, $movie->originalFileName]);
        self::assertSame(['tt9992002', 99920001], [$movie->ids->imdb, $movie->ids->tmdb]);
        self::assertEquals([new NfoPerson('Pru Producer', 'Producer')], $movie->producers);
        self::assertEquals([new NfoPerson('Cas Crew', 'Editing')], $movie->crew);
        self::assertSame('Lab Set', $movie->setName);
        self::assertTrue($movie->locked);
    }

    public function testTinyMediaManagersShow(): void
    {
        $show = self::only(self::read('tinymediamanager-tvshow'));

        self::assertSame(['aired', 'aired', null], [$show->episodeOrder, $show->episodeGroup, $show->episodeGroupName]);
        self::assertSame([[1 => 'Named One'], [1 => 'Plot of one']], [$show->seasonNames, $show->seasonPlots]);
        self::assertSame(['TV-14' => 'US'], array_column($show->certifications, 'country', 'rating'));
        self::assertFalse($show->locked, 'an empty tmm_locked locks nothing');
    }

    public function testTinyMediaManagersDoubleEpisode(): void
    {
        [$first, $second] = self::read('tinymediamanager-double-episode')->blocks;

        self::assertSame([1, 1, '2001-02-01', 99910001], self::numbers($first));
        self::assertSame([1, 2, '2001-02-02', 99910002], self::numbers($second));
        self::assertSame([1, 2], [$second->displaySeason, $second->displayEpisode]);
        self::assertNull($first->edition, 'NONE stands for no edition');
        self::assertSame('A note', $first->userNote);
    }

    /** The Kodi files follow what Kodi's `CAlbum::Save()` and `CArtist::Save()` write. */
    public function testAlbumsAndArtists(): void
    {
        $kodi = self::only(self::read('kodi-album'));
        self::assertSame(['First Light', '2001-02-03', 2001, 'Recorded at night.'], [$kodi->title, $kodi->releaseDate, $kodi->year, $kodi->plot]);
        self::assertEquals(new NfoMusic(['Lanternfish'], ['Dark Ambient'], ['Northlight Records'], 'Album', self::ARTIST_ID, self::GROUP_ID, self::RELEASE_ID), $kodi->music);
        $lidarr = self::only(self::read('lidarr-album'));
        self::assertSame(['Lab & Invented Album', '1967-10-25', 1967], [$lidarr->title, $lidarr->releaseDate, $lidarr->year]);
        self::assertEquals(new NfoMusic(labels: ['Northlight Records'], releaseGroupId: self::GROUP_ID, releaseId: self::RELEASE_ID), $lidarr->music);
        $jellyfin = self::only(self::read('jellyfin-album'));
        self::assertSame(['Deep Sea Sampler', ['Ambient', 'Drone'], ['Dark Ambient', 'Field Recording']], [$jellyfin->title, $jellyfin->genres, $jellyfin->music?->styles]);
        self::assertSame('89ad4ac3-39f7-470e-963a-56509c546377', $jellyfin->music?->artistId);

        foreach (['kodi-artist' => '1998', 'jellyfin-artist' => '1998-04-05', 'lidarr-artist' => null] as $name => $formed) {
            $artist = self::only(self::read($name));
            self::assertSame(['Lanternfish', $formed], [$artist->title, $artist->music?->formed], $name);
            self::assertNotNull($artist->plot, $name);
        }
        $artist = self::only(self::read('jellyfin-artist'))->music;
        self::assertSame(['2010-06-07', null], [$artist?->disbanded, $artist?->artistId]);
        self::assertSame(self::ARTIST_ID, self::only(self::read('lidarr-artist'))->music?->artistId);
    }

    private static function read(string $name): NfoDocument
    {
        return NfoParser::parse((string) file_get_contents(self::DIRECTORY . '/' . $name . '.nfo'));
    }

    private static function only(NfoDocument $document): NfoBlock
    {
        self::assertCount(1, $document->blocks);

        return $document->blocks[0];
    }

    /** @return array{0: int|null, 1: int|null, 2: string|null, 3: int|null} */
    private static function numbers(NfoBlock $block): array
    {
        return [$block->seasonNumber, $block->episodeNumber, $block->releaseDate, $block->ids->tvdb];
    }
}
