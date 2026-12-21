<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Merge;

use App\Config\AppSettingsRepository;
use App\Config\Registry\LibraryRegistry;
use App\Core\Database\SharedStrings;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Merge\MetadataMergeService;
use App\Library\Merge\MetadataSourcePrecedence;
use App\Library\Scanner\TitleMetadataParser;
use Tests\Support\Database\EpisodeMapRows;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * The summary, tagline, original title, countries, and collection the merge picks for a title,
 * and the summary it picks for a season and an episode.
 */
final class MetadataMergeTextsTest extends LibraryMutationDatabaseTest
{
    private const string NOW = '2026-11-24 12:00:00';
    private const string TITLE_COLUMNS = 'SELECT (SELECT value FROM shared_strings WHERE id = d.summary_id) AS summary, d.tagline, d.original_title, d.countries_json, d.collection FROM media_title_details d WHERE d.media_title_id = 1';

    protected function setUp(): void
    {
        parent::setUp();
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES
            (1, 'radarr-1', 'Radarr', 'radarr'), (2, 'plex-1', 'Plex', 'plex'), (3, 'jellyfin-1', 'Jellyfin', 'jellyfin'), (4, 'tmdb-1', 'TMDB', 'themoviedb'), (5, 'tvdb-1', 'TheTVDB', 'thetvdb')");
        $this->exec("INSERT INTO media_titles (id, title_path, title, kind, created_at, updated_at) VALUES (1, '/lib/Film', 'Film', 'movie', '" . self::NOW . "', '" . self::NOW . "')");
        foreach ([1 => 'The manager tells it.', 2 => 'Plex tells it.', 3 => 'Jellyfin tells it.'] as $id => $text) {
            $this->exec("INSERT INTO shared_strings (id, kind, hash, value) VALUES ($id, " . SharedStrings::KIND_OVERVIEW . ', ' . SharedStrings::hash($text) . ", '$text')");
        }
    }

    public function testEachFieldTakesTheFirstSourceThatHoldsIt(): void
    {
        $this->manager('summary_id, original_title', "1, 'Le Film'");
        $this->server(2, 'plex', 'summary_id, tagline, original_title, collections_json', "2, 'One night.', 'Film Plex', '[\"Night Collection\",\"Christmas\"]'");
        $orders = ['collection' => ['servarr', 'plex']];
        $this->server(3, 'jellyfin', 'summary_id, tagline', "3, 'Another line.'");
        $this->provider(4, 'themoviedb', "'TMDB Original', '[\"FR\",\"BE\"]'");

        self::assertSame(1, $this->merge($orders)->getValue());

        self::assertSame([['summary' => 'The manager tells it.', 'tagline' => 'One night.', 'original_title' => 'Le Film', 'countries_json' => '["FR","BE"]', 'collection' => 'Night Collection']], $this->rows(self::TITLE_COLUMNS));
        self::assertSame(0, $this->merge($orders)->getValue(), 'A second merge of the same rows writes nothing.');
    }

    /** A provider's plot and tagline fill a title no source ranked above it tells of. */
    public function testAProvidersPlotAndTaglineRankAsItsOtherFieldsDo(): void
    {
        $this->providerText();
        $this->provider(4, 'themoviedb', 'NULL, NULL');
        $this->provider(5, 'thetvdb', 'NULL, NULL');
        $this->exec("UPDATE metadataprovider_titles SET summary_id = CASE service WHEN 'themoviedb' THEN 4 ELSE 5 END, tagline = CASE service WHEN 'themoviedb' THEN 'TMDB line.' END");

        $this->merge()->log(new ResultHandler($this->logger));
        self::assertSame([['summary' => 'TheTVDB tells it.', 'tagline' => 'TMDB line.', 'original_title' => null, 'countries_json' => null, 'collection' => null]], $this->rows(self::TITLE_COLUMNS), 'TheTVDB ranks ahead of TMDB and holds no tagline.');

        $this->server(2, 'plex', 'summary_id', '2');
        $this->merge()->log(new ResultHandler($this->logger));
        self::assertSame([['summary_id' => 2, 'tagline' => 'TMDB line.']], $this->rows('SELECT summary_id, tagline FROM media_title_details'));

        $this->exec('DELETE FROM mediaserver_titles');
        $this->exec('UPDATE metadataprovider_titles SET summary_id = NULL');
        $this->merge()->log(new ResultHandler($this->logger));
        self::assertSame([['summary_id' => null]], $this->rows('SELECT summary_id FROM media_title_details'));
    }

