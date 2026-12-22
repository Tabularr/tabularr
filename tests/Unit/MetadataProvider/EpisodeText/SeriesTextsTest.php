<?php

declare(strict_types=1);

namespace Tests\Unit\MetadataProvider\EpisodeText;

use App\Connections\Registry\ConnectionTypes;
use App\Connections\Tvdb\TvdbModule;
use App\Kernel\Definitions\ConnectionsDefinitions;
use App\MetadataProvider\EpisodeText\EpisodeText;
use App\MetadataProvider\EpisodeText\LeftOut;
use App\MetadataProvider\EpisodeText\SeasonText;
use App\MetadataProvider\EpisodeText\SeriesFile;
use App\MetadataProvider\EpisodeText\SeriesKey;
use App\MetadataProvider\EpisodeText\SeriesText;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Connections\KeyedTvdbModule;
use Tests\Support\SeriesTextDatabaseTest;

/** What the app hands to another program of a series, and what it keeps to itself. */
final class SeriesTextsTest extends SeriesTextDatabaseTest
{
    public function testAFileFindsItsSeriesByItsFolderAndName(): void
    {
        $file = $this->fileAt('Some Show (2020)/Season 02/Some Show - S02E01.mkv');

        self::assertSame(1, $file?->series->titleId);
        self::assertSame([['season' => 2, 'number' => 1]], $file->episodes);
        self::assertSame(1, $this->fileAt('tv/Some Show (2020)/Season 02/Some Show - S02E01.mkv')?->series->titleId, 'A library folder above the series folder.');
        self::assertSame(1, $this->fileAt('Some Show (2020)\\Season 02\\Some Show - S02E01.mkv')?->series->titleId, 'A server on Windows.');
        self::assertSame(1, $this->fileAt('some show (2020)/season 02/some show - s02e01.MKV')?->series->titleId, 'Another case.');
    }

    /** @return iterable<string, array{string}> */
    public static function pathsOfNoSeries(): iterable
    {
        yield 'a file the library does not hold' => ['Some Show (2020)/Season 02/Some Show - S02E09.mkv'];
        yield 'the name in another folder' => ['Another Show/Season 02/Some Show - S02E01.mkv'];
        yield 'a folder name cut short' => ['how (2020)/Season 02/Some Show - S02E01.mkv'];
        yield 'a name with no folder' => ['Some Show - S02E01.mkv'];
        yield 'a folder alone' => ['Some Show (2020)/Season 02/'];
        yield 'nothing' => [''];
        yield 'a wildcard' => ['Some Show (2020)/Season 02/%.mkv'];
        yield 'a quote' => ["Some Show (2020)/Season 02/' OR 1=1 --.mkv"];
        yield 'a climb' => ['../../Some Show (2020)/Season 02/Some Show - S02E01.mkv'];
    }

    #[DataProvider('pathsOfNoSeries')]
    public function testAnyOtherPathFindsNone(string $path): void
    {
        self::assertNull($this->fileAt($path));
    }

    public function testADeletedFileFindsNone(): void
    {
        $this->exec("UPDATE media_files SET deleted_at = '" . self::NOW . "', deleted_reason = 'missing' WHERE id = " . $this->entryId(1, 2, 1));

        self::assertNull($this->fileAt('Some Show (2020)/Season 02/Some Show - S02E01.mkv'));
    }

    public function testAPathTwoShowsHoldFindsNoneAndOneShowTwiceIsOne(): void
    {
        $this->series(5, '/tv4k/Some Show (2020)', 9999, 2222);
        $this->episode(5, 2, 1, '/tv4k/Some Show (2020)/Season 02/Some Show - S02E01.mkv');
        self::assertSame(1, $this->fileAt('Some Show (2020)/Season 02/Some Show - S02E01.mkv')?->series->titleId, 'The same TMDB id in two libraries.');

        $this->exec('UPDATE media_titles SET tmdb_id = 7777 WHERE id = 5');
        self::assertNull($this->fileAt('Some Show (2020)/Season 02/Some Show - S02E01.mkv'));
        self::assertNotNull($this->fileAt('tv4k/Some Show (2020)/Season 02/Some Show - S02E01.mkv'), 'A longer path says which.');
    }

