<?php

declare(strict_types=1);

namespace Tests\Unit\MetadataProvider\EpisodeMap;

use App\Config\AppSettingsRepository;
use App\Core\Database\Migration\Steps\V355FileLineages;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Library\Files\ReleaseSampleRule;
use App\Library\Merge\MetadataMergeService;
use App\Library\Merge\MetadataSourcePrecedence;
use App\MetadataProvider\EpisodeMap\EpisodeMapBuilder;
use App\MetadataProvider\EpisodeMap\EpisodeMapRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Database\EpisodeMapRows;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * The episode map against the real schema: what a merge stores, what a second one writes, the
 * counts on the provider's row, and a person's answer.
 *
 * The series has six files in two seasons of three, as its media manager names them. The provider
 * lists one season of six, with other numbers for the second half.
 */
final class EpisodeMapBuilderTest extends LibraryMutationDatabaseTest
{
    private const string NOW = '2026-11-23 12:00:00';

    private const array NAMES = ['', 'The Amber Gate', 'Salt and Copper', 'A Quiet Harbor', 'The Winter Orchard', 'Paper Lanterns', 'Landfall'];

    /** The key of the map of the series in {@see setUp()} with TMDB's one season, which holds no copy. */
    private const string PLAIN_KEY = '6521fc40b5af8983967afc5ca69426fb';

    protected function setUp(): void
    {
        parent::setUp();
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'sonarr-1', 'Sonarr', 'sonarr'), (3, 'tmdb-3', 'TMDB', 'themoviedb'), (4, 'tvdb-4', 'TheTVDB', 'thetvdb')");
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (1, 'Some Show', '/tv/Some Show', 'series', '" . self::NOW . "', '" . self::NOW . "')");
        foreach ([1, 2] as $season) {
            $this->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (1{$season}, 1, {$season}, '" . self::NOW . "', '" . self::NOW . "')");
        }
        foreach (range(1, 6) as $n) {
            [$season, $number] = $n <= 3 ? [1, $n] : [2, $n - 3];
            $id = 100 * $season + $number;
            $this->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES ({$id}, 1{$season}, 1, {$number}, '" . self::NOW . "', '" . self::NOW . "')");
            $this->exec("INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at) VALUES ({$id}, 1, 'media', '" . self::NOW . "', '" . self::NOW . "')");
            $this->exec("INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES ({$id}, {$id}, 1, 1, '" . self::NOW . "')");
            $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
                VALUES ({$id}, {$id}, '/tv/Some Show/S0{$season}E0{$number}.mkv', 'S0{$season}E0{$number}.mkv', 'mkv', 1, 1, '" . self::NOW . "')");
            $this->exec("INSERT INTO mediamanager_entries (media_entry_id, connection_id, service, title, release_date, created_at, updated_at)
                VALUES ({$id}, 1, 'sonarr', '" . self::NAMES[$n] . "', '2024-01-0{$n}', '" . self::NOW . "', '" . self::NOW . "')");
        }
    }

    public function testAMergeBuildsTheMapAndGivesTheProvidersTextToTheEpisodeItBelongsTo(): void
    {
        $this->provider(3, 'themoviedb', $this->oneSeason());
        $this->merge();

        $rows = $this->stored('themoviedb');
        self::assertSame(['sure', '4', 1], [$rows[201]['state'], $rows[201]['provider_id'], $rows[201]['joined']]);
        self::assertSame(['Name', 'Date', 'Place'], json_decode(Cast::toString($rows[201]['proofs_json']), true));
        self::assertSame(1804.0, $this->rows('SELECT duration FROM media_entries WHERE id = 201')[0]['duration'], 'The provider numbers it S01E04.');
        self::assertSame([3, 3, 0, 0], $this->counts(3));
        self::assertSame([['episodes_at_special' => 0]], $this->rows('SELECT episodes_at_special FROM ' . EpisodeMapRows::FROM . ' WHERE connection_id = 3'), 'No file at another number is a special.');
        self::assertSame([1 => 'Book 1', 2 => null], $this->volumeNames(), 'Season 2 of the files is not a season of the provider.');
    }

    public function testASecondMergeWritesNothingAndAChangedNameRebuildsTheTitle(): void
    {
        $this->provider(3, 'themoviedb', $this->oneSeason());
        $this->merge();
        $this->exec("UPDATE metadataprovider_entry_matches SET updated_at = '2000-01-01 00:00:00'");
        self::assertSame(0, $this->rebuild());

        $this->exec("UPDATE mediamanager_entries SET title = 'Another Name', release_date = '2025-06-01' WHERE media_entry_id = 203");
        self::assertGreaterThan(0, $this->rebuild());
        self::assertSame('none', $this->stored('themoviedb')[203]['state']);
        self::assertSame('2000-01-01 00:00:00', $this->stored('themoviedb')[101]['updated_at'], 'A match that stays is not written.');
    }

    public function testAMapAnotherMergeWroteMeanwhileIsComparedAgain(): void
    {
        $this->provider(3, 'themoviedb', $this->oneSeason());
        $repository = new class ($this->main, $this->logger, $this->factory) extends EpisodeMapRepository {
            public ?\Closure $meanwhile = null;

            public function save(array $writes): Result
            {
                $meanwhile = $this->meanwhile;
                $this->meanwhile = null;
                $meanwhile?->__invoke();

                return parent::save($writes);
            }
        };
        $this->merge();
        $this->exec("UPDATE mediamanager_entries SET title = 'Another Name', release_date = '2025-06-01' WHERE media_entry_id = 203");
        // A merge with older inputs writes the file's old match and a key of its own.
        $repository->meanwhile = function (): void {
            $this->exec(EpisodeMapRows::set(['episode_map_key' => 'older']));
            $this->exec("UPDATE metadataprovider_entry_matches SET state = 'review' WHERE media_entry_id = 201");
        };

        $rebuilt = (new EpisodeMapBuilder($repository))->rebuild([1]);

        self::assertTrue($rebuilt->isSuccess(), $rebuilt->getMessage());
        self::assertSame(['none', 'sure'], [$this->stored('themoviedb')[203]['state'], $this->stored('themoviedb')[201]['state']]);
        self::assertNotSame('older', $this->rows('SELECT episode_map_key FROM ' . EpisodeMapRows::FROM)[0]['episode_map_key']);
        self::assertSame(0, $this->rebuild(), 'The key says what the rows hold.');
    }

    public function testTheSeriesNameOnItsManagerWithANumberIsNoName(): void
    {
        $this->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, title, created_at, updated_at) VALUES (1, 1, 'sonarr', 'Lighthouse', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("UPDATE mediamanager_entries SET title = 'Lighthouse 3', release_date = NULL WHERE media_entry_id = 203");
        $this->provider(3, 'themoviedb', $this->oneSeason());
        $this->exec("UPDATE metadataprovider_entries SET name = 'Lighthouse 3', air_date = '2031-01-01' WHERE provider_id = '6'");

        $this->rebuild();

        self::assertStringNotContainsString('Name', Cast::toString($this->stored('themoviedb')[203]['proofs_json']));
    }

    public function testTheCountsFollowAnOrderThatHoldsTheFilesAtTheirNumbers(): void
    {
        $this->provider(3, 'themoviedb', array_map(static fn(int $n): array => [$n <= 3 ? 1 : 2, $n <= 3 ? $n : $n - 3, $n], range(1, 6)));
        $this->merge();

        self::assertSame([6, 0, 0, 1], $this->counts(3));
        self::assertSame([1 => 'Book 1', 2 => 'Book 2'], $this->volumeNames());
    }

    /** A file nothing but its number in another order supports is for a person, under no other count. */
    public function testAFileToReviewIsCountedApart(): void
    {
        $this->provider(3, 'themoviedb', $this->oneSeason());
        $this->exec('DELETE FROM mediamanager_entries WHERE media_entry_id = 202');
        $this->exec("UPDATE metadataprovider_entries SET air_date = '2030-01-01' WHERE provider_id = '6'");
        $this->merge();

        $review = $this->rows("SELECT media_entry_id FROM metadataprovider_entry_matches WHERE state = 'review' AND joined = 0");
        self::assertNotSame([], $review);
        self::assertSame(count($review), RowCast::int($this->rows('SELECT episodes_to_review FROM ' . EpisodeMapRows::FROM)[0]['episodes_to_review']));
        self::assertSame(6 - count($review), array_sum(array_slice($this->counts(3), 0, 3)));
        self::assertSame(0, $this->counts(3)[3], 'A file to review does not fit.');
    }