    /** A movie's collection is Radarr's, else TMDB's, and a media server's only where an order uses it. */
    public function testAMoviesCollectionIsRadarrsThenTmdbs(): void
    {
        $this->server(2, 'plex', 'collections_json', "'[\"Trending\"]'");
        $this->merge()->log(new ResultHandler($this->logger));
        self::assertNull($this->collection(), 'By default no media server gives one.');

        $this->provider(4, 'themoviedb', 'NULL, NULL', 'search');
        $this->exec("UPDATE metadataprovider_titles SET collection = 'Film Collection'");
        $this->merge()->log(new ResultHandler($this->logger));
        self::assertSame('Film Collection', $this->collection(), 'A collection names no work, so an unconfirmed match gives it.');

        $this->manager('collection', "'The Films'");
        $this->merge()->log(new ResultHandler($this->logger));
        self::assertSame('The Films', $this->collection());

        $this->merge(['collection' => ['plex', 'servarr', 'themoviedb']])->log(new ResultHandler($this->logger));
        self::assertSame('Trending', $this->collection());

        $this->merge(['collection' => ['themoviedb', '-', 'servarr', 'plex']])->log(new ResultHandler($this->logger));
        self::assertSame('Film Collection', $this->collection());
    }

    private function collection(): mixed
    {
        return $this->rows('SELECT collection FROM media_title_details')[0]['collection'] ?? null;
    }

    /** A season and an episode take the plot of the provider's season and episode the map joins to them. */
    public function testASeasonAndAnEpisodeTakeTheJoinedProvidersPlots(): void
    {
        $this->providerText();
        $this->exec("UPDATE media_titles SET kind = 'series'");
        $this->seasonAndEpisode();
        $this->provider(4, 'themoviedb', 'NULL, NULL');
        $this->exec("UPDATE metadataprovider_titles SET fetched_at = '" . self::NOW . "', episodes_fetched_at = '" . self::NOW . "', episode_order = 'aired'");
        $this->exec(EpisodeMapRows::set(['episode_map_key' => null]));
        $this->exec("INSERT INTO metadataprovider_volumes (media_title_id, connection_id, service, season_number, summary_id, fetched_at, created_at, updated_at) VALUES (1, 4, 'themoviedb', 1, 4, '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");
        foreach ([1 => 5, 2 => 4] as $number => $summary) {
            $this->exec("INSERT INTO metadataprovider_entries (media_title_id, connection_id, service, season_number, episode_number, provider_id, name, summary_id, fetched_at, created_at, updated_at) VALUES (1, 4, 'themoviedb', 1, {$number}, 'e{$number}', 'Episode {$number}', {$summary}, '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");
        }
        $this->exec('UPDATE metadataprovider_volumes SET joined = 1');
        $this->exec("INSERT INTO metadataprovider_entry_matches (media_entry_id, service, state, provider_id, provider_ids_json, joined, created_at, updated_at) VALUES (20, 'themoviedb', 'person', 'e1', '[\"e1\",\"e2\"]', 1, '" . self::NOW . "', '" . self::NOW . "')");

        $this->merge()->log(new ResultHandler($this->logger));

        self::assertSame([['season' => 4, 'episode' => 5, 'name' => 'Episode 1 / Episode 2']], $this->seasonAndEpisodeSummaries(), 'A file of two episodes takes the first one\'s plot.');
    }

