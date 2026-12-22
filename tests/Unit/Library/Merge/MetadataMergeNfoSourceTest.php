<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Merge;

use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Config\Model\Library;
use App\Config\Model\LibraryPath;
use App\Config\Registry\LibraryRegistry;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\SharedStrings;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Library\Identity\ChangedRows;
use App\Library\Identity\PeopleRepository;
use App\Library\Merge\MediaTitleOwedMergeRepository;
use App\Library\Merge\MediaTitleOwedMerges;
use App\Library\Merge\MergeExplanation;
use App\Library\Merge\MetadataMergeService;
use App\Library\Merge\MetadataSourcePrecedence;
use App\Library\MetadataChoices\LibraryPathChoices;
use App\Library\MetadataChoices\MetadataChoiceResolver;
use App\Library\MetadataChoices\TitleMetadataChoiceRepository;
use App\Library\Owed\OwedWorkLedger;
use App\Library\Scanner\TitleMetadataParser;
use App\Library\TitleNames\TitleNameRepository;
use App\MetadataProvider\MetadataProviderTitlesRegistry;
use App\MetadataProvider\NfoIds\NfoAlbumIdConflicts;
use App\MetadataProvider\NfoIds\NfoIdConflictFlags;
use App\MetadataProvider\NfoIds\NfoIdSources;
use App\MetadataProvider\NfoIds\NfoRecordIds;
use App\MetadataProvider\NfoIds\NfoUnheldIds;
use App\MetadataProvider\Repositories\MetadataProviderConversionAbsenceRepository;
use App\MetadataProvider\Repositories\MetadataProviderSourceIdRepository;
use App\Nfo\Source\NfoSource;
use App\Nfo\Source\NfoTitlePeopleAndNames;
use App\Nfo\Storage\NfoJoin;
use App\Nfo\Storage\NfoLostValues;
use App\Nfo\Storage\NfoTitleIdRepository;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\LibraryMutationDatabaseTest;
use Tests\Support\MetadataProvider\FakeMetadataProviderTitles;