    /** An update adds the count empty, so the next merge counts a series whose inputs are the same. */
    public function testASeriesAnUpdateLeftUncountedIsCountedAgain(): void
    {
        $this->provider(3, 'themoviedb', $this->oneSeason());
        $this->merge();
        $this->exec(EpisodeMapRows::set(['episodes_to_review' => null]));

        $this->rebuild();

        self::assertSame([['episodes_to_review' => 0]], $this->rows('SELECT episodes_to_review FROM ' . EpisodeMapRows::FROM));
    }

    public function testAPersonsAnswerSurvivesARebuildAndJoins(): void
    {
        $this->provider(3, 'themoviedb', $this->oneSeason());
        $this->merge();
        $this->exec("UPDATE metadataprovider_entry_matches SET state = 'person', provider_id = '6', proofs_json = NULL, joined = 1 WHERE media_entry_id = 201 AND service = 'themoviedb'");
        $this->exec("UPDATE mediamanager_entries SET title = 'Renamed' WHERE media_entry_id = 101");

        self::assertGreaterThan(0, $this->rebuild());

        $rows = $this->stored('themoviedb');
        self::assertSame(['person', '6'], [$rows[201]['state'], $rows[201]['provider_id']]);
        self::assertNotSame('6', $rows[203]['provider_id'], 'Its episode is taken.');
        $this->merge();
        self::assertSame(1806.0, $this->rows('SELECT duration FROM media_entries WHERE id = 201')[0]['duration']);
    }

    public function testEachProviderHasAMapOfItsOwn(): void
    {
        $this->provider(3, 'themoviedb', $this->oneSeason());
        $this->provider(4, 'thetvdb', array_map(static fn(int $n): array => [$n <= 3 ? 1 : 2, $n <= 3 ? $n : $n - 3, $n], range(1, 6)));
        $this->merge();

        self::assertSame(1, $this->stored('thetvdb')[201]['joined']);
        self::assertSame([6, 0, 0, 1], $this->counts(4));
        self::assertSame([3, 3, 0, 0], $this->counts(3));
    }

    public function testAProviderWhoseEpisodesWentLeavesOnlyThePersonsAnswers(): void
    {
        $this->provider(3, 'themoviedb', $this->oneSeason());
        $this->merge();
        $this->exec("UPDATE metadataprovider_entry_matches SET state = 'person' WHERE media_entry_id = 201");
        $this->exec('DELETE FROM metadataprovider_entries');
        $this->exec('UPDATE metadataprovider_titles SET episodes_fetched_at = NULL');

        $this->rebuild();

        self::assertSame([201], array_keys($this->stored('themoviedb')));
    }

    public function testAFileThatHoldsTwoOfTheProvidersEpisodesTakesBothNames(): void
    {
        $this->exec("UPDATE mediamanager_entries SET title = 'The Amber Gate / Salt and Copper' WHERE media_entry_id = 101");
        $this->exec("DELETE FROM mediamanager_entries WHERE media_entry_id = 102");
        $this->provider(3, 'themoviedb', [[1, 1, 1], [1, 2, 2], [1, 3, 3]]);
        $this->exec("UPDATE metadataprovider_entries SET air_date = '2024-01-01' WHERE provider_id IN ('1', '2')");
        $this->merge();

        $row = $this->stored('themoviedb')[101];
        self::assertSame(['1', '["1","2"]'], [$row['provider_id'], $row['provider_ids_json']]);
        self::assertSame(3603.0, $this->rows('SELECT duration FROM media_entries WHERE id = 101')[0]['duration'], 'The two lengths together.');
    }

    public function testAListWrittenAgainCountsTheFilesAgain(): void
    {
        $this->provider(3, 'themoviedb', $this->oneSeason());
        $this->merge();
        $this->exec(EpisodeMapRows::set(['episodes_fit' => null, 'episode_map_key' => null]));
        $this->exec('UPDATE metadataprovider_volumes SET joined = 0');

        $this->rebuild();

        self::assertSame([3, 3, 0, 0], $this->counts(3));
        self::assertSame([['season_number' => 1, 'joined' => 1]], $this->rows('SELECT season_number, joined FROM metadataprovider_volumes'));
    }

    /** A server's id supports a name that has no date, and an item that matched another work gives none. */
    public function testAMediaServersEpisodeIdIsAProofInTheProvidersOwnScheme(): void
    {
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (2, 'plex-2', 'Plex', 'plex')");
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, created_at, updated_at) VALUES (1, 2, 'plex', '7', '70', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO mediaserver_entries (media_entry_id, connection_id, service, remote_library_id, remote_id, tmdb_id, tvdb_id, created_at, updated_at) VALUES (203, 2, 'plex', '7', '80', 6, 999, '" . self::NOW . "', '" . self::NOW . "')");
        $this->provider(3, 'themoviedb', $this->oneSeason());
        $this->exec('UPDATE metadataprovider_titles SET tmdb_id = 10');
        $this->exec("DELETE FROM mediamanager_entries WHERE media_entry_id = 202");
        $this->exec("UPDATE metadataprovider_entries SET air_date = '2030-01-01' WHERE provider_id = '6'");

        $this->rebuild();
        self::assertSame(['sure', '6', '["Server ID","Name"]'], array_values(array_intersect_key($this->stored('themoviedb')[203], ['state' => 1, 'provider_id' => 1, 'proofs_json' => 1])));

        $this->exec('UPDATE mediaserver_titles SET matched_another_work = 1');
        $this->rebuild();
        self::assertSame(['review', '6', '["Name"]'], array_values(array_intersect_key($this->stored('themoviedb')[203], ['state' => 1, 'provider_id' => 1, 'proofs_json' => 1])));
    }

    /**
     * TheTVDB marks a series whose own order it does not trust, as one a streaming service shows in
     * another order to each viewer. The mark says its episode numbers prove nothing, and says nothing
     * against a name or a date, so a match the file's episode title and air date prove stays sure.
     */
    public function testARandomizedAiredOrderOnTheTvdbKeepsTheMatchesANameAndADateProve(): void
    {
        $this->provider(4, 'thetvdb', $this->numbered());
        $this->exec('UPDATE metadataprovider_titles SET order_randomized = 1');
        $this->merge();

        $rows = $this->stored('thetvdb');
        self::assertSame(array_fill_keys([101, 102, 103, 201, 202, 203], 'sure'), array_map(static fn(array $row): mixed => $row['state'], $rows));
        self::assertSame(['Name', 'Date', 'Place', 'Number'], json_decode(Cast::toString($rows[201]['proofs_json']), true));
        self::assertSame(
            [['episode_order' => 'aired', 'episodes_at_number' => 6, 'episodes_to_review' => 0, 'episodes_fit' => 1]],
            $this->rows('SELECT episode_order, episodes_at_number, episodes_to_review, episodes_fit FROM ' . EpisodeMapRows::FROM),
            'The order fits every file.',
        );
    }

    /**
     * A match on a randomized aired order of TheTVDB that only the file's episode number proves is
     * for a person to judge, while the same match without the mark is sure. The order stays the one
     * the chain resolved, and a match at its own number still gives its text.
     */
    public function testARandomizedAiredOrderOnTheTvdbSendsTheMatchesOnlyANumberProvesToReview(): void
    {
        $this->exec('DELETE FROM mediamanager_entries');
        $this->provider(4, 'thetvdb', $this->numbered());
        $this->merge();
        $rows = $this->stored('thetvdb');
        self::assertSame(array_fill_keys([101, 102, 103, 201, 202, 203], 'sure'), array_map(static fn(array $row): mixed => $row['state'], $rows), 'Without the mark the numbers make the matches sure.');
        self::assertSame(['Number'], json_decode(Cast::toString($rows[201]['proofs_json']), true), 'Nothing but the number proves it.');

        $this->exec('UPDATE metadataprovider_titles SET order_randomized = 1');
        self::assertGreaterThan(0, $this->rebuild(), 'The mark rebuilds the map.');

        $rows = $this->stored('thetvdb');
        self::assertSame(array_fill_keys([101, 102, 103, 201, 202, 203], 'review'), array_map(static fn(array $row): mixed => $row['state'], $rows));
        self::assertSame(array_fill_keys([101, 102, 103, 201, 202, 203], 1), array_map(static fn(array $row): mixed => $row['joined'], $rows), 'A match at its own number still gives its text.');
        self::assertSame(
            [['episode_order' => 'aired', 'episodes_to_review' => 6, 'episodes_fit' => 0]],
            $this->rows('SELECT episode_order, episodes_to_review, episodes_fit FROM ' . EpisodeMapRows::FROM),
            'The order is not changed because of it.',
        );
        self::assertSame(0, $this->rebuild(), 'The key holds the mark, so a second rebuild writes nothing.');

        $this->exec('UPDATE metadataprovider_titles SET order_randomized = 0');
        self::assertGreaterThan(0, $this->rebuild(), 'A mark that goes rebuilds the map.');
        self::assertSame('sure', $this->stored('thetvdb')[201]['state']);
    }