    /**
     * A file whose own name names another episode than Sonarr's takes the name and plot of the
     * provider's episode its name names, over a media server that shows the episode at Sonarr's
     * number, and a media server's name stands again once the match no longer says Sonarr differs.
     */
    public function testAnEpisodeSonarrNumbersWronglyTakesTheProvidersNameOverAMediaServers(): void
    {
        $this->providerText();
        $this->exec("UPDATE media_titles SET kind = 'series'");
        $this->seasonAndEpisode();
        $this->provider(4, 'themoviedb', 'NULL, NULL');
        $this->exec("UPDATE metadataprovider_titles SET fetched_at = '" . self::NOW . "', episodes_fetched_at = '" . self::NOW . "', episode_order = 'aired'");
        $this->exec(EpisodeMapRows::set(['episode_map_key' => null]));
        $this->exec("INSERT INTO metadataprovider_entries (media_title_id, connection_id, service, season_number, episode_number, provider_id, name, summary_id, fetched_at, created_at, updated_at) VALUES (1, 4, 'themoviedb', 0, 3, 'e1', 'Panic at Malibu Pier', 4, '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO metadataprovider_entry_matches (media_entry_id, service, state, provider_id, provider_ids_json, proofs_json, joined, created_at, updated_at) VALUES (20, 'themoviedb', 'person', 'e1', '[\"e1\"]', '[\"Sonarr Differs\"]', 1, '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO mediaserver_entries (media_entry_id, connection_id, service, remote_id, title, summary_id, created_at, updated_at) VALUES (20, 2, 'plex', 'e', 'In Deep', 2, '" . self::NOW . "', '" . self::NOW . "')");

        $this->merge()->log(new ResultHandler($this->logger));
        self::assertSame([['season' => null, 'episode' => 4, 'name' => 'Panic at Malibu Pier']], $this->seasonAndEpisodeSummaries(), 'Plex follows Sonarr\'s number, so its "In Deep" is of another episode.');

        $this->exec("UPDATE metadataprovider_entry_matches SET proofs_json = '[]'");
        $this->merge()->log(new ResultHandler($this->logger));
        self::assertSame([['season' => null, 'episode' => 2, 'name' => 'In Deep']], $this->seasonAndEpisodeSummaries(), 'Without the proof the media server ranks ahead of the provider again.');
    }

    public function testAFieldsOwnOrderWins(): void
    {
        $this->manager('summary_id, original_title', "1, 'Le Film'");
        $this->server(2, 'plex', 'summary_id, original_title', "2, 'Film Plex'");

        $this->merge(fieldOrders: ['summary_id' => ['plex', 'servarr'], 'original_title' => ['servarr', 'plex']])->log(new ResultHandler($this->logger));

        self::assertSame([['summary' => 'Plex tells it.', 'original_title' => 'Le Film']], $this->rows('SELECT (SELECT value FROM shared_strings WHERE id = summary_id) AS summary, original_title FROM media_title_details'));
    }

    public function testAnEmptyListOrAnItemOfAnotherWorkGivesNothing(): void
    {
        $this->server(2, 'plex', 'tagline, collections_json, matched_another_work', "'Another film.', '[\"Other\"]', 1");
        $this->server(3, 'jellyfin', 'summary_id, collections_json', "3, '[]'");
        $this->provider(5, 'thetvdb', "NULL, '[]'");
        $this->provider(4, 'themoviedb', "NULL, '[\"JP\"]'");

        $this->merge()->log(new ResultHandler($this->logger));

        self::assertSame([['summary' => 'Jellyfin tells it.', 'tagline' => null, 'original_title' => null, 'countries_json' => '["JP"]', 'collection' => null]], $this->rows(self::TITLE_COLUMNS));
    }

    public function testASearchMatchGivesItsCountriesAndNoOriginalTitle(): void
    {
        $this->provider(4, 'themoviedb', "'Searched Original', '[\"KR\"]'", 'search');

        $this->merge()->log(new ResultHandler($this->logger));

        self::assertSame([['original_title' => null, 'countries_json' => '["KR"]']], $this->rows('SELECT original_title, countries_json FROM media_title_details'));
    }

    public function testATextThatReadsAsTheSameNumberIsStillAChange(): void
    {
        $this->manager('original_title', "'7'");
        $this->merge()->log(new ResultHandler($this->logger));
        $this->exec("UPDATE mediamanager_titles SET original_title = '007'");

        self::assertSame(1, $this->merge()->getValue());

        self::assertSame([['original_title' => '007']], $this->rows('SELECT original_title FROM media_title_details'));
    }