/** NFO files as a source of the merge: what they give, what outranks them, and how their values leave. */
final class MetadataMergeNfoSourceTest extends LibraryMutationDatabaseTest
{
    private const string NOW = '2026-11-24 12:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        $this->exec("ATTACH DATABASE ':memory:' AS runtime");
        foreach (RuntimeSchema::metadataProviderConversionAbsenceStatements() as $sql) {
            $this->exec($sql);
        }
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'sonarr-1', 'Sonarr', 'sonarr'), (2, 'plex-1', 'Plex', 'plex'), (3, 'emby-1', 'Emby', 'emby'), (4, 'tmdb-1', 'TMDB', 'themoviedb')");
        $this->exec("INSERT INTO media_titles (id, title_path, title, kind, created_at, updated_at) VALUES (1, '/lib/Show (2019)', 'Show', 'series', 'n', 'n')");
        $this->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (10, 1, 1, 'n', 'n')");
        $this->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES (20, 10, 1, 1, 'n', 'n')");
        foreach ([1 => 'The show in its file.', 2 => 'The season in its file.', 3 => 'The episode in its file.', 4 => 'The season in the file of the show.'] as $id => $text) {
            $this->exec("INSERT INTO shared_strings (id, kind, hash, value) VALUES ($id, " . SharedStrings::KIND_OVERVIEW . ', ' . SharedStrings::hash($text) . ", '$text')");
        }
    }

    public function testAnNfoFileFillsEveryFieldItHolds(): void
    {
        $this->show(
            'title, original_title, summary_id, tagline, year, release_date, duration, rating_imdb, rating_tmdb, rating_metacritic, rating_rt_critic, rating_rt_audience,'
            . ' tvdb_id, tmdb_id, imdb_id, tvmaze_id, status, studio, countries_json, genres_json, certifications_json, collection_title',
            "'Lanternfish', 'Chochin', 1, 'A line.', 2019, '2019-01-05', 2700, 8.1, 7.9, 71, 88, 90, 103, 903, 'tt0000103', 33, 'Returning Series', 'Northlight',"
            . " '[\"United States of America\",\"Japan\",\"Nowhere\"]', '[\"Drama\"]', '[{\"country\":\"Australia\",\"rating\":\"MA\"},{\"country\":\"USA\",\"rating\":\"TV-14\"}]', 'Deep Sea'",
        );
        $this->season('series', 'Book One', 4);
        $this->season('season', 'Season 1', 2);
        $this->episode("'Pilot', '2019-01-06', 2640, 3");
        $this->joined();

        $this->merged();

        self::assertSame([['title' => 'Lanternfish', 'release_year' => 2019, 'tvdb_id' => 103, 'tmdb_id' => 903, 'imdb_id' => 'tt0000103', 'tvmaze_id' => 33]], $this->rows('SELECT title, release_year, tvdb_id, tmdb_id, imdb_id, tvmaze_id FROM media_titles'));
        self::assertSame([[
            'original_title' => 'Chochin', 'summary_id' => 1, 'tagline' => 'A line.', 'release_date' => '2019-01-05', 'duration' => 2700.0, 'rating_imdb' => 8.1, 'rating_tmdb' => 7.9,
            'rating_metacritic' => 71, 'rating_rt_critic' => 88, 'rating_rt_audience' => 90, 'status' => 'continuing', 'studio' => 'Northlight', 'countries_json' => '["US","JP"]',
            'genres_json' => '["Drama"]', 'certification' => 'TV-14', 'collection' => 'Deep Sea',
        ]], $this->rows('SELECT original_title, summary_id, tagline, release_date, duration, rating_imdb, rating_tmdb, rating_metacritic, rating_rt_critic, rating_rt_audience, status, studio, countries_json, genres_json, certification, collection FROM media_title_details'));
        self::assertSame([['name' => 'Book One', 'summary_id' => 2]], $this->rows('SELECT name, summary_id FROM media_volumes'), 'A name comes from the show\'s file first, and a summary from the season\'s.');
        self::assertSame([['name' => 'Pilot', 'release_date' => '2019-01-06', 'duration' => 2640.0, 'summary_id' => 3]], $this->rows('SELECT name, release_date, duration, summary_id FROM media_entries'));
        self::assertSame(0, $this->service()->mergeTitles([1])->getValue(), 'A second merge writes nothing.');
    }

    /** Sonarr comes first, then the NFO file, then Plex, and Plex before it for the ids. */
    public function testNfoFilesRankAfterTheManagersAndAheadOfTheServersAndBehindThemForIds(): void
    {
        $this->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, title, created_at, updated_at) VALUES (1, 1, 'sonarr', 'Sonarr Show', 'n', 'n')");
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, title, studio, tagline, tmdb_id, created_at, updated_at) VALUES (1, 2, 'plex', 't', 'Plex Show', 'Plex Studio', 'Plex line', 11, 'n', 'n')");
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, tmdb_id, created_at, updated_at) VALUES (1, 3, 'emby', 'e', 22, 'n', 'n')");
        $this->show('title, studio, tmdb_id, imdb_id', "'Nfo Show', 'Nfo Studio', 22, 'tt0000022'");

        $this->merged();

        self::assertSame([['title' => 'Sonarr Show', 'studio' => 'Nfo Studio', 'tagline' => 'Plex line', 'tmdb_id' => 11, 'imdb_id' => 'tt0000022']], $this->rows(
            'SELECT title, studio, tagline, tmdb_id, imdb_id FROM media_titles JOIN media_title_details ON media_title_id = id',
        ));
    }

    public function testAnIdInAnAddressAndOneAnotherTitlesFileNamesFillNone(): void
    {
        $this->show('title, tvdb_id, tmdb_id, imdb_id, address_ids_json', "'Nfo Show', 103, 903, 'tt0000103', '[\"tvdb\"]'");
        foreach ([2 => 'series', 3 => 'movie'] as $id => $kind) {
            $this->exec("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES ({$id}, '/other/{$id}', '{$kind}', 'n', 'n')");
            $this->file(10 + $id, $kind, '/other/' . $id . '/x.nfo');
        }
        $this->exec("INSERT INTO nfo_titles (nfo_file_id, media_title_id, is_winner, tmdb_id, created_at, updated_at) VALUES (12, 2, 1, 903, 'n', 'n')");
        $this->exec("INSERT INTO nfo_titles (nfo_file_id, media_title_id, is_winner, tmdb_id, tvdb_id, created_at, updated_at) VALUES (13, 3, 1, 903, 104, 'n', 'n')");

        $this->merged();

        self::assertSame([['title' => 'Nfo Show', 'tvdb_id' => null, 'tmdb_id' => null, 'imdb_id' => 'tt0000103']], $this->rows('SELECT title, tvdb_id, tmdb_id, imdb_id FROM media_titles WHERE id = 1'));
    }

    /**
     * A file's list of ids that stand in an address is read as no list when its JSON is malformed,
     * so the merge still runs, and the file's ids count as they would with no address at all.
     */
    public function testAMalformedListOfAddressIdsReadsAsNone(): void
    {
        $this->show('title, tvdb_id, tmdb_id, address_ids_json', "'Nfo Show', 103, 903, '[\"tvdb\"'");
        $this->exec("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES (2, '/other/2', 'series', 'n', 'n')");
        $this->file(12, 'series', '/other/2/x.nfo');
        $this->exec("INSERT INTO nfo_titles (nfo_file_id, media_title_id, is_winner, tmdb_id, address_ids_json, created_at, updated_at) VALUES (12, 2, 1, 903, '{', 'n', 'n')");

        $this->merged();

        self::assertSame([['title' => 'Nfo Show', 'tvdb_id' => 103, 'tmdb_id' => null]], $this->rows('SELECT title, tvdb_id, tmdb_id FROM media_titles WHERE id = 1'));
    }

    /** A collection is Radarr's, else TMDB's, else the file's set, and never Plex's by default. */
    public function testAFilesSetFillsACollectionOnlyWhereRadarrAndTmdbNameNone(): void
    {
        $this->file(1, 'movie', '/lib/Show (2019)/movie.nfo');
        $this->exec("INSERT INTO nfo_titles (nfo_file_id, media_title_id, is_winner, collection_title, created_at, updated_at) VALUES (1, 1, 1, 'File Set', 'n', 'n')");
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, collections_json, created_at, updated_at) VALUES (1, 2, 'plex', 'p', '[\"Plex List\"]', 'n', 'n')");
        self::assertSame('File Set', $this->mergedCollection());

        $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, collection, created_at, updated_at) VALUES (1, 4, 'themoviedb', '7', 'source_id', 'TMDB Set', 'n', 'n')");
        self::assertSame('TMDB Set', $this->mergedCollection());

        $this->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, collection, created_at, updated_at) VALUES (1, 1, 'radarr', 'Radarr Set', 'n', 'n')");
        self::assertSame('Radarr Set', $this->mergedCollection());
    }

    private function mergedCollection(): mixed
    {
        $this->merged();

        return $this->rows('SELECT collection FROM media_title_details')[0]['collection'] ?? null;
    }

    public function testAMoviesFileOfTheSameNumberIsNoRepeat(): void
    {
        $this->show('title, tmdb_id', "'Nfo Show', 903");
        $this->exec("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES (3, '/other/3', 'movie', 'n', 'n')");
        $this->file(13, 'movie', '/other/3/x.nfo');
        $this->exec("INSERT INTO nfo_titles (nfo_file_id, media_title_id, is_winner, tmdb_id, created_at, updated_at) VALUES (13, 3, 1, 903, 'n', 'n')");

        $this->merged();

        self::assertSame([['tmdb_id' => 903]], $this->rows('SELECT tmdb_id FROM media_titles WHERE id = 1'));
    }

    /** A file's id TMDB answered it holds nothing under fills nothing, and counts again once TMDB answers that it does. */
    public function testAnIdItsProviderHoldsNothingUnderFillsNothing(): void
    {
        $this->show('tvdb_id, tmdb_id, imdb_id', "103, 22, 'tt0000022'");
        $this->merged();
        $ids = fn(): array => $this->rows('SELECT tvdb_id, tmdb_id, imdb_id FROM media_titles');
        self::assertSame([['tvdb_id' => 103, 'tmdb_id' => 22, 'imdb_id' => 'tt0000022']], $ids(), 'Nobody was asked, which proves nothing.');

        $misses = new MetadataProviderConversionAbsenceRepository($this->main, $this->logger, $this->factory);
        // Plex's connection is none of a provider's, and TMDB's answer to the TheTVDB id says only that it converts to nothing.
        self::assertTrue($misses->record(2, ['series:tmdb:22'])->isSuccess());
        self::assertTrue($misses->record(4, ['series:tvdb:103', 'movie:tmdb:22', 'series:tmdb:22#1'])->isSuccess());
        $this->merged();
        self::assertSame([['tvdb_id' => 103, 'tmdb_id' => 22, 'imdb_id' => 'tt0000022']], $ids(), 'None of these is TMDB\'s answer to the id.');

        self::assertTrue($misses->record(4, ['series:tmdb:22'])->isSuccess());
        $explained = $this->service()->explain(1)->getValue();
        self::assertSame(['value' => null, 'source' => ''], $explained->fields['tmdb_id'] ?? null);
        $this->merged();
        self::assertSame([['tvdb_id' => 103, 'tmdb_id' => null, 'imdb_id' => 'tt0000022']], $ids(), 'The id the title took goes, and the others stay.');
        self::assertSame(0, $this->service()->mergeTitles([1])->getValue(), 'A second merge writes nothing.');

        self::assertTrue($misses->forget(4, ['series:tmdb:22'])->isSuccess());
        $this->merged();
        self::assertSame([['tvdb_id' => 103, 'tmdb_id' => 22, 'imdb_id' => 'tt0000022']], $ids());
    }

    /** An id another source names is that source's, whatever TMDB holds under it, and so is the folder's. */
    public function testAnIdItsProviderHoldsNothingUnderStaysWhereAnotherNamesIt(): void
    {
        $this->show('tmdb_id', '22');
        self::assertTrue(new MetadataProviderConversionAbsenceRepository($this->main, $this->logger, $this->factory)->record(4, ['series:tmdb:22'])->isSuccess());
        $this->exec("UPDATE media_titles SET title_path = '/lib/Show (2019) {tmdb-22}', tmdb_id = 22");
        $this->merged();
        self::assertSame([['tmdb_id' => 22]], $this->rows('SELECT tmdb_id FROM media_titles'));

        $this->exec("UPDATE media_titles SET title_path = '/lib/Show (2019)', tmdb_id = NULL");
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, tmdb_id, created_at, updated_at) VALUES (1, 2, 'plex', 't', 22, 'n', 'n')");
        $this->merged();
        self::assertSame([['tmdb_id' => 22]], $this->rows('SELECT tmdb_id FROM media_titles'));
    }

    /** A name that only numbers the episode gives way to a real one of any source, and stands where there is none. */
    public function testANameThatOnlyNumbersTheEpisodeGivesWayToARealOne(): void
    {
        $name = fn(): mixed => $this->rows('SELECT name FROM media_entries')[0]['name'] ?? null;
        $this->episode("'Folge 1', NULL, NULL, NULL");
        $this->merged();
        self::assertSame('Folge 1', $name(), 'It stands when there is no other.');

        $this->exec("INSERT INTO mediaserver_entries (media_entry_id, connection_id, service, remote_id, title, created_at, updated_at) VALUES (20, 2, 'plex', 'e', 'Pilot', 'n', 'n')");
        $this->merged();
        self::assertSame('Pilot', $name(), 'Plex ranks behind NFO files.');
        self::assertSame([1, 0, 1], [$this->service()->explain(1)->getValue()->names ?? null, $this->service()->explain(1)->getValue()->namesChanged ?? null, $this->service()->explain(1)->getValue()->namesMissing ?? null], 'Another source than the first names it.');

        $this->exec("INSERT INTO mediamanager_entries (media_entry_id, connection_id, service, title, created_at, updated_at) VALUES (20, 1, 'sonarr', 'Episode 1', 'n', 'n')");
        $this->merged();
        self::assertSame('Pilot', $name(), 'Sonarr\'s is no name either.');

        foreach (['Show - S01E01 - [HDTV-1080p]', 'Show Episode 1', '101'] as $none) {
            $this->exec("UPDATE mediaserver_entries SET title = '{$none}'");
            $this->merged();
            self::assertSame('Episode 1', $name(), $none . ' is what a server shows where it knows none.');
        }

        foreach (['Show', 'show', '0'] as $none) {
            $this->exec("UPDATE mediaserver_entries SET title = '{$none}'");
            $this->merged();
            self::assertSame('Episode 1', $name(), $none . ' names the series or nothing, not the episode.');
        }

        $this->exec("UPDATE mediaserver_entries SET title = '2009'");
        $this->merged();
        self::assertSame('2009', $name(), 'A number that is not the episode\'s own is a name, as Glee\'s 2009 is.');

        $this->exec("UPDATE mediamanager_entries SET title = 'Show'");
        $this->exec("UPDATE mediaserver_entries SET title = 'Pilot'");
        $this->merged();
        self::assertSame('Show', $name(), 'The series\' title is a pilot\'s name when the first source gives it.');
        $this->exec("UPDATE mediamanager_entries SET title = 'Episode 1'");

        $this->exec("UPDATE mediaserver_entries SET title = 'Episode 1'");
        $this->merged();
        self::assertSame('Episode 1', $name(), 'The first by order where every one numbers it.');

        $this->exec("UPDATE media_titles SET kind = 'album'");
        $this->exec("UPDATE mediaserver_entries SET title = 'Pilot'");
        $this->merged();
        self::assertSame('Episode 1', $name(), 'A track may be called that.');
    }

    /** A file that names another id than the manager's is of another work, so it gives no id of any kind. */
    public function testAnIdThatIsNotTheManagersTakesTheOthersAlong(): void
    {
        $this->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, tvdb_id, created_at, updated_at) VALUES (1, 1, 'sonarr', 103, 'n', 'n')");
        $this->show('tvdb_id, tmdb_id, imdb_id, tagline', "104, 22, 'tt0000022', 'A line.'");

        $this->merged();
        self::assertSame([['tvdb_id' => 103, 'tmdb_id' => null, 'imdb_id' => null]], $this->rows('SELECT tvdb_id, tmdb_id, imdb_id FROM media_titles'));
        self::assertSame([['tagline' => 'A line.']], $this->rows('SELECT tagline FROM media_title_details'));

        $this->exec('UPDATE nfo_titles SET tvdb_id = 103');
        $this->merged();
        self::assertSame([['tvdb_id' => 103, 'tmdb_id' => 22, 'imdb_id' => 'tt0000022']], $this->rows('SELECT tvdb_id, tmdb_id, imdb_id FROM media_titles'));
    }

    /** Where the manager gives no id of the kind, a file no media server agrees with gives none either. */
    public function testAnIdNoMediaServerAgreesWithTakesTheOthersAlong(): void
    {
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, tmdb_id, created_at, updated_at) VALUES (1, 2, 'plex', 't', 11, 'n', 'n')");
        $this->show('tmdb_id, imdb_id', "22, 'tt0000022'");

        $this->merged();
        self::assertSame([['tmdb_id' => 11, 'imdb_id' => null]], $this->rows('SELECT tmdb_id, imdb_id FROM media_titles'));
    }

    public function testACertificationOfAnotherCountryIsNotTheTitles(): void
    {
        $this->show('certifications_json', "'[{\"country\":\"Germany\",\"rating\":\"FSK 16\"}]'");
        $this->merged();
        self::assertSame([], $this->rows('SELECT 1 FROM media_title_details WHERE certification IS NOT NULL'));

        $this->exec("INSERT INTO media_title_metadata_choices (media_title_id, certification_country, chosen_at) VALUES (1, 'DE', 'n')");
        $this->merged();
        self::assertSame([['certification' => 'FSK 16']], $this->rows('SELECT certification FROM media_title_details'));
    }

    /** A block that joined no episode, as one whose numbers differ does, gives the merge nothing. */
    public function testABlockThatJoinedNoEpisodeGivesNothing(): void
    {
        $this->file(3, 'episode', '/lib/Show (2019)/Season 01/Show - S01E01.nfo');
        $this->exec("INSERT INTO nfo_entries (nfo_file_id, position, media_title_id, numbers_fit, volume_number, entry_number, title, created_at, updated_at) VALUES (3, 1, 1, 0, 1, 13, 'Finale', 'n', 'n')");

        $this->merged();

        self::assertSame([['name' => null]], $this->rows('SELECT name FROM media_entries'));
    }

    /** With no library path reading, rows that are still there give nothing and cost no join. */
    public function testAnInstallThatReadsNoNfoFileMergesAsIfThereWereNone(): void
    {
        $this->show('title, tagline', "'Lanternfish', 'A line.'");
        $this->episode("'Pilot', NULL, NULL, NULL");

        self::assertSame(0, $this->service(reads: false)->mergeTitles([1])->getValue());
        self::assertSame([['title' => 'Show']], $this->rows('SELECT title FROM media_titles'));
    }

    public function testTheFirstSourceOfATitleMayBeItsNfoFile(): void
    {
        $this->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, title, created_at, updated_at) VALUES (1, 1, 'sonarr', 'Sonarr Show', 'n', 'n')");
        $this->show('title', "'Nfo Show'");
        $this->exec("INSERT INTO media_title_metadata_choices (media_title_id, first_source, chosen_at) VALUES (1, 'nfo', 'n')");

        $this->merged();

        self::assertSame([['title' => 'Nfo Show', 'first_source' => 'nfo']], $this->rows('SELECT title, first_source FROM media_titles JOIN media_title_details ON media_title_id = id'));
    }

    /** A person's match of a provider stands, whatever a file names. */
    public function testAFileNeverOutvotesTheRecordAPersonConfirmed(): void
    {
        $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, title, tmdb_id, created_at, updated_at) VALUES (1, 4, 'themoviedb', '5', 'user', 'Confirmed', 5, 'n', 'n')");
        $this->show('tagline, tmdb_id, imdb_id', "'A line.', 6, 'tt0000006'");

        $this->merged();

        self::assertSame([['tmdb_id' => 5, 'imdb_id' => null]], $this->rows('SELECT tmdb_id, imdb_id FROM media_titles'));
        self::assertSame([['tagline' => 'A line.']], $this->rows('SELECT tagline FROM media_title_details'));
        self::assertSame(1, $this->rows('SELECT EXISTS (SELECT 1 FROM media_title_id_conflicts c WHERE c.media_title_id = nfo_titles.media_title_id AND c.connection_id = 0) AS id_conflict FROM nfo_titles')[0]['id_conflict'] ?? null, 'ID Conflict says so.');
    }

    /** A record another source's id led to names the title, and one the file's own id led to does not. */
    public function testAFileNeverOutvotesTheRecordAnotherSourcesIdLedTo(): void
    {
        $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, match_source, match_scheme, tmdb_id, created_at, updated_at) VALUES (1, 4, 'themoviedb', '5', 'converted_id', 'plex', 'imdb', 5, 'n', 'n')");
        $this->show('tmdb_id', '6');

        $this->merged();
        self::assertSame([['tmdb_id' => 5]], $this->rows('SELECT tmdb_id FROM media_titles'));

        $this->exec("UPDATE metadataprovider_titles SET match_source = 'nfo', match_kind = 'source_id', provider_id = '6', tmdb_id = 6");
        $this->merged();
        self::assertSame([['tmdb_id' => 6]], $this->rows('SELECT tmdb_id FROM media_titles'));
    }

    /** An id a file gave goes once the file gives none, though nothing of the file changed. */
    public function testAnIdAFileGaveGoesOnceASourceContradictsTheFile(): void
    {
        $this->show('tvdb_id, tmdb_id, imdb_id, tvmaze_id', "104, 22, 'tt0000022', 33");
        $this->merged();
        self::assertSame([['tvdb_id' => 104, 'tmdb_id' => 22, 'imdb_id' => 'tt0000022', 'tvmaze_id' => 33]], $this->rows('SELECT tvdb_id, tmdb_id, imdb_id, tvmaze_id FROM media_titles'));

        $this->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, tvdb_id, created_at, updated_at) VALUES (1, 1, 'sonarr', 103, 'n', 'n')");
        $this->merged();
        self::assertSame([['tvdb_id' => 103, 'tmdb_id' => null, 'imdb_id' => null, 'tvmaze_id' => null]], $this->rows('SELECT tvdb_id, tmdb_id, imdb_id, tvmaze_id FROM media_titles'));
        self::assertSame(0, $this->service()->mergeTitles([1])->getValue(), 'A second merge writes nothing.');
    }

    /** A title whose folder came to name another id keeps the folder's, and one the file had given goes. */
    public function testATitleKeepsItsFoldersIdOverItsFiles(): void
    {
        $this->show('tvdb_id, tmdb_id, imdb_id', "104, 22, 'tt0000022'");
        $this->merged();
        $this->exec("UPDATE media_titles SET title_path = '/lib/Show (2019) {tmdb-21}'");

        $this->merged();

        self::assertSame([['tvdb_id' => null, 'tmdb_id' => 21, 'imdb_id' => null]], $this->rows('SELECT tvdb_id, tmdb_id, imdb_id FROM media_titles'));
        self::assertSame(0, $this->service()->mergeTitles([1])->getValue(), 'A second merge writes nothing.');
    }

    /** The provider's row stands on the file's id, so its answer to the folder's was that it holds nothing. */
    public function testAFoldersIdThatLeadsNowhereLeadsOnToTheFile(): void
    {
        $this->exec("UPDATE media_titles SET title_path = '/lib/Show (2019) {tmdb-21}', tmdb_id = 21");
        $this->show('tmdb_id, imdb_id', "22, 'tt0000022'");
        $this->merged();
        self::assertSame([['tmdb_id' => 21, 'imdb_id' => null]], $this->rows('SELECT tmdb_id, imdb_id FROM media_titles'), 'Nobody was asked yet.');

        $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, match_source, match_scheme, tmdb_id, fetched_at, created_at, updated_at) VALUES (1, 4, 'themoviedb', '22', 'source_id', 'nfo', 'tmdb', 22, 'n', 'n', 'n')");
        $this->merged();
        self::assertSame([['tmdb_id' => 22, 'imdb_id' => 'tt0000022']], $this->rows('SELECT tmdb_id, imdb_id FROM media_titles'));

        $this->exec("UPDATE metadataprovider_titles SET match_source = 'folder', match_kind = 'folder_id', provider_id = '21', tmdb_id = 21");
        $this->merged();
        self::assertSame([['tmdb_id' => 21, 'imdb_id' => null]], $this->rows('SELECT tmdb_id, imdb_id FROM media_titles'), 'The provider holds the folder\'s id again.');
    }

    /** A file copied to another title's folder names that title's work, and TVmaze's id is no exception. */
    public function testAFileThatSharesAnIdWithAnotherTitlesGivesNoTvmazeId(): void
    {
        $this->show('tvdb_id, tvmaze_id', '103, 33');
        $this->exec("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES (2, '/other/2', 'series', 'n', 'n')");
        $this->file(12, 'series', '/other/2/tvshow.nfo');
        $this->exec("INSERT INTO nfo_titles (nfo_file_id, media_title_id, is_winner, tvdb_id, tvmaze_id, created_at, updated_at) VALUES (12, 2, 1, 103, 33, 'n', 'n')");

        $this->merged();

        self::assertSame([['tvdb_id' => null, 'tvmaze_id' => null]], $this->rows('SELECT tvdb_id, tvmaze_id FROM media_titles WHERE id = 1'));
    }

    /** A provider's record that credits nobody leaves the file's people where they are. */
    public function testAProviderThatCreditsNobodyLeavesTheFilesPeople(): void
    {
        $this->show('people_json', "'{\"actor\":[{\"name\":\"Ada Reed\"}]}'");
        $this->owe();
        $this->repaid();

        $people = new PeopleRepository($this->main, $this->factory, $this->logger);
        self::assertTrue($people->replaceProviderTitlePeople(1, 4, [], self::NOW)->isSuccess());
        self::assertSame(['actor Ada Reed '], $this->credits());

        $credit = ['name' => 'Tmdb Actor', 'role_kind' => 'actor', 'character_name' => '', 'provider_person_id' => '1', 'provider_photo_path' => ''];
        self::assertTrue($people->replaceProviderTitlePeople(1, 4, [$credit], self::NOW)->isSuccess());
        self::assertSame(['actor Tmdb Actor '], $this->credits());
    }

    /**
     * Radarr sends a rating of 0 for a film nobody rated on IMDb or TMDB, and on the live server 0 stood in
     * the place of the NFO file's 7.0. Neither site rates below 1, so their 0 is none and the next source
     * fills it. A Rotten Tomatoes score of 0 percent is a score, so it stays.
     */
    public function testAnImdbOrTmdbRatingOfZeroIsNone(): void
    {
        $this->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, title, rating_imdb, rating_tmdb, rating_rt_critic, created_at, updated_at)
            VALUES (1, 1, 'radarr', 'Radarr Film', 0, 0.0, 0, 'n', 'n')");
        $this->show('rating_tmdb, rating_rt_critic', '7.0, 55');

        $this->merged();

        self::assertSame([['rating_imdb' => null, 'rating_tmdb' => 7.0, 'rating_rt_critic' => 0]], $this->rows('SELECT rating_imdb, rating_tmdb, rating_rt_critic FROM media_title_details'));
    }

    /** A series' status is in the words of a series. */
    public function testAStatusIsInTheWordsOfTheTitlesKind(): void
    {
        $this->show('status', "'In Production'");
        $this->merged();
        self::assertSame([['status' => 'upcoming']], $this->rows('SELECT status FROM media_title_details'));
    }

    /** The folder's name is the last thing a file is held against, so a file that disagrees never moves the title to another work. */
    public function testAFileThatDisagreesWithItsFoldersNameGivesNoneOfItsIds(): void
    {
        $this->exec("UPDATE media_titles SET title_path = '/lib/Show (2019) {tvdb-7} {imdb-tt0000007}', tvdb_id = 7, tmdb_id = 70, imdb_id = 'tt0000007'");
        $this->show('title, tvdb_id, tmdb_id, imdb_id', "'Lanternfish', 8, 80, 'tt0000007'");
        $ids = fn(): array => $this->rows('SELECT title, tvdb_id, tmdb_id, imdb_id FROM media_titles');

        $this->merged();
        self::assertSame([['title' => 'Lanternfish', 'tvdb_id' => 7, 'tmdb_id' => 70, 'imdb_id' => 'tt0000007']], $ids(), 'Its other values still count.');

        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, tvdb_id, created_at, updated_at) VALUES (1, 2, 'plex', 't', 8, 'n', 'n')");
        $this->merged();
        self::assertSame([['title' => 'Lanternfish', 'tvdb_id' => 8, 'tmdb_id' => 80, 'imdb_id' => 'tt0000007']], $ids(), 'A server that names the file\'s id outranks the folder.');
    }

    public function testAMergeKeepsWhetherTheFileDisagreesOnAnId(): void
    {
        $this->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, tvdb_id, created_at, updated_at) VALUES (1, 1, 'sonarr', 7, 'n', 'n')");
        $this->show('tvdb_id', '8');
        $flag = fn(): mixed => $this->rows('SELECT EXISTS (SELECT 1 FROM media_title_id_conflicts c WHERE c.media_title_id = nfo_titles.media_title_id AND c.connection_id = 0) AS id_conflict FROM nfo_titles')[0]['id_conflict'] ?? null;

        self::assertTrue($this->service(reads: false)->mergeTitles([1])->isSuccess());
        self::assertSame(0, $flag(), 'No path reads the file.');
        self::assertTrue($this->service()->mergeTitles([1])->isSuccess());
        self::assertSame(1, $flag());

        $this->exec('UPDATE mediamanager_titles SET tvdb_id = 8');
        self::assertTrue($this->service()->mergeTitles([1])->isSuccess());
        self::assertSame(0, $flag());
    }

    /** The Metadata Choices dialog previews a merge, which reads the file as the merge does. */
    public function testAnExplainedMergeNamesTheFile(): void
    {
        $this->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, title, tvdb_id, created_at, updated_at) VALUES (1, 1, 'sonarr', 'Sonarr Show', 103, 'n', 'n')");
        $this->show('title, status, tvdb_id, imdb_id', "'Nfo Show', 'Returning Series', 104, 'tt0000022'");
        $this->episode("'Pilot', '2019-01-06', 2640.0, 3");

        $explained = $this->service()->explain(1)->getValue();

        self::assertInstanceOf(MergeExplanation::class, $explained);
        self::assertSame([['value' => 'Sonarr Show', 'source' => 'servarr'], ['value' => 'continuing', 'source' => 'nfo']], [$explained->fields['title'], $explained->fields['status']]);
        self::assertSame('', $explained->fields['imdb_id']['source'], 'The file gives another TheTVDB id than Sonarr.');
        self::assertContains('nfo', $explained->held);
        self::assertSame(['nfo' => 1], $explained->namesFrom);
    }

    /** A file Tabularr wrote comes last while its bytes are the ones written. */
    public function testAFileTabularrWroteComesLast(): void
    {
        $this->file(1, 'series', '/lib/Show (2019)/tvshow.nfo');
        $this->exec("INSERT INTO nfo_titles (nfo_file_id, media_title_id, is_winner, title, created_at, updated_at) VALUES (1, 1, 1, 'Nfo Show', 'n', 'n')");
        $this->episode("'Pilot', NULL, NULL, NULL");
        $this->exec("UPDATE nfo_files SET written_hash = x'AA', content_hash = x'AA'");

        $this->joined();
        $this->merged();
        self::assertSame([['title' => 'Show']], $this->rows('SELECT title FROM media_titles'), 'A title with a name keeps it.');
        self::assertSame([['name' => 'Pilot']], $this->rows('SELECT name FROM media_entries'));
        $this->exec("INSERT INTO mediamanager_entries (media_entry_id, connection_id, service, title, created_at, updated_at) SELECT id, 1, 'sonarr', 'Sonarr Pilot', 'n', 'n' FROM media_entries");
        $this->merged();
        self::assertSame([['name' => 'Sonarr Pilot']], $this->rows('SELECT name FROM media_entries'));
        $this->exec('DELETE FROM mediamanager_entries');
        self::assertSame(['["written"]'], array_column($this->rows('SELECT DISTINCT status_json FROM nfo_files'), 'status_json'));

        $this->exec("UPDATE nfo_files SET content_hash = x'BB'");
        $this->joined();
        $this->merged();
        self::assertSame([['title' => 'Nfo Show']], $this->rows('SELECT title FROM media_titles'), 'A file somebody edited since is theirs.');
        self::assertSame([['name' => 'Pilot']], $this->rows('SELECT name FROM media_entries'));
    }

    /** The people fill a title nobody else credits, and go when their file does. Its other names find the title. */
    public function testTheFilesPeopleAndNamesComeAndGoWithIt(): void
    {
        $this->show('title, original_title, english_title, people_json', "'Lanternfish', 'Chochin', 'Lantern Fish', '{\"actor\":[{\"name\":\"Ada Reed\",\"role\":\"Mara\"},{\"name\":\"Ben Ito\"}],\"director\":[{\"name\":\"Ada Reed\"}],\"crew\":[{\"name\":\"Cy\",\"role\":\"Editing\"}]}'");
        $this->owe();

        $this->repaid();
        self::assertSame(['actor Ada Reed Mara', 'actor Ben Ito ', 'crew Cy ', 'director Ada Reed '], $this->credits());
        self::assertSame(['Editing'], array_column($this->rows("SELECT credit_detail FROM media_title_people WHERE role_kind = 'crew'"), 'credit_detail'));
        self::assertSame(['alternate Lantern Fish', 'original Chochin'], $this->names());

        $before = $this->rows('SELECT id FROM media_title_people');
        $this->owe();
        $this->repaid();
        self::assertSame($before, $this->rows('SELECT id FROM media_title_people'), 'Credits that match are not written again.');

        $this->exec('DELETE FROM nfo_titles');
        $this->owe();
        $this->repaid();
        self::assertSame([], $this->credits());
        self::assertSame([], $this->names());
        self::assertSame([], $this->rows('SELECT name FROM people'), 'A person only the file named goes with it.');
    }

    /** A season's row holds what its two files say together, and follows them. */
    public function testASeasonsFilesSpeakTogether(): void
    {
        $this->show('title', "'Lanternfish'");
        $seasons = fn(): array => $this->rows('SELECT role_kind, season_title, season_summary_id FROM nfo_volumes WHERE speaks = 1');
        $this->season('season', 'Season 1', 2);
        $this->joined();
        self::assertSame([['role_kind' => 'season', 'season_title' => 'Season 1', 'season_summary_id' => 2]], $seasons());

        $this->season('series', 'Book One', 4);
        $this->joined();
        self::assertSame([['role_kind' => 'series', 'season_title' => 'Book One', 'season_summary_id' => 2]], $seasons(), 'A name comes from tvshow.nfo first, and a plot from season.nfo.');
        $this->joined();
        self::assertSame(1, $this->db->querySingle('SELECT COUNT(*) FROM nfo_volumes WHERE speaks = 1'));

        $this->exec("UPDATE nfo_volumes SET title = NULL WHERE role_kind = 'series'");
        $this->exec("UPDATE nfo_volumes SET summary_id = NULL WHERE role_kind = 'season'");
        $this->joined();
        self::assertSame([['role_kind' => 'series', 'season_title' => 'Season 1', 'season_summary_id' => 4]], $seasons(), 'Each stands in for what the other leaves out.');

        $this->exec("UPDATE nfo_files SET deleted_at = 'n' WHERE id = 1");
        $this->joined();
        self::assertSame([['role_kind' => 'season', 'season_title' => 'Season 1', 'season_summary_id' => null]], $seasons());
        $this->exec("UPDATE nfo_files SET deleted_at = 'n' WHERE id = 2");
        $this->joined();
        self::assertSame([], $seasons());
    }

    /** The people of an episode's file fill the episode, leave with it, and follow it to another one. */
    public function testTheFilesPeopleFillAnEpisodeThatHasNone(): void
    {
        $this->episode("'Pilot', NULL, NULL, NULL");
        $this->exec("UPDATE nfo_entries SET people_json = '{\"actor\":[{\"name\":\"Ada Reed\",\"role\":\"Mara\",\"guest\":true},{\"name\":\"ADA REED\"}],\"director\":[{\"name\":\"Ben Ito\"}],"
            . "\"producer\":[{\"name\":\"Di Ma\",\"role\":\"Executive\"}],\"crew\":[{\"name\":\"Cy Vale\",\"role\":\"Editing\"},{\"name\":\"Cy Vale\",\"role\":\"Camera\"},{\"name\":\"Cy Vale\",\"role\":\"Editing\"},{\"name\":\" \"}]}'");
        $this->exec("INSERT INTO nfo_entries (nfo_file_id, position, media_title_id, media_entry_id, numbers_fit, is_winner, people_json, created_at, updated_at) SELECT nfo_file_id, 9, 1, 20, 1, 0, '{\"actor\":[{\"name\":\"Nobody\"}]}', 'n', 'n' FROM nfo_entries LIMIT 1");
        $this->owe();
        $changes = new ChangedRows();
        $this->repaid($changes);
        $all = ['actor Ada Reed Mara', 'crew Cy Vale Editing, Camera', 'director Ben Ito ', 'producer Di Ma '];
        self::assertSame($all, $this->entryCredits());
        self::assertSame([], $this->credits(), 'They are the episode\'s alone.');
        self::assertSame([20], $changes->entryIds());

        $before = $this->rows('SELECT id FROM media_entry_people');
        $this->owe();
        $changes = new ChangedRows();
        $this->repaid($changes);
        self::assertSame($before, $this->rows('SELECT id FROM media_entry_people'), 'The same people are not written again.');
        self::assertSame([], $changes->entryIds());

        $this->exec("UPDATE nfo_entries SET people_json = '{\"director\":[{\"name\":\"Ben Ito\"}]}' WHERE is_winner = 1");
        $this->owe();
        $changes = new ChangedRows();
        $this->repaid($changes);
        self::assertSame(['director Ben Ito '], $this->entryCredits());
        self::assertSame([20], $changes->entryIds(), 'Its people alone changed.');
        self::assertSame(['Ben Ito'], array_column($this->rows('SELECT name FROM people'), 'name'), 'A person only the file named goes with it.');

        $this->exec('DELETE FROM nfo_entries');
        $this->owe();
        $this->repaid();
        self::assertSame([], $this->entryCredits(), 'A series no file speaks of any more gives them back.');
        self::assertSame([], $this->rows('SELECT name FROM people'));
    }

    /** Episodes whose files hold more people than one compare and one transaction take are all written, and none twice. */
    public function testManyEpisodesWithManyPeopleAreAllWritten(): void
    {
        $this->file(3, 'episode', '/lib/Show (2019)/Season 01/Show - S01E01.nfo');
        $people = static fn(int $id): string => '{"actor":[' . implode(',', array_map(static fn(int $n): string => '{"name":"Person ' . $n . '","role":"' . str_repeat('R', 300) . $id . '"}', range(1, 90))) . ']}';
        for ($id = 21; $id < 321; $id++) {
            $this->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES ({$id}, 10, 1, {$id}, 'n', 'n')");
            $this->exec("INSERT INTO nfo_entries (nfo_file_id, position, media_title_id, media_entry_id, numbers_fit, is_winner, people_json, created_at, updated_at) VALUES (3, {$id}, 1, {$id}, 1, 1, '" . $people($id) . "', 'n', 'n')");
        }
        $this->owe();
        $changes = new ChangedRows();
        $this->repaid($changes);
        self::assertSame(300 * 90, $this->db->querySingle('SELECT COUNT(*) FROM media_entry_people'));
        self::assertCount(300, $changes->entryIds());
        self::assertSame(90, $this->db->querySingle('SELECT COUNT(*) FROM people'));

        $this->exec('DELETE FROM nfo_entries WHERE media_entry_id % 2 = 0');
        $this->owe();
        $changes = new ChangedRows();
        $this->repaid($changes);
        self::assertSame(150 * 90, $this->db->querySingle('SELECT COUNT(*) FROM media_entry_people'));
        self::assertCount(150, $changes->entryIds());
    }

    public function testTheFilesPeopleNeverReplaceAnEpisodesOwn(): void
    {
        $this->exec("INSERT INTO people (id, name, created_at, updated_at) VALUES (1, 'Server Actor', 'n', 'n')");
        $this->exec("INSERT INTO media_entry_people (media_entry_id, person_id, role_kind, created_at, updated_at) VALUES (20, 1, 'actor', 'n', 'n')");
        $this->episode("'Pilot', NULL, NULL, NULL");
        $this->exec("UPDATE nfo_entries SET people_json = '{\"actor\":[{\"name\":\"Ada Reed\"}]}'");
        $this->owe();
        $this->repaid();
        self::assertSame(['actor Server Actor '], $this->entryCredits());

        $this->exec('DELETE FROM media_entry_people');
        $this->owe();
        $this->repaid();
        self::assertSame(['actor Ada Reed '], $this->entryCredits(), 'The file fills in once nothing else credits the episode.');
        $this->exec("INSERT INTO media_entry_people (media_entry_id, person_id, role_kind, created_at, updated_at) VALUES (20, 1, 'actor', 'n', 'n')");
        $this->owe();
        $this->repaid();
        self::assertSame(['actor Server Actor '], $this->entryCredits(), 'It goes once something does.');
    }

    /** @return list<string> */
    private function entryCredits(): array
    {
        return array_map(RowCast::string(...), array_column($this->rows("SELECT mep.role_kind || ' ' || p.name || ' ' || COALESCE(mep.credit_detail, '') AS line FROM media_entry_people mep JOIN people p ON p.id = mep.person_id WHERE mep.media_entry_id = 20 ORDER BY mep.role_kind, mep.sort_order"), 'line'));
    }

    public function testTheFilesPeopleNeverReplaceAnotherSources(): void
    {
        $this->exec("INSERT INTO people (id, name, created_at, updated_at) VALUES (1, 'Plex Actor', 'n', 'n')");
        $this->exec("INSERT INTO media_title_people (media_title_id, person_id, role_kind, created_at, updated_at) VALUES (1, 1, 'actor', 'n', 'n')");
        $this->show('people_json', "'{\"actor\":[{\"name\":\"Ada Reed\"}]}'");
        $this->owe();

        $this->repaid();
        self::assertSame(['actor Plex Actor '], $this->credits());

        $people = new PeopleRepository($this->main, $this->factory, $this->logger);
        $this->exec('DELETE FROM media_title_people');
        $this->owe();
        $this->repaid();
        self::assertSame(['actor Ada Reed '], $this->credits(), 'The file fills in once Plex credits nobody.');
        self::assertSame(['credits' => 0, 'people' => 0], $people->deleteExpiredProviderCredits('2099-01-01 00:00:00', 100)->getValue(), 'A provider\'s expiry is not the file\'s.');

        $people->replaceTitlePeople(1, [['person_id' => 1, 'role_kind' => 'actor', 'character_name' => null, 'sort_order' => 0]], self::NOW)->log(new ResultHandler($this->logger));
        self::assertSame(['actor Plex Actor '], $this->credits(), 'Plex replaces the file\'s.');
    }

    /** @return list<string> */
    private function credits(): array
    {
        return array_map(RowCast::string(...), array_column($this->rows("SELECT mtp.role_kind || ' ' || p.name || ' ' || COALESCE(mtp.character_name, '') AS line FROM media_title_people mtp JOIN people p ON p.id = mtp.person_id ORDER BY mtp.role_kind, mtp.sort_order"), 'line'));
    }

    /** @return list<string> */
    private function names(): array
    {
        return array_map(RowCast::string(...), array_column($this->rows("SELECT kind || ' ' || name AS line FROM media_title_names ORDER BY kind"), 'line'));
    }

    private function show(string $columns, string $values): void
    {
        $this->file(1, 'series', '/lib/Show (2019)/tvshow.nfo');
        $this->exec("INSERT INTO nfo_titles (nfo_file_id, media_title_id, is_winner, $columns, created_at, updated_at) VALUES (1, 1, 1, $values, 'n', 'n')");
    }

    private function season(string $role, string $title, int $summaryId): void
    {
        $file = $role === 'series' ? 1 : 2;
        if ($role === 'season') {
            $this->file(2, 'season', '/lib/Show (2019)/Season 01/season.nfo');
        }
        $this->exec("INSERT INTO nfo_volumes (nfo_file_id, media_title_id, role_kind, volume_number, is_winner, title, summary_id, created_at, updated_at) VALUES ($file, 1, '$role', 1, 1, '$title', $summaryId, 'n', 'n')");
    }

    /** @param string $values title, date, seconds, and summary */
    private function episode(string $values): void
    {
        $this->file(3, 'episode', '/lib/Show (2019)/Season 01/Show - S01E01.nfo');
        $this->exec("INSERT INTO nfo_entries (nfo_file_id, position, media_title_id, media_entry_id, numbers_fit, is_winner, volume_number, entry_number, title, release_date, duration, summary_id, created_at, updated_at) VALUES (3, 1, 1, 20, 1, 1, 1, 1, $values, 'n', 'n')");
    }

    private function file(int $id, string $role, string $path): void
    {
        $this->exec("INSERT INTO nfo_files (id, file_path, role_kind, media_title_id, file_size, file_mtime, state_kind, created_at, updated_at) VALUES ($id, '$path', '$role', 1, 1, 1, 'read', 'n', 'n')");
    }

    private function joined(): void
    {
        $owed = new MediaTitleOwedMergeRepository($this->main, $this->logger, $this->factory, new OwedWorkLedger($this->main, $this->logger, $this->factory));
        self::assertTrue(new NfoJoin($this->main, $this->logger, $this->factory, $owed)->chooseWinnersAfter(new NfoLostValues([1], [20]))->isSuccess());
    }

    private function merged(): void
    {
        $merged = $this->service()->mergeTitles([1]);
        self::assertTrue($merged->isSuccess(), $merged->getMessage());
    }

    private function owe(): void
    {
        self::assertTrue(new MediaTitleOwedMergeRepository($this->main, $this->logger, $this->factory, new OwedWorkLedger($this->main, $this->logger, $this->factory))->owe([1])->isSuccess());
    }

    private function repaid(?ChangedRows $changes = null): void
    {
        $names = new NfoTitlePeopleAndNames(
            $this->main,
            $this->logger,
            $this->factory,
            new PeopleRepository($this->main, $this->factory, $this->logger),
            new TitleNameRepository($this->main, $this->logger, $this->factory),
            $this->transaction,
        );
        $repaid = new MediaTitleOwedMerges(new MediaTitleOwedMergeRepository($this->main, $this->logger, $this->factory, new OwedWorkLedger($this->main, $this->logger, $this->factory)), $this->service(), $names)->repay(changes: $changes);
        self::assertTrue($repaid->isSuccess(), $repaid->getMessage());
        self::assertSame([], $this->rows('SELECT * FROM owed_title_merges'));
    }

    private function service(bool $reads = true): MetadataMergeService
    {
        $settings = self::createStub(AppSettingsRepository::class);
        $settings->method('getByKey')->willReturn(Result::successWithArray([]));
        $config = self::createStub(Config::class);
        $config->method('settingString')->willReturnCallback(static fn(string $key): string => $key === 'metadata.certification_country' ? 'US' : 'en-US');

        return new MetadataMergeService(
            $this->main,
            $this->factory,
            new MetadataSourcePrecedence($settings, new ResultHandler($this->logger)),
            new ResultHandler($this->logger),
            $this->logger,
            titleParser: new TitleMetadataParser($this->logger, self::createStub(LibraryRegistry::class)),
            choices: new MetadataChoiceResolver(new TitleMetadataChoiceRepository($this->main, $this->logger, $this->factory), $config, new LibraryPathChoices(FixedLibraryRegistry::withPaths([]))),
            nfoSource: new NfoSource($libraries = FixedLibraryRegistry::of([new Library('lib', 'Lib', '', [new LibraryPath('/lib', 'series', 1, null, false, readNfo: $reads)])]), $this->main, $this->logger, $this->factory, new ResultHandler($this->logger)),
            nfoIdConflicts: new NfoIdConflictFlags(
                $this->main,
                new NfoIdSources(
                    // Every path is read here, so the merge alone keeps an install that reads none out.
                    new NfoTitleIdRepository($this->main, $reads ? $libraries : FixedLibraryRegistry::of([new Library('lib', 'Lib', '', [new LibraryPath('/lib', 'series', 1, null, false, readNfo: true)])]), $this->logger, $this->factory),
                    new MetadataProviderSourceIdRepository($this->main, $this->logger, $this->factory),
                    new MetadataSourcePrecedence($settings, new ResultHandler($this->logger)),
                    new NfoRecordIds($this->main, $this->logger, $this->factory),
                ),
                new NfoAlbumIdConflicts($this->main, $this->logger, $this->factory),
                $this->logger,
                $this->factory,
            ),
            nfoUnheldIds: new NfoUnheldIds(
                new MetadataProviderConversionAbsenceRepository($this->main, $this->logger, $this->factory),
                new NfoTitleIdRepository($this->main, $libraries, $this->logger, $this->factory),
                new MediaTitleOwedMergeRepository($this->main, $this->logger, $this->factory, new OwedWorkLedger($this->main, $this->logger, $this->factory)),
                new MetadataProviderTitlesRegistry([FakeMetadataProviderTitles::TYPE => new FakeMetadataProviderTitles()]),
            ),
        );
    }
}