    /**
     * The mark is in the map's key only where it is set, so a series without it keeps the key it
     * has and is not matched again, and a series with it gets a key of its own.
     */
    public function testTheMarkChangesOnlyTheKeyOfASeriesThatHasIt(): void
    {
        $this->provider(4, 'thetvdb', $this->numbered());
        $this->merge();
        $plain = $this->rows('SELECT episode_map_key FROM ' . EpisodeMapRows::FROM)[0]['episode_map_key'];

        $this->exec('UPDATE metadataprovider_titles SET order_randomized = 0');
        self::assertSame(0, $this->rebuild(), 'A mark of false is no mark.');
        self::assertSame($plain, $this->rows('SELECT episode_map_key FROM ' . EpisodeMapRows::FROM)[0]['episode_map_key']);

        $this->exec('UPDATE metadataprovider_titles SET order_randomized = 1');
        $this->rebuild();
        self::assertNotSame($plain, $this->rows('SELECT episode_map_key FROM ' . EpisodeMapRows::FROM)[0]['episode_map_key']);
    }

    /** A map's key starts with the version of the matcher that built it, so a map an older one built is found by its key. */
    public function testTheKeyNamesTheVersionOfTheMatcherThatBuiltTheMap(): void
    {
        $this->provider(3, 'themoviedb', $this->oneSeason());
        $this->merge();
        $mark = 'v' . EpisodeMapBuilder::VERSION . ':';

        self::assertSame($mark, $this->builder()->keyMark());
        self::assertStringStartsWith($mark, Cast::toString($this->rows('SELECT episode_map_key FROM ' . EpisodeMapRows::FROM)[0]['episode_map_key']));
        $repository = new EpisodeMapRepository($this->main, $this->logger, $this->factory);
        self::assertSame([], $repository->seriesMatchedBefore($mark, 0, 10)->getValue());

        $this->exec(EpisodeMapRows::set(['episode_map_key' => 'v1:' . str_repeat('0', 32)]));
        self::assertSame([1], $repository->seriesMatchedBefore($mark, 0, 10)->getValue(), 'v1 is not v' . EpisodeMapBuilder::VERSION . ', and v1 is no start of v10.');
        self::assertSame([], $repository->seriesMatchedBefore($mark, 1, 10)->getValue(), 'The list goes on after the series given.');
    }

    /** A test stands for an update: a matcher of a later version builds every map again, once, and its matches stay. */
    public function testAMatcherOfALaterVersionBuildsEachMapAgainOnce(): void
    {
        $this->provider(3, 'themoviedb', $this->oneSeason());
        $this->provider(4, 'thetvdb', $this->numbered());
        $this->merge();
        $this->exec("UPDATE metadataprovider_entry_matches SET updated_at = '2000-01-01 00:00:00'");
        $later = new EpisodeMapBuilder(new EpisodeMapRepository($this->main, $this->logger, $this->factory), null, EpisodeMapBuilder::VERSION + 1);

        $rebuilt = $later->rebuild([1]);

        self::assertTrue($rebuilt->isSuccess(), $rebuilt->getMessage());
        self::assertSame(0, $rebuilt->getValue(), 'The matcher answers as before, so no match is written.');
        self::assertSame(['v' . (EpisodeMapBuilder::VERSION + 1) . ':'], array_values(array_unique(array_map(
            static fn(array $row): string => strstr(Cast::toString($row['episode_map_key']), ':', true) . ':',
            $this->rows('SELECT episode_map_key FROM ' . EpisodeMapRows::FROM),
        ))), 'Both providers\' maps are of the later version.');
        self::assertSame(0, $later->rebuild([1])->getValue());
        self::assertSame([], $this->rows("SELECT media_entry_id FROM metadataprovider_entry_matches WHERE updated_at <> '2000-01-01 00:00:00'"));
    }

    /** Only the aired order is the one TheTVDB doubts, so a DVD order or a person's answer of the same series stands. */
    public function testARandomizedSeriesKeepsItsOtherOrdersAndAPersonsAnswer(): void
    {
        $this->exec('DELETE FROM mediamanager_entries');
        $this->provider(4, 'thetvdb', $this->numbered());
        $this->exec("UPDATE metadataprovider_titles SET order_randomized = 1, episode_order = 'dvd', episode_order_request = 'dvd'");
        $this->merge();
        self::assertSame('sure', $this->stored('thetvdb')[201]['state'], 'A DVD order is not the one doubted.');

        $this->exec("UPDATE metadataprovider_titles SET episode_order = 'aired', episode_order_request = 'aired'");
        $this->exec("UPDATE metadataprovider_entry_matches SET state = 'person' WHERE media_entry_id = 201");
        $this->rebuild();

        self::assertSame(['person', 'review'], [$this->stored('thetvdb')[201]['state'], $this->stored('thetvdb')[202]['state']]);
    }

    /**
     * A file Sonarr lists is on the episode Sonarr has it on, and Sonarr numbers by TheTVDB's aired
     * order, so on that order the match is sure though only its number speaks for it, and stays sure
     * on an order TheTVDB marks randomized, while a file Sonarr does not list goes to review there
     * when only its number speaks for it.
     */
    public function testAFileSonarrListsIsSureOnTheTvdbsAiredOrderWhereOnlyItsNumberSpeaksForIt(): void
    {
        $this->exec("UPDATE mediamanager_entries SET title = 'Another Title ' || media_entry_id, release_date = NULL");
        $this->listInSonarr([101, 102, 103, 201, 202]);
        $this->provider(4, 'thetvdb', $this->numbered());
        $this->exec("UPDATE metadataprovider_titles SET tvdb_id = 10, order_randomized = 1");
        $this->merge();

        $rows = $this->stored('thetvdb');
        foreach ([101, 102, 103, 201, 202] as $entryId) {
            self::assertSame('sure', $rows[$entryId]['state'], (string) $entryId);
            self::assertContains('Sonarr', Cast::toStringList(json_decode(Cast::toString($rows[$entryId]['proofs_json']), true)), (string) $entryId);
        }
        self::assertSame('review', $rows[203]['state'], 'Sonarr does not list the file, so only its number speaks for it.');
    }