    public function testAChangeOfTheDetailsMovesTheTitlesDateAndLeavesItsNameAlone(): void
    {
        $this->manager('title, summary_id', "'Film', 1");
        $this->merge()->log(new ResultHandler($this->logger));
        $this->exec("UPDATE media_titles SET updated_at = '2000-01-01 00:00:00'");
        // The name's write is the one that rebuilds the search index, so it is the one refused.
        $this->exec("CREATE TRIGGER refuse_name BEFORE UPDATE OF title ON media_titles BEGIN SELECT RAISE(ABORT, 'the name was written'); END");
        $this->exec('UPDATE mediamanager_titles SET summary_id = 2');

        $merged = $this->merge();

        self::assertTrue($merged->isSuccess(), $merged->getMessage());
        self::assertSame(1, $merged->getValue());
        self::assertSame([['summary_id' => 2]], $this->rows('SELECT summary_id FROM media_title_details'));
        self::assertNotSame([['updated_at' => '2000-01-01 00:00:00']], $this->rows('SELECT updated_at FROM media_titles'));
    }

    public function testASeasonAndAnEpisodeTakeTheFirstSourcesSummaryAndLoseItWithTheSource(): void
    {
        $this->exec("UPDATE media_titles SET kind = 'series'");
        $this->seasonAndEpisode();
        $this->exec("INSERT INTO mediamanager_entries (media_entry_id, connection_id, service, title, summary_id, created_at, updated_at) VALUES (20, 1, 'sonarr', 'Pilot', 1, '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO mediaserver_entries (media_entry_id, connection_id, service, remote_id, title, summary_id, created_at, updated_at) VALUES (20, 2, 'plex', 'e', 'Pilot', 2, '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO mediaserver_volumes (media_volume_id, connection_id, service, remote_id, title, summary_id, created_at, updated_at) VALUES (10, 3, 'jellyfin', 'v', 'Season 1', 3, '" . self::NOW . "', '" . self::NOW . "')");

        $this->merge()->log(new ResultHandler($this->logger));
        self::assertSame([['season' => 3, 'episode' => 1, 'name' => 'Pilot']], $this->seasonAndEpisodeSummaries());

        // A source that still names the episode and no longer tells its story leaves it to the next.
        $this->exec('UPDATE mediamanager_entries SET summary_id = NULL');
        $this->merge()->log(new ResultHandler($this->logger));
        self::assertSame([['season' => 3, 'episode' => 2, 'name' => 'Pilot']], $this->seasonAndEpisodeSummaries());

        $this->exec('UPDATE mediaserver_entries SET summary_id = NULL');
        $this->merge()->log(new ResultHandler($this->logger));
        self::assertSame([['season' => 3, 'episode' => null, 'name' => 'Pilot']], $this->seasonAndEpisodeSummaries(), 'No refiner writes a summary, so no source keeps none.');
    }

    /** A server that stops listing a season or an episode takes its summary along and leaves its name. */
    public function testASummaryGoesWithADeletedRowAndWithARowOfAnotherWork(): void
    {
        $this->exec("UPDATE media_titles SET kind = 'series'");
        $this->seasonAndEpisode();
        $this->manager('title', "'Show'");
        $this->server(2, 'plex', 'title', "'Show'");
        $this->exec("INSERT INTO mediaserver_entries (media_entry_id, connection_id, service, remote_id, title, summary_id, created_at, updated_at) VALUES (20, 2, 'plex', 'e', 'Pilot', 2, '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO mediaserver_volumes (media_volume_id, connection_id, service, remote_id, title, summary_id, created_at, updated_at) VALUES (10, 2, 'plex', 'v', 'Book One', 2, '" . self::NOW . "', '" . self::NOW . "')");
        $this->merge()->log(new ResultHandler($this->logger));
        self::assertSame([['season' => 2, 'episode' => 2, 'name' => 'Pilot']], $this->seasonAndEpisodeSummaries());

        $this->exec('DELETE FROM mediaserver_entries');
        $this->exec('DELETE FROM mediaserver_volumes');
        $this->merge()->log(new ResultHandler($this->logger));

        self::assertSame([['season' => null, 'episode' => null, 'name' => 'Pilot']], $this->seasonAndEpisodeSummaries());
        self::assertSame([['name' => 'Book One']], $this->rows('SELECT name FROM media_volumes'));
        self::assertSame(0, $this->merge()->getValue());
    }