    public function testASeasonIsAnsweredInTheNumbersOfItsFiles(): void
    {
        $season = $this->season(2);

        self::assertSame([[2, 1, 'TMDB name 4', '2024-01-04', 'TMDB summary 4'], [2, 2, 'TMDB name 5', '2024-01-05', 'TMDB summary 5']], $season);
        self::assertSame([], $this->season(3));
        self::assertSame([1, 2], array_map(static fn(SeasonText $season): int => $season->number, $this->text()->seasons ?? []));
    }

    /** @return iterable<string, array{string}> */
    public static function statesTheAppIsNotSureOf(): iterable
    {
        yield 'review' => ["UPDATE metadataprovider_entry_matches SET state = 'review'"];
        yield 'none' => ["UPDATE metadataprovider_entry_matches SET state = 'none'"];
        yield 'sure and not joined' => ['UPDATE metadataprovider_entry_matches SET joined = 0'];
        yield 'a match found by name' => ["UPDATE metadataprovider_titles SET match_kind = 'search'"];
        yield 'ids that disagree' => ['INSERT INTO media_title_id_conflicts (media_title_id, connection_id) SELECT media_title_id, connection_id FROM metadataprovider_titles'];
        yield 'episodes never fetched' => ['UPDATE metadataprovider_titles SET episodes_fetched_at = NULL'];
        yield 'episodes the provider no longer lists' => ['DELETE FROM metadataprovider_entries'];
    }

    /**
     * A provider none of whose connections is on gives a series nothing, so neither the Media page
     * nor the answer holds TMDB's text while its only connection is off or deleted.
     *
     * @return iterable<string, array{string}>
     */
    public static function connectionsThatGiveNothing(): iterable
    {
        yield 'a connection that is off' => ['UPDATE connections SET enabled = 0'];
        yield 'a connection that was deleted' => ["UPDATE connections SET deleted_at = '" . self::NOW . "'"];
    }

    #[DataProvider('connectionsThatGiveNothing')]
    public function testTmdbGivesNothingWhileNoConnectionOfItIsOn(string $change): void
    {
        $this->exec($change);

        self::assertSame([], $this->season(2));
    }

    #[DataProvider('statesTheAppIsNotSureOf')]
    public function testWhatTheAppIsNotSureOfIsLeftOut(string $change): void
    {
        $this->exec($change);

        self::assertSame([], $this->season(2));
    }

    /**
     * A lower connection of a provider that is off leaves the series to the provider's next
     * connection that is on, which the merge reads too, so the answer is the newer connection's text.
     */
    public function testALowerConnectionOfTheProviderThatIsOffLeavesTheSeriesToTheNextOne(): void
    {
        $this->exec('UPDATE connections SET enabled = 0 WHERE id = ' . self::TMDB);
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (6, 'tmdb-6', 'New TMDB', 'themoviedb')");
        $this->provider(1, 6, 'themoviedb', 'Some Show on the new TMDB', 'New plot', ownKey: 0);
        foreach (range(1, 5) as $n) {
            $this->providerEpisode(1, 6, 'themoviedb', 1, $n, (string) $n, 'New name ' . $n, '2024-01-0' . $n, 'New summary ' . $n);
        }

        self::assertSame(['Some Show on the new TMDB', 'New plot'], [$this->text()?->title, $this->text()?->summary]);
        self::assertSame(['New name 4', '2024-01-04', 'New summary 4'], array_slice($this->season(2)[0], 2));
    }