    /**
     * 567 1 SONARR-PLACEMENT-READ-FROM-THE-FILE-NAME: with Sonarr's Rename Episodes off, Sonarr keeps a
     * release's own file name, so a file named S01E02 that a person imported onto S01E03 was made sure
     * on S01E02 with the Sonarr proof, by its name's number. Sonarr's episode row names the record of
     * the file it holds, and the file takes that episode, sure, with the Sonarr proof.
     */
    public function testAFileSonarrImportedOntoAnotherEpisodeIsOnTheEpisodeWhoseRowNamesItsRecord(): void
    {
        $this->listInSonarr([101, 102, 201, 202]);
        $this->exec('UPDATE mediamanager_entries SET remote_file_id = NULL');
        $this->exec('UPDATE mediamanager_entries SET remote_file_id = 102 WHERE media_entry_id = 103');
        $this->exec('UPDATE mediamanager_entries SET remote_file_id = media_entry_id WHERE media_entry_id IN (101, 201, 202)');
        $this->provider(4, 'thetvdb', $this->numbered());
        $this->exec('UPDATE metadataprovider_titles SET tvdb_id = 10');
        $this->merge();

        $rows = $this->stored('thetvdb');
        self::assertSame('3', $rows[102]['provider_id'], 'Sonarr has the file named S01E02 on S01E03.');
        self::assertSame('sure', $rows[102]['state']);
        self::assertContains('Sonarr', Cast::toStringList(json_decode(Cast::toString($rows[102]['proofs_json']), true)));
        self::assertSame('1', $rows[101]['provider_id'], 'A file Sonarr has on its own episode stays there.');

        $this->exec('UPDATE mediamanager_entries SET remote_file_id = NULL');
        $this->merge();
        self::assertSame('2', $this->stored('thetvdb')[102]['provider_id'], 'A row that names no record leaves the file on the episode of its name, as before the next sync.');

        // On lab guest 1243 Sonarr imported the copy beside the file it has on S01E02, so the scan put
        // both files, named for S01E02, on one entry, and the entry stays on its own episode.
        $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
            SELECT 902, media_item_id, file_path || '.copy.mkv', 'copy.mkv', 'mkv', 1, 1, created_at FROM media_files WHERE id = 102");
        $this->exec("INSERT INTO mediamanager_files (media_file_id, connection_id, service, remote_file_id, created_at, updated_at) VALUES (902, 1, 'sonarr', '902', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec('UPDATE mediamanager_entries SET remote_file_id = 102 WHERE media_entry_id = 102');
        $this->exec('UPDATE mediamanager_entries SET remote_file_id = 902 WHERE media_entry_id = 103');
        $this->merge();
        self::assertSame('2', $this->stored('thetvdb')[102]['provider_id'], 'The entry holds the file Sonarr has on S01E02, so the copy Sonarr has on S01E03 moves nothing.');
    }

    /**
     * A file of two episodes that Sonarr imported onto the two after them pairs its episodes with
     * Sonarr's in the order of their numbers, so S01E02 of a file named S01E02E03 is Sonarr's S01E03 and
     * S01E03 is Sonarr's S02E01, though the file holds an episode Sonarr has it on too. The order the
     * rows came in says nothing, because the row of an earlier episode can be the newer one.
     */
    public function testAFileOfTwoEpisodesPairsThemWithSonarrsInTheOrderOfTheirNumbers(): void
    {
        $this->exec('DELETE FROM media_files WHERE id = 103');
        $this->exec("INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES (103, 102, 1, 2, '" . self::NOW . "')");
        $this->listInSonarr([102]);
        $this->exec('UPDATE mediamanager_entries SET remote_file_id = 102 WHERE media_entry_id IN (103, 201)');
        $this->provider(4, 'thetvdb', $this->numbered());
        $this->exec('UPDATE metadataprovider_titles SET tvdb_id = 10');
        $this->merge();

        $rows = $this->stored('thetvdb');
        self::assertSame(['3', '4'], [$rows[102]['provider_id'], $rows[103]['provider_id']], 'Sonarr has the file on S01E03 and S02E01.');

        // Sonarr's S01E01 and S01E04, whose row is older than the one of S01E01.
        $this->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES (50, 12, 1, 9, '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO mediamanager_entries (media_entry_id, connection_id, service, title, remote_file_id, created_at, updated_at) VALUES (50, 1, 'sonarr', 'Landfall', 102, '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO metadataprovider_entries (media_title_id, connection_id, service, season_number, episode_number, provider_id, name, fetched_at, created_at, updated_at)
            VALUES (1, 4, 'thetvdb', 2, 9, '9', 'Landfall', '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec('UPDATE mediamanager_entries SET remote_file_id = NULL WHERE media_entry_id IN (103, 201)');
        $this->exec('UPDATE mediamanager_entries SET remote_file_id = 102 WHERE media_entry_id = 101');
        $this->merge();
        $rows = $this->stored('thetvdb');
        self::assertSame(['1', '9'], [$rows[102]['provider_id'], $rows[103]['provider_id']], 'The earlier of Sonarr\'s episodes goes to the earlier of the file\'s, whichever row is older.');
    }

    /**
     * The number in the name of a file Sonarr has on another episode says nothing of its episode on any
     * order, so TMDB's S01E02 is no match of a file Sonarr has on S01E03 where no title and no date tells
     * which of TMDB's episodes it is.
     */
    public function testTheNumberInTheNameOfAFileSonarrHasElsewhereGivesNoEpisodeOfAnotherProvider(): void
    {
        $this->listInSonarr([101, 102, 103, 201, 202, 203]);
        $this->exec('DELETE FROM media_files WHERE id = 103');
        $this->exec('UPDATE mediamanager_entries SET title = NULL, release_date = NULL');
        $this->provider(3, 'themoviedb', $this->numbered());
        $this->merge();
        self::assertSame('2', $this->stored('themoviedb')[102]['provider_id'], 'The control: Sonarr links the file nowhere else, so its number speaks for it.');

        $this->exec('UPDATE mediamanager_entries SET remote_file_id = 102 WHERE media_entry_id = 103');
        $this->merge();
        self::assertNotSame('2', $this->stored('themoviedb')[102]['provider_id'], 'Sonarr has the file on S01E03.');
    }

    /**
     * Once Tabularr has put the file on S01E03, the number of that episode is no more the file's own than
     * the one in its name, so TMDB's S01E03 is no match by the number alone either. A file whose name
     * numbers the episode it is on keeps its number.
     */
    public function testAFilePutOnSonarrsEpisodeDoesNotTakeThatEpisodesNumberAsItsOwn(): void
    {
        $this->listInSonarr([101, 102, 103, 201, 202, 203]);
        $this->exec('DELETE FROM media_files WHERE id = 103');
        $this->exec('DELETE FROM media_entry_items WHERE media_entry_id IN (102, 103)');
        $this->exec("INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES (103, 102, 1, 1, '" . self::NOW . "')");
        $this->exec('UPDATE mediamanager_entries SET title = NULL, release_date = NULL, remote_file_id = NULL');
        $this->exec('UPDATE mediamanager_entries SET remote_file_id = 102 WHERE media_entry_id = 103');
        $this->provider(3, 'themoviedb', $this->numbered());
        $this->exec("UPDATE media_files SET filename = 'Some Show - S01E02.mkv' WHERE id = 102");
        $this->merge();
        self::assertNotSame('3', $this->stored('themoviedb')[103]['provider_id'] ?? null, 'The name numbers S01E02, and Sonarr has the file on S01E03.');

        $this->exec("UPDATE media_files SET filename = 'Some Show - S01E03.mkv' WHERE id = 102");
        $this->merge();
        self::assertSame('3', $this->stored('themoviedb')[103]['provider_id'], 'The name and Sonarr agree.');
    }

    /**
     * A person's answer for a file Sonarr lists counts for nothing and stays in the database, set
     * aside, while the match is the episode Sonarr has the file on, and it is the file's answer again
     * once Sonarr no longer lists the file.
     */
    public function testAnAnswerForAFileSonarrListsIsSetAsideAndCountsAgainOnceSonarrNoLongerListsIt(): void
    {
        $this->listInSonarr([101, 102, 103, 201, 202, 203]);
        $this->provider(4, 'thetvdb', $this->numbered());
        $this->exec('UPDATE metadataprovider_titles SET tvdb_id = 10');
        $this->merge();
        $this->exec("UPDATE metadataprovider_entry_matches SET state = 'person', provider_id = '6', proofs_json = NULL, joined = 1 WHERE media_entry_id = 201");

        self::assertGreaterThan(0, $this->rebuild());

        $row = $this->stored('thetvdb')[201];
        self::assertSame(['sure', '4', '["6"]'], [$row['state'], $row['provider_id'], $row['set_aside_answer_json']], 'Sonarr has the file on S02E01, the provider\'s 4th episode.');
        self::assertSame(0, $this->rebuild(), 'A second build writes nothing.');
        self::assertSame('["6"]', $this->stored('thetvdb')[201]['set_aside_answer_json']);

        $this->exec('DELETE FROM mediamanager_files WHERE media_file_id = 201');
        self::assertGreaterThan(0, $this->rebuild());

        $row = $this->stored('thetvdb')[201];
        self::assertSame(['person', '6', null], [$row['state'], $row['provider_id'], $row['set_aside_answer_json']], 'The answer counts again.');
    }

    /**
     * A file Sonarr lists keeps Sonarr's episode title, air date, and plot in the merge, though its
     * own file name names another episode, as a file Sonarr does not list then takes its file name's.
     */
    public function testTheMergeKeepsSonarrsTitleForAFileSonarrListsWhoseNameNamesAnotherEpisode(): void
    {
        $this->exec("UPDATE media_files SET filename = 'Some Show - S01E01 - Paper Lanterns.mkv' WHERE id = 101");
        $this->exec("UPDATE media_files SET filename = 'Some Show - S01E02 - Paper Lanterns.mkv' WHERE id = 102");
        $this->listInSonarr([101]);
        $this->provider(3, 'themoviedb', $this->oneSeason());
        $this->merge();

        $rows = $this->stored('themoviedb');
        self::assertSame(['sure', '1'], [$rows[101]['state'], $rows[101]['provider_id']], 'Sonarr names it The Amber Gate.');
        self::assertStringNotContainsString('Sonarr Differs', Cast::toString($rows[101]['proofs_json']));
        self::assertSame([['name' => 'The Amber Gate', 'release_date' => '2024-01-01']], $this->rows('SELECT name, release_date FROM media_entries WHERE id = 101'));
        self::assertStringContainsString('Sonarr Differs', Cast::toString($rows[102]['proofs_json']), 'Sonarr does not list this file, so its own file name is its evidence.');
    }

    /**
     * The entry of the episode Sonarr has a file on keeps its row when the file sits on another entry by
     * its name, so both entries have Sonarr's title. The one with the file takes TMDB's episode of that
     * title, and the one with none does not stand in its way (lab guest 1325, Goedam S01E02 on S01E03).
     */
    public function testTheFileTakesAnotherProvidersEpisodeOverTheEntryWithNoFile(): void
    {
        $this->listInSonarr([101, 102, 201, 202, 203]);
        $this->exec('DELETE FROM media_files WHERE id = 103');
        $this->exec('UPDATE mediamanager_entries SET remote_file_id = 102 WHERE media_entry_id = 103');
        $this->provider(3, 'themoviedb', $this->numbered());
        $this->merge();

        $match = $this->stored('themoviedb')[102];
        self::assertSame(['sure', '3'], [$match['state'], $match['provider_id']]);
    }

    /**
     * 678 2 A-SECOND-COPY-HIDES-BEHIND-THE-FIRST-ON-A-CARD: a second copy of S01E03 whose name gives
     * the title of S01E05 makes S01E03 one to review on every order, counted to review, so its order
     * no longer holds every file and the episode waits for a person (lab guest 1353, Goedam).
     */
    public function testACopyNamedForAnotherEpisodeSendsItsEpisodeToReviewOnEveryOrder(): void
    {
        $this->provider(3, 'themoviedb', $this->oneSeason());
        $this->provider(4, 'thetvdb', $this->numbered());
        $this->merge();
        self::assertSame(['sure', 'sure'], [$this->stored('themoviedb')[103]['state'], $this->stored('thetvdb')[103]['state']]);

        $this->copy(1103, 103, 'Some Show - S01E03 - Paper Lanterns.mkv');
        self::assertGreaterThan(0, $this->rebuild());

        foreach (['themoviedb' => 3, 'thetvdb' => 4] as $service => $connectionId) {
            $match = $this->stored($service)[103];
            self::assertSame('review', $match['state'], $service);
            self::assertContains('Conflict', Cast::toStringList(json_decode(Cast::toString($match['proofs_json']), true)), $service);
            self::assertSame(1, RowCast::int($this->rows('SELECT episodes_to_review FROM ' . EpisodeMapRows::FROM . " WHERE connection_id = {$connectionId}")[0]['episodes_to_review']), $service);
        }
        self::assertSame(0, $this->rebuild(), 'A second build writes nothing.');

        $this->exec('UPDATE media_files SET deleted_at = \'' . self::NOW . '\' WHERE id = 1103');
        self::assertGreaterThan(0, $this->rebuild());
        self::assertSame(['sure', 'sure'], [$this->stored('themoviedb')[103]['state'], $this->stored('thetvdb')[103]['state']], 'Once the copy is gone, the episode is sure again.');
    }

    /**
     * 904 1 A-RELEASE-SAMPLE-COSTS-ITS-EPISODE-ITS-PLEXMATCH-LINE: a release sample beside an
     * episode's file, `Season 02/Naruto.Shippuden.S02E01.sample.mkv` on lab guest 1688, which no media
     * manager lists, is no copy of the episode when a media manager lists the episode's own file, so
     * the episode stays sure. Where no media manager lists the episode's file, the sample is a copy
     * as any other video of the episode.
     */
    public function testAReleaseSampleBesideAListedFileIsNoCopyOfItsEpisode(): void
    {
        $this->provider(3, 'themoviedb', $this->oneSeason());
        $this->provider(4, 'thetvdb', $this->numbered());
        $this->listInSonarr([103]);
        $this->merge();
        self::assertSame(['sure', 'sure'], [$this->stored('themoviedb')[103]['state'], $this->stored('thetvdb')[103]['state']]);

        $this->copy(1103, 103, 'Some.Show.S01E03.sample.mkv');
        $this->rebuild();
        self::assertSame(['sure', 'sure'], [$this->stored('themoviedb')[103]['state'], $this->stored('thetvdb')[103]['state']], 'The sample is no copy of an episode whose file Sonarr lists.');

        $this->exec('DELETE FROM mediamanager_files WHERE media_file_id = 103');
        $this->rebuild();
        self::assertSame(['review', 'review'], [$this->stored('themoviedb')[103]['state'], $this->stored('thetvdb')[103]['state']], 'Where no media manager lists the file, the sample is a copy as before.');
    }

    /**
     * Where no media manager lists the episode's file or the sample, a sample no longer than the
     * longest sample Remove Release Leftover Files takes by default, beside a longer file of its
     * episode, is no copy of it, whichever of the two the library found first. A longer sample, and
     * one whose length is not known, are copies as before.
     */
    public function testAShortReleaseSampleBesideALongerUnlistedFileIsNoCopyOfItsEpisode(): void
    {
        $this->provider(3, 'themoviedb', $this->oneSeason());
        $this->lengthOf(103, 1500.0);
        $this->merge();
        self::assertSame('sure', $this->stored('themoviedb')[103]['state']);

        // Found before the episode's file, so its id is the lower.
        $this->copy(99, 103, 'Some.Show.S01E03.sample.mkv');
        $this->lengthOf(99, 45.0);
        $this->rebuild();
        self::assertSame('sure', $this->stored('themoviedb')[103]['state'], 'A sample of 45 seconds beside a file of 25 minutes is no copy.');
        self::assertSame([103, 'S01E03.mkv', 1500.0], array_slice($this->filesRead()['files'][2], 0, 3), 'The episode keeps its own file.');
        self::assertArrayNotHasKey(103, $this->filesRead()['copies']);

        // Found after the episode's file, as 906's sample beside a listed file is.
        $this->exec('DELETE FROM mediainfo_general_tracks WHERE media_file_id = 99');
        $this->exec('DELETE FROM media_files WHERE id = 99');
        $this->copy(1103, 103, 'Some.Show.S01E03.sample.mkv');
        $this->lengthOf(1103, ReleaseSampleRule::DEFAULT_LONGEST_SAMPLE_MINUTES * 60 + 1);
        $this->rebuild();
        self::assertSame('review', $this->stored('themoviedb')[103]['state'], 'A sample longer than the longest sample is a copy as before.');

        $this->exec('DELETE FROM mediainfo_general_tracks WHERE media_file_id = 1103');
        $this->rebuild();
        self::assertSame('review', $this->stored('themoviedb')[103]['state'], 'A sample whose length is not known is a copy as before.');

        $this->lengthOf(1103, 45.0);
        $this->rebuild();
        self::assertSame('sure', $this->stored('themoviedb')[103]['state'], 'The length MediaInfo reads later builds the map again.');
    }

    /**
     * A sample of exactly the longest length a sample runs is a short one, as Remove Release Leftover
     * Files takes it, and a sample beside an episode's file whose length MediaInfo has not read yet is
     * a copy of the episode, because nothing says the episode's file is the longer one.
     */
    public function testASampleOfTheLongestLengthIsShortAndOneBesideAnEpisodeOfUnknownLengthIsACopy(): void
    {
        $this->provider(3, 'themoviedb', $this->oneSeason());
        $this->lengthOf(103, 1500.0);
        $this->merge();
        $this->copy(1103, 103, 'Some.Show.S01E03.sample.mkv');
        $sampleLasts = function (float $seconds): void {
            $this->exec('DELETE FROM mediainfo_general_tracks WHERE media_file_id = 1103');
            $this->lengthOf(1103, $seconds);
            $this->rebuild();
        };

        $sampleLasts(ReleaseSampleRule::DEFAULT_LONGEST_SAMPLE_MINUTES * 60.0);
        self::assertSame('sure', $this->stored('themoviedb')[103]['state'], 'A sample of exactly five minutes is a short one.');
        $sampleLasts(ReleaseSampleRule::DEFAULT_LONGEST_SAMPLE_MINUTES * 60.0 + 0.5);
        self::assertSame('review', $this->stored('themoviedb')[103]['state'], 'Half a second longer, it is a copy.');

        $sampleLasts(45.0);
        self::assertSame('sure', $this->stored('themoviedb')[103]['state']);
        $this->exec('DELETE FROM mediainfo_general_tracks WHERE media_file_id = 103');
        $this->rebuild();
        self::assertSame('review', $this->stored('themoviedb')[103]['state'], 'Beside an episode of unknown length, the sample is a copy.');
    }

    /**
     * Copies that give the episode's own title, give none, cut it short, or give only a placeholder,
     * whatever their kind of video file, change no match and no count. A subtitle beside the file,
     * and the second part of an episode split in two, are no copies, whatever their names say.
     */
    public function testCopiesOfTheSameEpisodeAndFilesThatAreNoCopiesChangeNothing(): void
    {
        $this->provider(3, 'themoviedb', $this->oneSeason());
        $this->merge();
        $states = array_column($this->stored('themoviedb'), 'state', 'media_entry_id');
        $counts = $this->counts(3);

        $this->copy(1101, 101, 'Some Show - S01E01 - The Amber Gate.mp4', 'mp4');
        $this->copy(1102, 102, 'Some Show - S01E02.mkv');
        $this->copy(1202, 102, 'Some Show - S01E02 - Salt and...mkv');
        $this->copy(1103, 103, 'Some Show - S01E03 - Episode 3.mkv');
        $this->copy(1201, 201, 'Some Show - S02E01 - Paper Lanterns.en.srt', 'srt');
        $this->exec("INSERT INTO media_items (id, media_title_id, part_number, kind, created_at, updated_at) VALUES (2020, 1, 2, 'media', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES (202, 2020, 1, 1, '" . self::NOW . "')");
        $this->copy(2020, 2020, 'Some Show - S02E02 - Paper Lanterns - part2.mkv');
        $this->rebuild();

        self::assertSame($states, array_column($this->stored('themoviedb'), 'state', 'media_entry_id'));
        self::assertSame($counts, $this->counts(3));
        self::assertSame(0, RowCast::int($this->rows('SELECT episodes_to_review FROM ' . EpisodeMapRows::FROM)[0]['episodes_to_review']));
    }

    /**
     * A copy is in the key of its series' map, so adding one builds the map again, but a series with
     * no copy keeps the key it had, so an update builds no series again that has none.
     */
    public function testACopyChangesOnlyTheKeyOfASeriesThatHasOne(): void
    {
        $this->provider(3, 'themoviedb', $this->oneSeason());
        $this->merge();
        $key = static fn(self $test): string => RowCast::string($test->rows('SELECT episode_map_key FROM ' . EpisodeMapRows::FROM)[0]['episode_map_key']);
        self::assertSame('v' . EpisodeMapBuilder::VERSION . ':' . self::PLAIN_KEY, $key($this), 'A series with no copy keeps its key.');

        $this->copy(1201, 201, 'S02E01.en.srt', 'srt');
        self::assertSame(0, $this->rebuild(), 'A subtitle is no copy.');

        $this->copy(1101, 101, 'Some Show - S01E01 - The Amber Gate.mp4', 'mp4');
        $this->rebuild();
        self::assertNotSame('v' . EpisodeMapBuilder::VERSION . ':' . self::PLAIN_KEY, $key($this));
        self::assertSame(0, $this->rebuild());
    }

    /**
     * Where an episode has two files and Sonarr lists the second, the one it lists is the episode's
     * file, so the first in the database is the copy and is judged by its own name: named for another
     * episode, it sends the episode to review on Sonarr's order too, though Sonarr has the file it
     * lists on that episode.
     */
    public function testWhereSonarrListsTheSecondFileTheFirstIsTheCopy(): void
    {
        $this->listInSonarr([101, 102, 103, 201, 202, 203]);
        $this->provider(4, 'thetvdb', $this->numbered());
        $this->exec('UPDATE metadataprovider_titles SET tvdb_id = 10');
        $this->copy(99, 103, 'Some Show - S01E03 - Paper Lanterns.mkv');
        $this->merge();

        $files = (new EpisodeMapRepository($this->main, $this->logger, $this->factory))->files(1)->getValue();
        $third = array_values(array_filter($files, static fn($file): bool => $file->entryId === 103))[0];
        self::assertSame(['S01E03.mkv', true], [$third->fileName, $third->managed], 'The file Sonarr lists is the episode\'s file.');
        $match = $this->stored('thetvdb')[103];
        self::assertSame('review', $match['state']);
        self::assertContains('Sonarr', Cast::toStringList(json_decode(Cast::toString($match['proofs_json']), true)), 'Sonarr has its file on the episode.');

        $this->exec("UPDATE media_files SET filename = 'Some Show - S01E03 - A Quiet Harbor.mkv' WHERE id = 99");
        $this->rebuild();
        self::assertSame('sure', $this->stored('thetvdb')[103]['state'], 'A copy named as Sonarr names the episode is no doubt.');
    }

    /**
     * Two copies named alike change nothing, even where the name is out of date and gives another
     * title than Sonarr's, because the copy names the episode the file Sonarr lists names (Ted Lasso
     * S04E10 in a library of 11,000 series, whose 1080p and 720p files kept their title after TheTVDB renamed
     * the episode).
     */
    public function testACopyNamedAsTheEpisodesFileIsNoDoubtWhereSonarrNamesTheEpisodeOtherwise(): void
    {
        $this->listInSonarr([101, 102, 103, 201, 202, 203]);
        $this->provider(4, 'thetvdb', $this->numbered());
        $this->exec('UPDATE metadataprovider_titles SET tvdb_id = 10');
        $this->exec("UPDATE media_files SET filename = 'Some Show - S01E03 - [WEBDL-1080p] - The Old Harbor -NTb.mkv' WHERE id = 103");
        $this->copy(1103, 103, 'Some Show - S01E03 - [WEBDL-720p] - The Old Harbor -NTb.mkv');
        $this->merge();

        self::assertSame('sure', $this->stored('thetvdb')[103]['state']);

        $this->exec("UPDATE media_files SET filename = 'Some Show - S01E03 - [WEBDL-720p] - A Quiet Harbor -NTb.mkv' WHERE id = 1103");
        $this->rebuild();
        self::assertSame('sure', $this->stored('thetvdb')[103]['state'], 'A copy named as Sonarr names the episode is no doubt either.');
    }

    /**
     * Where Sonarr keeps a record of both files of an episode, the one Sonarr's episode row names is the
     * episode's file, though the other is first in the database, so the other is the copy and is judged
     * by its own name. Sonarr's rescan imports a copy onto an episode whose file is gone, and keeps its
     * record on no episode once a person imports the episode's own file again (lab guest 1356, Goedam S01E07).
     */
    public function testTheFileSonarrsEpisodeRowNamesIsTheEpisodesFileWhereSonarrKeepsARecordOfBoth(): void
    {
        $this->listInSonarr([101, 102, 103, 201, 202, 203]);
        $this->exec("INSERT INTO mediamanager_files (media_file_id, connection_id, service, remote_file_id, created_at, updated_at) VALUES (99, 1, 'sonarr', '99', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec('UPDATE mediamanager_entries SET remote_file_id = media_entry_id');
        $this->provider(4, 'thetvdb', $this->numbered());
        $this->exec('UPDATE metadataprovider_titles SET tvdb_id = 10');
        $this->copy(99, 103, 'Some Show - S01E03 - Paper Lanterns.mkv');
        $this->merge();

        $third = array_values(array_filter((new EpisodeMapRepository($this->main, $this->logger, $this->factory))->files(1)->getValue(), static fn($file): bool => $file->entryId === 103))[0];
        self::assertSame('S01E03.mkv', $third->fileName);
        self::assertSame('review', $this->stored('thetvdb')[103]['state']);
    }

    /**
     * A file Sonarr has on another episode than its media item's holds no copy of that episode, because
     * Tabularr puts it on Sonarr's episode, so it sends no episode to review.
     */
    public function testAFileSonarrHasOnAnotherEpisodeIsNoCopy(): void
    {
        $this->listInSonarr([101, 102, 103, 201, 202, 203]);
        $this->exec("INSERT INTO mediamanager_files (media_file_id, connection_id, service, remote_file_id, created_at, updated_at) VALUES (99, 1, 'sonarr', '99', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec('UPDATE mediamanager_entries SET remote_file_id = media_entry_id');
        $this->exec('UPDATE mediamanager_entries SET remote_file_id = 99 WHERE media_entry_id = 201');
        $this->provider(4, 'thetvdb', $this->numbered());
        $this->exec('UPDATE metadataprovider_titles SET tvdb_id = 10');
        $this->copy(99, 103, 'Some Show - S01E03 - Paper Lanterns.mkv');
        $this->merge();

        self::assertSame([], (new EpisodeMapRepository($this->main, $this->logger, $this->factory))->filesAndCopies(1)->getValue()->copies);
        self::assertSame('sure', $this->stored('thetvdb')[103]['state']);
    }

    /** A person's answer for an episode whose copy is named for another episode stands, and the copy does not send it back to review. */
    public function testAPersonsAnswerStandsOverACopyNamedForAnotherEpisode(): void
    {
        $this->provider(3, 'themoviedb', $this->oneSeason());
        $this->copy(1103, 103, 'Some Show - S01E03 - Paper Lanterns.mkv');
        $this->merge();
        self::assertSame('review', $this->stored('themoviedb')[103]['state']);

        $this->exec("UPDATE metadataprovider_entry_matches SET state = 'person', provider_id = '3', provider_ids_json = '[\"3\"]', proofs_json = NULL, joined = 1 WHERE media_entry_id = 103");
        $this->rebuild();
        $this->exec("UPDATE media_files SET file_mtime = 2 WHERE id = 1103");
        $this->rebuild();

        self::assertSame(['person', '3'], [$this->stored('themoviedb')[103]['state'], $this->stored('themoviedb')[103]['provider_id']]);
        self::assertSame(0, RowCast::int($this->rows('SELECT episodes_to_review FROM ' . EpisodeMapRows::FROM)[0]['episodes_to_review']));
    }

    /**
     * 681 6 A-COPY-WITH-NO-TITLE-TO-COMPARE-IS-NOT-JUDGED: where neither Sonarr nor the episode's file
     * gives the episode a title, only the placeholder "TBA", a copy is compared with the provider's title
     * of the episode in the order Tabularr numbers the series by, as the card's notice for a series no
     * media manager manages compares a file, so a copy named for another episode sends its episode to
     * review and a copy named as the provider names the episode does not (lab guest 1356, Uncoupling).
     */
    public function testACopyOfAnEpisodeWithNoTitleIsComparedWithTheProvidersTitleInTabularrsOrder(): void
    {
        $this->provider(3, 'themoviedb', $this->oneSeason());
        $this->exec('UPDATE metadataprovider_titles SET tmdb_id = 10');
        $this->exec("UPDATE mediamanager_entries SET title = 'TBA' WHERE media_entry_id = 103");
        $this->exec("UPDATE media_files SET filename = 'Some Show - S01E03 - TBA.mkv' WHERE id = 103");
        $this->copy(1103, 103, 'Some Show - S01E03 - Paper Lanterns.mkv');
        $this->merge();

        self::assertSame('review', $this->stored('themoviedb')[103]['state'], 'TMDB names S01E03 A Quiet Harbor, and the copy is named for S01E05.');

        $this->exec("UPDATE media_files SET filename = 'Some Show - S01E03 - A Quiet Harbor.mkv' WHERE id = 1103");
        $this->rebuild();
        self::assertSame('sure', $this->stored('themoviedb')[103]['state'], 'A copy named as the provider names the episode is no doubt.');
    }

    /**
     * 912 9 A-SAMPLE-OVER-FIVE-MINUTES: where the order Tabularr numbers the series by has no match of
     * the episode, or only a placeholder for its title, a copy is compared with the title of the other
     * provider's match, because that match is the one the copy can put in doubt. On lab guests 1700 and
     * 1705 TMDB held no match of Naruto Shippuden S02E01, so its copy was compared with nothing and
     * TheTVDB's match stayed sure.
     */
    #[DataProvider('ordersWithoutTheTitle')]
    public function testACopyOfAnEpisodeTheNumberingOrderDoesNotTellIsComparedWithTheOtherProvidersTitle(bool $inTmdb, string $tmdbState): void
    {
        $this->provider(3, 'themoviedb', array_values(array_filter($this->oneSeason(), static fn(array $episode): bool => $inTmdb || $episode[1] !== 3)));
        $this->provider(4, 'thetvdb', $this->numbered());
        $this->exec("UPDATE metadataprovider_titles SET tmdb_id = 10 WHERE service = 'themoviedb'");
        $this->exec("UPDATE metadataprovider_titles SET tvdb_id = 10 WHERE service = 'thetvdb'");
        $this->exec("UPDATE metadataprovider_entries SET name = 'Episode 3' WHERE service = 'themoviedb' AND provider_id = '3'");
        $this->exec("UPDATE mediamanager_entries SET title = 'TBA' WHERE media_entry_id = 103");
        $this->exec("UPDATE media_files SET filename = 'Some Show - S01E03 - TBA.mkv' WHERE id = 103");
        $this->merge();
        self::assertSame([$tmdbState, 'sure'], [$this->stored('themoviedb')[103]['state'], $this->stored('thetvdb')[103]['state']]);

        $this->copy(1103, 103, 'Some Show - S01E03 - Paper Lanterns.mkv');
        $this->rebuild();
        self::assertSame('review', $this->stored('thetvdb')[103]['state'], 'TheTVDB names S01E03 A Quiet Harbor, and the copy is named for S01E05.');

        $this->exec("UPDATE media_files SET filename = 'Some Show - S01E03 - A Quiet Harbor.mkv' WHERE id = 1103");
        $this->rebuild();
        self::assertSame('sure', $this->stored('thetvdb')[103]['state'], 'A copy named as TheTVDB names the episode is no doubt.');
    }

    /**
     * The title in the order Tabularr numbers the series by comes first, also where that order gets its
     * matches in the build that judges the copy.
     */
    public function testTheNumberingOrdersTitleComesBeforeTheOtherProviders(): void
    {
        $this->exec("UPDATE mediamanager_entries SET title = 'TBA' WHERE media_entry_id = 103");
        $this->exec("UPDATE media_files SET filename = 'Some Show - S01E03 - TBA.mkv' WHERE id = 103");
        $this->copy(1103, 103, 'Some Show - S01E03 - Copper Bells.mkv');
        $this->provider(4, 'thetvdb', $this->numbered());
        $this->exec("UPDATE metadataprovider_titles SET tvdb_id = 10 WHERE service = 'thetvdb'");
        $this->exec("UPDATE metadataprovider_entries SET name = 'Copper Bells' WHERE provider_id = '3'");
        $this->merge();
        self::assertSame('sure', $this->stored('thetvdb')[103]['state'], 'Alone, TheTVDB numbers the series, and the copy is named as it names the episode.');

        $this->provider(3, 'themoviedb', $this->oneSeason());
        $this->exec("UPDATE metadataprovider_titles SET tmdb_id = 10 WHERE service = 'themoviedb'");
        $this->rebuild();

        self::assertSame(['review', 'review'], [$this->stored('themoviedb')[103]['state'], $this->stored('thetvdb')[103]['state']], 'TMDB numbers the series now, and names the episode A Quiet Harbor.');
    }

    /** @return iterable<string, array{bool, string}> Whether TMDB has the episode, and the state of its match. */
    public static function ordersWithoutTheTitle(): iterable
    {
        yield 'no match' => [false, 'none'];
        yield 'a placeholder for a title' => [true, 'sure'];
    }

    /**
     * A copy is a further video file of an episode held in one file. A second file beside one part of an
     * episode split in parts, or beside a file of two episodes, is no copy of the episode, so it has no row
     * of its own and sends nothing to review, whatever its name says.
     */
    public function testAFileBesideOnePartOrBesideAFileOfTwoEpisodesIsNoCopy(): void
    {
        $this->provider(3, 'themoviedb', $this->oneSeason());
        $this->exec("INSERT INTO media_items (id, media_title_id, part_number, kind, created_at, updated_at) VALUES (2020, 1, 2, 'media', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES (202, 2020, 1, 1, '" . self::NOW . "')");
        $this->copy(2020, 2020, 'Some Show - S02E02 - Paper Lanterns - part2.mkv');
        $this->copy(1202, 202, 'Some Show - S02E02 - Landfall - part1.mkv');
        $this->exec('DELETE FROM media_entry_items WHERE media_item_id = 203');
        $this->exec("INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES (203, 201, 1, 2, '" . self::NOW . "')");
        $this->exec("UPDATE media_files SET filename = 'S02E01E02.mkv' WHERE id = 201");
        $this->copy(1201, 201, 'Some Show - S02E01 - Landfall.mkv');
        $this->merge();

        $read = (new EpisodeMapRepository($this->main, $this->logger, $this->factory))->filesAndCopies(1)->getValue();
        self::assertSame([], $read->copies);
        self::assertSame(0, RowCast::int($this->rows('SELECT episodes_to_review FROM ' . EpisodeMapRows::FROM)[0]['episodes_to_review']));
    }

    /**
     * Each copy of an episode has a line of versions of its own, an item linked to the same episodes,
     * and the map reads the lines of one episode set as it read their one item: the episode's file is
     * the one Sonarr lists, else the first in the database, a copy named for another episode is a
     * doubt, and a copy of a file of two episodes is no copy.
     */
    public function testACopyOnALineOfItsOwnReadsAsACopyOnTheEpisodesItem(): void
    {
        $this->listInSonarr([101, 102, 201, 202, 203]);
        $this->exec('UPDATE metadataprovider_titles SET tvdb_id = 10');
        $this->copy(99, 103, 'Some Show - S01E03 - Paper Lanterns.mkv');
        $this->copy(1101, 101, 'Some Show - S01E01 - The Amber Gate.mp4', 'mp4');
        $this->exec("INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES (203, 202, 1, 2, '" . self::NOW . "')");
        $this->exec('DELETE FROM media_files WHERE id = 203');
        $this->copy(1202, 202, 'Some Show - S02E02-E03.mkv');
        $onOneItem = $this->filesRead();

        $this->onALineOfItsOwn(99, 103);
        $this->onALineOfItsOwn(1101, 101);
        $this->onALineOfItsOwn(1202, 202);

        self::assertSame($onOneItem, $this->filesRead());
    }

    /**
     * The schema step that gives each copy a line of versions of its own changes nothing the
     * Episode Matching card reads: each episode keeps its file, its length, its copies with their
     * doubts, and the episodes it shares a file with. The shapes are those of the series the step
     * split on a large library: a copy Sonarr lists, one it lists neither of, one named for
     * another episode, one of another container, a copy of a file of two episodes, and the second
     * part of an episode beside a copy of the first.
     */
    public function testTheStepThatGivesEachCopyALineOfItsOwnChangesNothingTheCardReads(): void
    {
        $this->listInSonarr([101, 102, 201, 202]);
        $this->exec('UPDATE metadataprovider_titles SET tvdb_id = 10');
        $this->copy(99, 103, 'Some Show - S01E03 - Paper Lanterns.mkv');
        $this->copy(1101, 101, 'Some Show - S01E01 - The Amber Gate.mp4', 'mp4');
        $this->copy(1102, 102, 'Some Show - S01E02 - Salt and Copper.mkv');
        $this->exec("INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES (203, 202, 1, 2, '" . self::NOW . "')");
        $this->exec('DELETE FROM media_files WHERE id = 203');
        $this->copy(1202, 202, 'Some Show - S02E02-E03.mkv');
        $this->exec("INSERT INTO media_items (id, media_title_id, part_number, kind, created_at, updated_at) VALUES (2010, 1, 2, 'media', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES (201, 2010, 1, 1, '" . self::NOW . "')");
        $this->copy(2010, 2010, 'Some Show - S02E01 - part2.mkv');
        $this->copy(1201, 201, 'Some Show - S02E01 - Paper Lanterns.mkv');
        $this->exec("UPDATE media_files SET edge_hash = randomblob(8), file_size = 1000 + id");
        $before = $this->filesRead();
        $items = RowCast::int($this->db->querySingle('SELECT COUNT(*) FROM media_items'));

        $step = new V355FileLineages();
        self::assertTrue($step->apply($this->db, new SchemaDdlOperations($this->main, $this->logger), $this->logger)->isSuccess());

        self::assertSame($items + 5, RowCast::int($this->db->querySingle('SELECT COUNT(*) FROM media_items')), 'Each copy is a line of its own.');
        self::assertSame($before, $this->filesRead());
    }

    /**
     * What the map reads of each episode, with the items named by the episodes they hold.
     *
     * @return array{files: list<list<int|string|float|null>>, copies: array<int, list<array{int, string, bool}>>}
     */
    private function filesRead(): array
    {
        $read = (new EpisodeMapRepository($this->main, $this->logger, $this->factory))->filesAndCopies(1)->getValue();
        $byItem = [];
        foreach ($read->files as $file) {
            foreach ($file->itemIds as $itemId) {
                $byItem[$itemId][] = $file->entryId;
            }
        }
        $files = [];
        foreach ($read->files as $file) {
            $shares = [];
            foreach ($file->itemIds as $itemId) {
                $shares[] = implode('+', $byItem[$itemId]);
            }
            sort($shares);
            $files[] = [$file->entryId, $file->fileName, $file->seconds, implode(',', $shares)];
        }
        $copies = [];
        foreach ($read->copies as $entryId => $entryCopies) {
            $copies[$entryId] = array_map(static fn($copy): array => [$copy->fileId, $copy->fileName, $copy->namesOther], $entryCopies);
        }

        return ['files' => $files, 'copies' => $copies];
    }

    /** Moves a copy to an item of its own linked to the episodes of the item it was on, as the schema step does. */
    private function onALineOfItsOwn(int $fileId, int $itemId): void
    {
        $line = 5000 + $fileId;
        $this->exec("INSERT INTO media_items (id, media_title_id, part_number, kind, created_at, updated_at) SELECT {$line}, media_title_id, part_number, kind, created_at, updated_at FROM media_items WHERE id = {$itemId}");
        $this->exec("INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) SELECT media_entry_id, {$line}, media_title_id, position, created_at FROM media_entry_items WHERE media_item_id = {$itemId}");
        $this->exec("UPDATE media_files SET media_item_id = {$line} WHERE id = {$fileId}");
    }

    /** A further video file on the item of an entry, as a second copy of its episode. */
    private function copy(int $id, int $itemId, string $fileName, string $extension = 'mkv'): void
    {
        $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
            VALUES ({$id}, {$itemId}, '/tv/Some Show/{$fileName}', '{$fileName}', '{$extension}', 1, 1, '" . self::NOW . "')");
    }

    /** Gives the file the length MediaInfo read of it, in seconds. */
    private function lengthOf(int $fileId, float $seconds): void
    {
        $this->exec("INSERT INTO mediainfo_general_tracks (media_file_id, source_mtime, source_size, duration, created_at, updated_at)
            VALUES ({$fileId}, 1, 1, {$seconds}, '" . self::NOW . "', '" . self::NOW . "')");
    }

    /** @param list<int> $fileIds The files Sonarr lists, each the only file of the entry of the same id. */
    private function listInSonarr(array $fileIds): void
    {
        foreach ($fileIds as $id) {
            $this->exec("INSERT INTO mediamanager_files (media_file_id, connection_id, service, remote_file_id, created_at, updated_at) VALUES ({$id}, 1, 'sonarr', '{$id}', '" . self::NOW . "', '" . self::NOW . "')");
        }
    }

    /** @return list<array{0: int, 1: int, 2: int}> The six episodes in two seasons of three, as the files number them. */
    private function numbered(): array
    {
        return array_map(static fn(int $n): array => [$n <= 3 ? 1 : 2, $n <= 3 ? $n : $n - 3, $n], range(1, 6));
    }

    /** @return list<array{0: int, 1: int, 2: int}> */
    private function oneSeason(): array
    {
        return array_map(static fn(int $n): array => [1, $n, $n], range(1, 6));
    }

    /** @param list<array{0: int, 1: int, 2: int}> $episodes season, number, and the episode it is, 1 to 6 */
    private function provider(int $connectionId, string $service, array $episodes): void
    {
        $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, fetched_at, episode_order, episode_order_request, episodes_fetched_at, created_at, updated_at)
            VALUES (1, {$connectionId}, '{$service}', '10', 'source_id', '" . self::NOW . "', 'aired', 'aired', '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");
        foreach (array_unique(array_column($episodes, 0)) as $season) {
            $this->exec("INSERT INTO metadataprovider_volumes (media_title_id, connection_id, service, season_number, name, fetched_at, created_at, updated_at)
                VALUES (1, {$connectionId}, '{$service}', {$season}, 'Book {$season}', '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");
        }
        foreach ($episodes as [$season, $number, $n]) {
            $this->exec("INSERT INTO metadataprovider_entries (media_title_id, connection_id, service, season_number, episode_number, provider_id, name, air_date, duration, fetched_at, created_at, updated_at)
                VALUES (1, {$connectionId}, '{$service}', {$season}, {$number}, '{$n}', '" . self::NAMES[$n] . "', '2024-01-0{$n}', " . (1800 + $n) . ", '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");
        }
    }

    private function rebuild(): int
    {
        $rebuilt = $this->builder()->rebuild([1]);
        self::assertTrue($rebuilt->isSuccess(), $rebuilt->getMessage());

        return $rebuilt->getValue();
    }

    private function builder(): EpisodeMapBuilder
    {
        return new EpisodeMapBuilder(new EpisodeMapRepository($this->main, $this->logger, $this->factory));
    }

    private function merge(): void
    {
        $settings = self::createStub(AppSettingsRepository::class);
        $settings->method('getByKey')->willReturn(Result::successWithArray([]));
        $handler = new ResultHandler($this->logger);
        $merged = (new MetadataMergeService(
            $this->main,
            $this->factory,
            new MetadataSourcePrecedence($settings, $handler),
            $handler,
            $this->logger,
            episodeMap: $this->builder(),
        ))->mergeTitles([1]);
        self::assertTrue($merged->isSuccess(), $merged->getMessage());
    }

    /** @return array<int, array<string, mixed>> Keyed by entry id. */
    private function stored(string $service): array
    {
        $stored = [];
        foreach ($this->rows("SELECT * FROM metadataprovider_entry_matches WHERE service = '{$service}' ORDER BY media_entry_id") as $row) {
            $stored[RowCast::int($row['media_entry_id'] ?? null)] = $row;
        }

        return $stored;
    }

    /** @return array{0: int, 1: int, 2: int, 3: int} at number, at another, without a match, fit */
    private function counts(int $connectionId): array
    {
        $row = $this->rows('SELECT episodes_at_number, episodes_at_another, episodes_without_match, episodes_fit FROM ' . EpisodeMapRows::FROM . " WHERE connection_id = {$connectionId}")[0];

        return [RowCast::int($row['episodes_at_number']), RowCast::int($row['episodes_at_another']), RowCast::int($row['episodes_without_match']), RowCast::int($row['episodes_fit'])];
    }

    /** @return array<int, string|null> */
    private function volumeNames(): array
    {
        $out = [];
        foreach ($this->rows('SELECT number, name FROM media_volumes ORDER BY number') as $row) {
            $out[RowCast::int($row['number'] ?? null)] = RowCast::nullableString($row['name'] ?? null);
        }

        return $out;
    }
}