    /**
     * A critics' score of zero is a rating and no value is none, so each is a change from the other.
     * An IMDb or TMDB rating of zero is none instead, which MetadataMergeNfoSourceTest covers.
     */
    public function testARatingThatBecomesZeroOrNoneIsAChange(): void
    {
        $this->manager('title, rating_rt_critic', "'Film', NULL");
        $this->merge()->log(new ResultHandler($this->logger));
        foreach (['0' => 0, 'NULL' => null] as $value => $expected) {
            $this->exec('UPDATE mediamanager_titles SET rating_rt_critic = ' . $value);

            self::assertSame(1, $this->merge()->getValue());
            self::assertSame(0, $this->merge()->getValue());

            self::assertSame([['rating_rt_critic' => $expected]], $this->rows('SELECT rating_rt_critic FROM media_title_details'));
        }
    }

    /** A merge that cannot read the episodes fails, so the scan that owes it does not settle it. */
    public function testAMergeThatCannotReadTheEpisodesFails(): void
    {
        $this->manager('title', "'Film'");
        $this->exec('DROP TABLE mediamanager_entries');

        self::assertTrue($this->merge()->isFailure());
    }

    public function testASummaryAloneIsWrittenWithoutTheEpisodesName(): void
    {
        $this->exec("UPDATE media_titles SET kind = 'series'");
        $this->seasonAndEpisode();
        $this->exec("UPDATE media_entries SET name = 'Pilot'");
        $this->exec("CREATE TRIGGER refuse_name BEFORE UPDATE OF name ON media_entries BEGIN SELECT RAISE(ABORT, 'the name was written'); END");
        $this->exec("INSERT INTO mediamanager_entries (media_entry_id, connection_id, service, title, summary_id, created_at, updated_at) VALUES (20, 1, 'sonarr', 'Pilot', 1, '" . self::NOW . "', '" . self::NOW . "')");

        $merged = $this->merge();

        self::assertTrue($merged->isSuccess(), $merged->getMessage());
        self::assertSame([['summary_id' => 1]], $this->rows('SELECT summary_id FROM media_entries'));
    }

    public function testAStringTheSweepRemovedIsWrittenAsNone(): void
    {
        $this->manager('summary_id, original_title', "99, 'Le Film'");

        $this->merge()->log(new ResultHandler($this->logger));

        self::assertSame([['summary_id' => null, 'original_title' => 'Le Film']], $this->rows('SELECT summary_id, original_title FROM media_title_details'));
    }

    public function testTheSweepKeepsAStringOnlyAMergedRowHolds(): void
    {
        $this->seasonAndEpisode();
        $this->exec('INSERT INTO media_title_details (media_title_id, summary_id) VALUES (1, 1)');
        $this->exec('UPDATE media_volumes SET summary_id = 2');
        $this->exec('UPDATE media_entries SET summary_id = 3');

        $swept = SharedStrings::sweep($this->factory->createStatementRunner($this->db, $this->logger));

        self::assertTrue($swept->isSuccess(), $swept->getMessage());
        self::assertSame(0, $swept->getValue());
    }

    /** A disc keeps the name its tags gave it, and its summary goes with the server that gave it. */
    public function testAnAlbumLosesItsSummariesWithTheirSource(): void
    {
        $this->exec("UPDATE media_titles SET kind = 'album'");
        $this->seasonAndEpisode();
        $this->exec("UPDATE media_volumes SET name = 'Disc One', summary_id = 2");
        $this->exec("UPDATE media_entries SET name = 'Song', duration = 12.5, summary_id = 3");
        $this->exec("INSERT INTO media_title_details (media_title_id, summary_id, tagline, collection) VALUES (1, 1, 'Line', 'Box')");

        $this->service()->mergeTitlesAfterSourceRemoval([1])->log(new ResultHandler($this->logger));

        self::assertSame([['summary' => null, 'tagline' => null, 'original_title' => null, 'countries_json' => null, 'collection' => null]], $this->rows(self::TITLE_COLUMNS));
        self::assertSame([['name' => 'Disc One', 'summary_id' => null]], $this->rows('SELECT name, summary_id FROM media_volumes'));
        self::assertSame([['name' => 'Song', 'duration' => 12.5, 'summary_id' => null]], $this->rows('SELECT name, duration, summary_id FROM media_entries'));
    }