    /**
     * A title's TMDB row comes from its lowest TMDB connection that is on, which may hold no episodes
     * where a higher TMDB connection holds them, and the merge reads the episodes from the lowest
     * connection that holds them. An episode's directors, writers, and still come from every TMDB
     * connection that holds the episode, the lowest first, so the higher connection gives them.
     */
    public function testAnEpisodesCrewAndStillComeFromEveryConnectionThatHoldsIt(): void
    {
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (6, 'tmdb-6', 'Second TMDB', 'themoviedb')");
        $this->moreConnections[] = $this->connection('tmdb-6', 'Second TMDB', 'themoviedb', 'a-key');
        $this->provider(1, 6, 'themoviedb', 'Some Show on TMDB', 'TMDB plot', ownKey: 0);
        foreach (range(1, 5) as $n) {
            $this->providerEpisode(1, 6, 'themoviedb', 1, $n, (string) $n, 'TMDB name ' . $n, '2024-01-0' . $n, 'TMDB summary ' . $n);
        }
        $this->exec("UPDATE metadataprovider_entries SET still_path = '/still-' || provider_id || '.jpg', directors_json = '[\"Director ' || provider_id || '\"]',
            writers_json = '[\"Writer ' || provider_id || '\"]' WHERE connection_id = 6");
        $crew = function (): array {
            $first = $this->texts()->season($this->key(), 2)->getValue()[0];

            return [$first->title, $first->directors, $first->writers, $first->still];
        };

        self::assertSame(['TMDB name 4', ['Director 4'], ['Writer 4'], 'https://image.tmdb.org/t/p/original/still-4.jpg'], $crew(), 'The lower connection holds the episode with no crew or still.');

        $this->exec("UPDATE metadataprovider_entries SET directors_json = '[\"Lower Director\"]' WHERE connection_id = " . self::TMDB . " AND provider_id = '4'");
        self::assertSame(['TMDB name 4', ['Lower Director'], ['Writer 4'], 'https://image.tmdb.org/t/p/original/still-4.jpg'], $crew(), 'The lower connection comes first where it names any.');

        $this->exec('DELETE FROM metadataprovider_entries WHERE connection_id = ' . self::TMDB);
        $this->exec('UPDATE metadataprovider_titles SET episodes_fetched_at = NULL WHERE connection_id = ' . self::TMDB);
        self::assertSame(['TMDB name 4', ['Director 4'], ['Writer 4'], 'https://image.tmdb.org/t/p/original/still-4.jpg'], $crew(), 'Only the higher connection holds episodes.');

        $this->exec('UPDATE connections SET enabled = 0 WHERE id = 6');
        self::assertSame([], $this->season(2), 'A connection that is off gives nothing.');
    }

    public function testAPersonsAnswerCounts(): void
    {
        $this->exec("UPDATE metadataprovider_entry_matches SET state = 'person'");
        $this->exec("UPDATE metadataprovider_titles SET match_kind = 'user'");
        $this->exec('INSERT INTO media_title_id_conflicts (media_title_id, connection_id) SELECT media_title_id, connection_id FROM metadataprovider_titles');

        self::assertCount(2, $this->season(2));
    }

    public function testOneEpisodeThatIsNotSureLeavesTheRest(): void
    {
        $this->exec("UPDATE metadataprovider_entry_matches SET state = 'review' WHERE media_entry_id = " . $this->entryId(1, 1, 2));

        self::assertSame([1, 3], array_column($this->season(1), 1));
    }

    /**
     * An episode the episode map is not sure of says so in its own words, because the show is matched
     * and only which episode the file is stays open. A show Tabularr is not sure of keeps its words.
     */
    public function testAnEpisodeThatIsNotSureSaysWhichFileItIsNotSureOf(): void
    {
        $this->exec("UPDATE metadataprovider_entry_matches SET state = 'review' WHERE media_entry_id = " . $this->entryId(1, 1, 2));

        $episode = $this->texts()->season($this->key(), 1)->getValue()[1];
        self::assertSame(2, $episode->number);
        self::assertSame(['Tabularr is not sure which episode this file is'], array_values(array_unique(array_map(static fn(LeftOut $one): string => $one->reason->because(), $episode->leftOut))));

        $this->exec("UPDATE metadataprovider_titles SET match_kind = 'search'");
        $leftOut = $this->texts()->season($this->key(), 1)->getValue()[0]->leftOut;
        self::assertNotSame([], $leftOut);
        self::assertSame(['Tabularr is not sure that the metadata provider matched the right show or movie'], array_values(array_unique(array_map(static fn(LeftOut $one): string => $one->reason->because(), $leftOut))));
    }

    public function testAFileWithTwoOfTheProvidersEpisodesTakesTheirNamesTogether(): void
    {
        $this->exec("UPDATE metadataprovider_entry_matches SET provider_ids_json = '[\"4\",\"5\"]' WHERE media_entry_id = " . $this->entryId(1, 2, 1));

        self::assertSame(['TMDB name 4 / TMDB name 5', '2024-01-04', 'TMDB summary 4'], array_slice($this->season(2)[0], 2));
    }

    public function testTheTvdbsTextNeedsTheUsersOwnKeyOnTheConnectionAndOnTheFetch(): void
    {
        $this->exec('DELETE FROM metadataprovider_entry_matches');
        $this->exec("DELETE FROM metadataprovider_titles WHERE connection_id = 3");
        $this->provider(1, self::TVDB, 'thetvdb', 'Some Show on TheTVDB', 'TVDB plot', ownKey: 1);
        $this->providerEpisode(1, self::TVDB, 'thetvdb', 2, 1, 't21', 'TVDB name', '2025-01-01', 'TVDB summary');
        $this->match($this->entryId(1, 2, 1), 'thetvdb', 't21');

        self::assertNull($this->text()?->title, 'The connection has no key, though the fetch had one.');
        self::assertSame(['Title', 'own_key'], [$this->text()?->leftOut[0]->field, $this->text()?->leftOut[0]->reason->value]);
        self::assertSame([], $this->season(2));
        self::assertCount(1, $this->texts()->withoutOwnKey());

        $this->tvdbKey = 'the-users-key';
        self::assertSame('Some Show on TheTVDB', $this->text()?->title);
        self::assertSame('TVDB name', $this->season(2)[0][2]);
        self::assertSame([], $this->texts()->withoutOwnKey());
        self::assertSame(0, $this->texts()->seriesFetchedBeforeTheKey()->getValue());

        $this->exec('UPDATE metadataprovider_titles SET own_key = 0, episodes_own_key = 0');
        self::assertNull($this->text()?->title, 'The connection has a key, and the project key fetched the row.');
        self::assertSame([], $this->season(2));
        self::assertSame(1, $this->texts()->seriesFetchedBeforeTheKey()->getValue());

        $this->exec('UPDATE metadataprovider_titles SET own_key = 1, episodes_own_key = NULL');
        self::assertSame([], $this->season(2), 'Episodes fetched before that was recorded.');
    }

    /** A package carries the project key, so there the connection is usable with no key of its own. */
    public function testTheProjectKeyOfAPackageIsNotTheUsersOwn(): void
    {
        $this->exec('DELETE FROM metadataprovider_entry_matches');
        $this->exec('DELETE FROM metadataprovider_titles WHERE connection_id = 3');
        $this->provider(1, self::TVDB, 'thetvdb', 'Some Show on TheTVDB', 'TVDB plot', ownKey: 1);
        ConnectionTypes::install([...array_diff(ConnectionsDefinitions::MODULES, [TvdbModule::class]), KeyedTvdbModule::class]);
        try {
            self::assertTrue($this->connection('tvdb-4', 'TheTVDB', 'thetvdb', '')->isUsable());
            self::assertNull($this->text()?->title);
            self::assertCount(1, $this->texts()->withoutOwnKey());
            $this->tvdbKey = 'the-users-key';
            self::assertSame('Some Show on TheTVDB', $this->text()?->title);
        } finally {
            ConnectionTypes::install(ConnectionsDefinitions::MODULES);
        }
    }

    public function testEachFieldTakesTheFirstSourceInRankThatHasOne(): void
    {
        $this->tvdbKey = 'the-users-key';
        $this->provider(1, self::TVDB, 'thetvdb', 'Some Show on TheTVDB', '', ownKey: 1);
        $this->providerEpisode(1, self::TVDB, 'thetvdb', 2, 1, 't21', 'TVDB name', '2025-01-01', '');
        $this->match($this->entryId(1, 2, 1), 'thetvdb', 't21');

        self::assertSame('Some Show on TheTVDB', $this->text()?->title, 'TheTVDB is ahead of TMDB in the shipped order.');
        self::assertSame('TMDB plot', $this->text()->summary);
        self::assertSame(['TVDB name', '2025-01-01', 'TMDB summary 4'], array_slice($this->season(2)[0], 2));

        $this->exec("INSERT INTO media_title_metadata_choices (media_title_id, first_source, chosen_at) VALUES (1, 'themoviedb', '" . self::NOW . "')");
        self::assertSame('Some Show on TMDB', $this->text()?->title, 'The first source a person chose for the title.');
        self::assertSame(['TMDB name 4', '2024-01-04', 'TMDB summary 4'], array_slice($this->season(2)[0], 2));
    }

    /**
     * A season's name, its plot, a show's tagline, its original title, and an episode's crew follow the
     * same rank as the title, and a name that says no more than the number gives way to the next one.
     */
    public function testTheNewFieldsTakeTheFirstSourceInRankThatHasOne(): void
    {
        $this->tvdbKey = 'the-users-key';
        $this->provider(1, self::TVDB, 'thetvdb', 'Some Show on TheTVDB', 'TVDB plot', ownKey: 1);
        $this->providerEpisode(1, self::TVDB, 'thetvdb', 2, 1, 't21', 'TVDB name', '2025-01-01', '');
        $this->match($this->entryId(1, 2, 1), 'thetvdb', 't21');
        $this->exec("UPDATE metadataprovider_titles SET tagline = 'TMDB tagline', original_title = 'TMDB original' WHERE service = 'themoviedb'");
        $this->exec("UPDATE metadataprovider_titles SET original_title = 'TVDB original' WHERE service = 'thetvdb'");
        $this->providerSeason(1, self::TVDB, 'thetvdb', 2, 'Season 2', 'TVDB season plot');
        $this->providerSeason(1, self::TMDB, 'themoviedb', 1, 'The Beginning', 'TMDB season plot');
        $this->providerSeason(1, self::TMDB, 'themoviedb', 2, 'The Middle', 'TMDB second plot');
        $this->exec("UPDATE metadataprovider_entries SET directors_json = '[\"TMDB Director\"]', writers_json = '[\"TMDB Writer\"]' WHERE service = 'themoviedb' AND provider_id = '4'");
        $this->exec("UPDATE metadataprovider_entries SET writers_json = '[\"TVDB Writer\"]' WHERE provider_id = 't21'");

        $text = $this->text();
        self::assertSame(['TMDB tagline', 'TVDB original'], [$text?->tagline, $text?->originalTitle], 'TheTVDB is ahead in the shipped order and has no tagline.');
        self::assertSame([null, 'TVDB season plot'], [$text?->season(2)->name, $text?->season(2)->summary], "Tabularr shows TheTVDB's Season 2, which says nothing more than the number, so no name goes, and its plot comes first.");
        self::assertSame(['The Beginning', 'TMDB season plot'], [$text?->season(1)->name, $text?->season(1)->summary]);
        $episode = $this->texts()->season($this->key(), 2)->getValue()[0];
        self::assertSame([['TMDB Director'], ['TVDB Writer']], [$episode->directors, $episode->writers], 'Each role takes the first source that names anyone.');
    }

    /**
     * A show's countries, its collection, its runtime, and its credits are handed on as Tabularr shows them,
     * under the same rule as its other fields. Only the roles Plex lists are handed on.
     */
    public function testCountriesCollectionRuntimeAndCreditsAreHandedOnAsTabularrShowsThem(): void
    {
        $this->exec("UPDATE metadataprovider_titles SET origin_countries_json = '[\"US\",\"GB\"]', collection = 'The Collection', duration = 1500 WHERE service = 'themoviedb'");
        $this->credit(1, 'An Actor', 'actor', 'A Character', self::TMDB, 0);
        $this->credit(1, 'Another Actor', 'actor', null, self::TMDB, 1);
        $this->credit(1, 'A Director', 'director', null, self::TMDB, 0);
        $this->credit(1, 'A Writer', 'writer', null, self::TMDB, 0);
        $this->credit(1, 'A Producer', 'producer', null, self::TMDB, 0);
        $this->credit(1, 'A Composer', 'composer', null, self::TMDB, 0);

        $text = $this->text();
        self::assertNotNull($text);
        self::assertSame([['US', 'GB'], 'The Collection', 1500], [$text->countries, $text->collection, $text->duration]);
        self::assertSame([
            ['name' => 'An Actor', 'role' => 'actor', 'character' => 'A Character'],
            ['name' => 'Another Actor', 'role' => 'actor', 'character' => null],
            ['name' => 'A Director', 'role' => 'director', 'character' => null],
            ['name' => 'A Producer', 'role' => 'producer', 'character' => null],
            ['name' => 'A Writer', 'role' => 'writer', 'character' => null],
        ], $text->credits);
        self::assertSame([], $text->leftOut);
    }

    /**
     * A credit of a provider connection that is off is not handed on, as Tabularr does not show it, until
     * the connection is on again. A title shows one connection's cast, the lowest connection of a provider,
     * so with both on the first TMDB connection's cast is handed on and the second's is not.
     */
    public function testACreditOfAConnectionThatIsOffIsNotHandedOn(): void
    {
        $this->exec("INSERT INTO connections (id, config_key, name, type, enabled) VALUES (9, 'tmdb-9', 'Off TMDB', 'themoviedb', 0)");
        $this->credit(1, 'An Actor', 'actor', null, self::TMDB, 0);
        $this->credit(1, 'An Off Actor', 'actor', null, 9, 1);

        self::assertSame([['name' => 'An Actor', 'role' => 'actor', 'character' => null]], $this->text()?->credits);

        $this->exec('UPDATE connections SET enabled = 1 WHERE id = 9');

        self::assertSame(['An Actor'], array_column($this->text()->credits ?? [], 'name'), 'Both connections are on, and the lower one gives the cast.');
    }

    /** Credits of a match Tabularr is not sure of, and TheTVDB's without the person's own key, are left out and named. */
    public function testCreditsFollowTheRuleOfTheirSource(): void
    {
        $this->credit(1, 'An Actor', 'actor', null, self::TMDB, 0);
        $this->exec("UPDATE metadataprovider_titles SET match_kind = 'search'");
        $text = $this->text();
        self::assertNotNull($text);
        self::assertSame([], $text->credits);
        self::assertContains(['Actors', 'not_sure'], array_map(static fn(LeftOut $one): array => [$one->field, $one->reason->value], $text->leftOut));

        $this->exec("UPDATE metadataprovider_titles SET match_kind = 'source_id'");
        $this->exec('DELETE FROM media_title_people');
        $this->provider(1, self::TVDB, 'thetvdb', 'Some Show on TheTVDB', 'TVDB plot', ownKey: 1);
        $this->credit(1, 'A TVDB Actor', 'actor', null, self::TVDB, 0);
        $text = $this->text();
        self::assertNotNull($text);
        self::assertSame([], $text->credits, 'The connection holds no key of its own.');
        self::assertContains(['Actors', 'own_key'], array_map(static fn(LeftOut $one): array => [$one->field, $one->reason->value], $text->leftOut));
        $this->tvdbKey = 'the-users-key';
        self::assertSame([['name' => 'A TVDB Actor', 'role' => 'actor', 'character' => null]], $this->text()?->credits);
    }

    /** Without a key of the person's own, TheTVDB gives no season name, plot, tagline, original title, or crew. */
    public function testTheNewFieldsOfTheTvdbNeedTheUsersOwnKey(): void
    {
        $this->exec("DELETE FROM metadataprovider_titles WHERE service = 'themoviedb'");
        $this->provider(1, self::TVDB, 'thetvdb', 'Some Show on TheTVDB', 'TVDB plot', ownKey: 1);
        $this->exec("UPDATE metadataprovider_titles SET tagline = 'TVDB tagline', original_title = 'TVDB original'");
        $this->providerEpisode(1, self::TVDB, 'thetvdb', 2, 1, 't21', 'TVDB name', '2025-01-01', '');
        $this->exec("UPDATE metadataprovider_entries SET directors_json = '[\"TVDB Director\"]' WHERE provider_id = 't21'");
        $this->match($this->entryId(1, 2, 1), 'thetvdb', 't21');
        $this->providerSeason(1, self::TVDB, 'thetvdb', 2, 'The Middle', 'TVDB season plot');
        self::assertNull($this->text()?->title, 'The connection holds no key of its own.');
        self::assertSame([null, null], [$this->text()?->tagline, $this->text()?->season(2)->name]);

        $this->tvdbKey = 'the-users-key';
        self::assertSame(['TVDB tagline', 'TVDB original', 'The Middle'], [$this->text()?->tagline, $this->text()?->originalTitle, $this->text()?->season(2)->name]);
        self::assertSame(['TVDB Director'], $this->texts()->season($this->key(), 2)->getValue()[0]->directors);

        $this->exec('UPDATE metadataprovider_titles SET own_key = 0, episodes_own_key = 0');
        self::assertSame([null, null], [$this->text()?->title, $this->text()?->tagline], 'The project key fetched the row.');

        $this->exec('UPDATE metadataprovider_titles SET own_key = 1, episodes_own_key = 0');
        self::assertSame(['TVDB tagline', null, null], [$this->text()?->tagline, $this->text()?->season(2)->name, $this->text()?->season(2)->summary], 'The seasons came with episodes the project key fetched.');
        self::assertSame([], $this->season(2));
    }

    /**
     * An episode's still is TMDB's, at the public address of TMDB's image host, even where TheTVDB
     * ranks first and has one, because only TMDB's stills are handed to another program.
     */
    public function testAnEpisodesStillIsTmdbsAlone(): void
    {
        $this->tvdbKey = 'the-users-key';
        $this->provider(1, self::TVDB, 'thetvdb', 'Some Show on TheTVDB', 'TVDB plot', ownKey: 1);
        $this->providerEpisode(1, self::TVDB, 'thetvdb', 2, 1, 't21', 'TVDB name', '2025-01-01', '');
        $this->providerEpisode(1, self::TVDB, 'thetvdb', 2, 2, 't22', 'TVDB other', '2025-01-02', '');
        $this->match($this->entryId(1, 2, 1), 'thetvdb', 't21');
        $this->match($this->entryId(1, 2, 2), 'thetvdb', 't22');
        $this->exec("UPDATE metadataprovider_entries SET still_path = '/tvdb-still.jpg' WHERE service = 'thetvdb'");
        $this->exec("UPDATE metadataprovider_entries SET still_path = '/tmdb-still-4.jpg' WHERE service = 'themoviedb' AND provider_id = '4'");

        [$first, $second] = $this->texts()->season($this->key(), 2)->getValue();
        self::assertSame(['TVDB name', 'https://image.tmdb.org/t/p/original/tmdb-still-4.jpg'], [$first->title, $first->still], 'TheTVDB gives the name and TMDB the still.');
        self::assertNull($second->still, "TheTVDB's still is never handed on.");

        $this->exec("UPDATE metadataprovider_entries SET still_path = 'not/a/path' WHERE provider_id = '4'");
        self::assertNull($this->texts()->season($this->key(), 2)->getValue()[0]->still, 'A stored path that is no plain image path gives no address.');
    }

    /**
     * Several seasons are read at once, as the answer of every episode of a series reads them, and
     * each episode keeps its own season's crew and still, though another season has its number.
     */
    public function testSeveralSeasonsAreReadAtOnceEachWithItsOwnCrew(): void
    {
        $this->exec("UPDATE metadataprovider_entries SET still_path = '/still-' || provider_id || '.jpg', directors_json = '[\"Director ' || provider_id || '\"]' WHERE service = 'themoviedb'");

        $seasons = $this->texts()->seasons($this->key(), [1, 2, 3])->getValue();

        self::assertSame([1, 2, 3], array_keys($seasons));
        self::assertEquals($this->texts()->season($this->key(), 1)->getValue(), $seasons[1]);
        self::assertEquals($this->texts()->season($this->key(), 2)->getValue(), $seasons[2]);
        self::assertSame([], $seasons[3], 'A season Tabularr has no episode of.');
        self::assertSame([['Director 1'], 'https://image.tmdb.org/t/p/original/still-1.jpg'], [$seasons[1][0]->directors, $seasons[1][0]->still]);
        self::assertSame([['Director 4'], 'https://image.tmdb.org/t/p/original/still-4.jpg'], [$seasons[2][0]->directors, $seasons[2][0]->still]);
        self::assertSame([], $this->texts()->seasons($this->key(), [])->getValue());
    }

    public function testANameThatIsANumberAloneGivesWayToOneThatIsNot(): void
    {
        $this->tvdbKey = 'a-key-of-my-own';
        $this->provider(1, self::TVDB, 'thetvdb', 'Some Show on TheTVDB', 'TVDB plot', ownKey: 1);
        $this->match($this->entryId(1, 2, 1), 'thetvdb', '44');
        $this->match($this->entryId(1, 2, 2), 'thetvdb', '45');
        $this->providerEpisode(1, self::TVDB, 'thetvdb', 1, 4, '44', 'Episode 4', '2024-02-04', 'TVDB summary');
        $this->providerEpisode(1, self::TVDB, 'thetvdb', 1, 5, '45', 'TBA', '2024-02-05', 'TVDB summary');
        $this->exec("UPDATE metadataprovider_entries SET name = 'Episode 5' WHERE service = 'themoviedb' AND provider_id = '5'");

        self::assertSame(
            [[2, 1, 'TMDB name 4', '2024-02-04', 'TVDB summary'], [2, 2, 'TBA', '2024-02-05', 'TVDB summary']],
            $this->season(2),
            'With no name anywhere, the first source in rank is as good as any.',
        );

        $this->exec("UPDATE metadataprovider_entries SET name = '★★★' WHERE service = 'thetvdb' AND provider_id = '44'");
        self::assertSame('★★★', $this->season(2)[0][2]);
    }

    /**
     * A media manager's text is what Tabularr shows where it wins, so it is handed on. A value no
     * source holds any longer is not, because nobody can tell where it came from.
     */
    public function testAMediaManagersTextIsHandedOnAndAValueOfNoSourceIsNot(): void
    {
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'sonarr-1', 'Sonarr', 'sonarr'), (2, 'plex-2', 'Plex', 'plex')");
        $this->exec("INSERT INTO mediamanager_entries (media_entry_id, connection_id, service, title, release_date, created_at, updated_at)
            VALUES (" . $this->entryId(1, 2, 1) . ", 1, 'sonarr', 'Sonarr name', '2020-01-01', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("UPDATE media_entries SET name = 'Merged name'");
        $this->exec('DELETE FROM metadataprovider_titles');

        self::assertNull($this->text()?->title, "The title's name no source holds.");
        self::assertSame([[2, 1, 'Sonarr name', '2020-01-01', null]], $this->season(2));
        $leftOut = $this->texts()->season($this->key(), 2)->getValue()[1]->leftOut;
        self::assertSame([['Episode Name', 'no_source']], array_map(static fn(LeftOut $one): array => [$one->field, $one->reason->value], $leftOut));
    }

    public function testALongSummaryIsCut(): void
    {
        $this->exec("UPDATE shared_strings SET value = '" . str_repeat('ä', 5000) . "'");

        self::assertSame(2000, mb_strlen((string) $this->text()?->summary));
    }

    private function fileAt(string $path): ?SeriesFile
    {
        $found = $this->texts()->seriesOfFile($path);
        self::assertTrue($found->isSuccess(), $found->getMessage());

        return $found->getValue();
    }

    /** A credit of the title, from the provider connection `$connectionId`. */
    private function credit(int $titleId, string $name, string $role, ?string $character, int $connectionId, int $order): void
    {
        $now = self::NOW;
        $this->exec("INSERT INTO people (name, created_at, updated_at) VALUES ('{$name}', '{$now}', '{$now}')");
        $this->exec("INSERT INTO media_title_people (media_title_id, person_id, role_kind, character_name, sort_order, provider_connection_id, created_at, updated_at)
            VALUES ({$titleId}, (SELECT MAX(id) FROM people), '{$role}', " . ($character === null ? 'NULL' : "'{$character}'") . ", {$order}, {$connectionId}, '{$now}', '{$now}')");
    }

    private function text(): ?SeriesText
    {
        $text = $this->texts()->text($this->key());
        self::assertTrue($text->isSuccess(), $text->getMessage());

        return $text->getValue();
    }

    /** @return list<array{int, int, ?string, ?string, ?string}> */
    private function season(int $season): array
    {
        $read = $this->texts()->season($this->key(), $season);
        self::assertTrue($read->isSuccess(), $read->getMessage());

        $answered = array_values(array_filter($read->getValue(), static fn(EpisodeText $text): bool => $text->hasText()));

        return array_map(static fn(EpisodeText $text): array => [$text->season, $text->number, $text->title, $text->date, $text->summary], $answered);
    }

    private function key(): SeriesKey
    {
        $key = $this->texts()->series(1);
        self::assertTrue($key->isSuccess(), $key->getMessage());
        self::assertInstanceOf(SeriesKey::class, $key->getValue());

        return $key->getValue();
    }
}