    public function testACountryListThatDoesNotDecodeIsSkipped(): void
    {
        $this->provider(5, 'thetvdb', "NULL, 'not json'");
        $this->provider(4, 'themoviedb', "NULL, '[\"JP\"]'");

        $this->merge()->log(new ResultHandler($this->logger));

        self::assertSame([['countries_json' => '["JP"]']], $this->rows('SELECT countries_json FROM media_title_details'));
    }

    public function testEveryNewFieldMayHaveItsOwnOrder(): void
    {
        self::assertSame(
            ['Original Title', 'Countries', 'Collection', 'Tagline', 'Summary'],
            array_map(MetadataSourcePrecedence::fieldLabel(...), array_values(array_intersect(MetadataSourcePrecedence::fields(), ['original_title', 'countries_json', 'collection', 'tagline', 'summary_id']))),
        );
    }

    private function seasonAndEpisode(): void
    {
        $this->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (10, 1, 1, '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES (20, 10, 1, 1, '" . self::NOW . "', '" . self::NOW . "')");
    }

    /** @return list<array<string, mixed>> */
    private function seasonAndEpisodeSummaries(): array
    {
        return $this->rows('SELECT v.summary_id AS season, e.summary_id AS episode, e.name FROM media_volumes v JOIN media_entries e ON e.media_volume_id = v.id');
    }

    private function manager(string $columns, string $values): void
    {
        $this->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, $columns, created_at, updated_at) VALUES (1, 1, 'radarr', $values, '" . self::NOW . "', '" . self::NOW . "')");
    }

    private function server(int $connection, string $service, string $columns, string $values): void
    {
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, $columns, created_at, updated_at) VALUES (1, $connection, '$service', 't', $values, '" . self::NOW . "', '" . self::NOW . "')");
    }

    private function providerText(): void
    {
        foreach ([4 => 'TMDB tells it.', 5 => 'TheTVDB tells it.'] as $id => $text) {
            $this->exec("INSERT INTO shared_strings (id, kind, hash, value) VALUES ($id, " . SharedStrings::KIND_OVERVIEW . ', ' . SharedStrings::hash($text) . ", '$text')");
        }
    }

    private function provider(int $connection, string $service, string $values, string $matchKind = 'source_id'): void
    {
        $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, original_title, origin_countries_json, created_at, updated_at) VALUES (1, $connection, '$service', '9', '$matchKind', $values, '" . self::NOW . "', '" . self::NOW . "')");
    }

    /**
     * @param array<string, list<string>> $fieldOrders
     * @return Result<int>
     */
    private function merge(array $fieldOrders = []): Result
    {
        return $this->service($fieldOrders)->mergeTitles([1]);
    }

    /** @param array<string, list<string>> $fieldOrders */
    private function service(array $fieldOrders = []): MetadataMergeService
    {
        $settings = self::createStub(AppSettingsRepository::class);
        $settings->method('getByKey')->willReturnCallback(static fn(string $key): Result => match (true) {
            $key === MetadataSourcePrecedence::FIELD_SETTING_KEY && $fieldOrders !== [] => Result::successWithArray(['value' => $fieldOrders]),
            default                                              => Result::successWithArray([]),
        });
        $libraries = self::createStub(LibraryRegistry::class);
        $libraries->method('getTitleDepthForPath')->willReturn(1);

        return new MetadataMergeService(
            $this->main,
            $this->factory,
            new MetadataSourcePrecedence($settings, new ResultHandler($this->logger)),
            new ResultHandler($this->logger),
            $this->logger,
            titleParser: new TitleMetadataParser($this->logger, $libraries),
        );
    }
}
