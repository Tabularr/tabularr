<?php

declare(strict_types=1);

namespace Tests\Unit\MetadataProvider;

use App\Config\AppSettingsRepository;
use App\Config\Registry\LibraryRegistry;
use App\Config\SettingsRegistry;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Merge\MediaTitleOwedMergeRepository;
use App\Library\Merge\MediaTitleOwedMerges;
use App\Library\Merge\MetadataMergeService;
use App\Library\Merge\MetadataSourcePrecedence;
use App\Library\Owed\OwedWorkLedger;
use App\Library\Scanner\TitleMetadataParser;
use App\MetadataProvider\Calibration\CalibrationAnswerRepository;
use App\MetadataProvider\Calibration\CalibrationRunRepository;
use App\MetadataProvider\EpisodeMap\EpisodeMapBuilder;
use App\MetadataProvider\EpisodeMap\EpisodeMapRepository;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderRepository;
use App\MetadataProvider\MetadataProviderExpiry;
use App\MetadataProvider\Repositories\MetadataProviderConversionAbsenceRepository;
use App\MetadataProvider\Repositories\MetadataProviderEpisodeRepository;
use App\MetadataProvider\Repositories\MetadataProviderMatchRepository;
use App\MetadataProvider\Repositories\MetadataProviderTitleRepository;
use App\Tasks\Housekeeping\SharedStringSweeper;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * The maintenance step that deletes metadata provider data past TMDB's six-month limit, for a
 * disabled connection too, and merges the titles again, even after a stop between the two.
 */
final class MetadataProviderExpiryTest extends LibraryMutationDatabaseTest
{
    private const string NOW = '2026-11-13 12:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        $this->exec("ATTACH DATABASE ':memory:' AS runtime");
        foreach ([...RuntimeSchema::metadataProviderMatchStatements(), ...RuntimeSchema::matcherCalibrationStatements(), ...RuntimeSchema::metadataProviderConversionAbsenceStatements()] as $sql) {
            $this->exec($sql);
        }
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (3, 'tmdb-3', 'TMDB', 'themoviedb')");
        foreach ([1 => '/tv/Old', 2 => '/tv/Fresh'] as $id => $path) {
            $this->exec("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES ({$id}, '{$path}', 'series', '" . self::NOW . "', '" . self::NOW . "')");
        }
        $old = gmdate('Y-m-d H:i:s', time() - (SettingsRegistry::METADATA_PROVIDER_KEEP_DAYS + 1) * 86400);
        $fresh = gmdate('Y-m-d H:i:s', time() - 86400);
        $this->providerRow(1, 'Tagalog', $old);
        $this->providerRow(2, 'Korean', $fresh);
        foreach ([1, 2] as $id) {
            $this->exec("INSERT INTO media_title_names (media_title_id, connection_id, kind, language, name, name_normalized) VALUES ({$id}, 3, 'alternate', 'en', 'Name {$id}', 'name {$id}')");
        }
        $this->exec("INSERT INTO metadataprovider_title_choices (media_title_id, service, provider_id, confirmed_at) VALUES (1, 'themoviedb', '10', '" . self::NOW . "')");
        $this->merge()->mergeTitles([1, 2])->log(new ResultHandler($this->logger));
        // Turned off after the merge stored its values, so the sweep finds a disabled connection's rows.
        $this->exec('UPDATE connections SET enabled = 0 WHERE id = 3');
    }

    public function testADisabledConnectionsOldRowGoesAndItsMergedValueWithIt(): void
    {
        self::assertSame('Tagalog', $this->language(1), 'The connection\'s row fed the merge while it was on.');
        self::assertSame(['title' => 'TMDB 1', 'release_year' => 2020, 'imdb_id' => 'tt1'], $this->identity(1));

        $result = $this->expiry()->run();

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(1, $result->getValue());
        self::assertSame([], $this->rows('SELECT id FROM metadataprovider_titles WHERE media_title_id = 1'));
        self::assertSame([], $this->rows('SELECT id FROM media_title_names WHERE media_title_id = 1'));
        self::assertNull($this->language(1));
        self::assertSame(['title' => 'Old', 'release_year' => null, 'imdb_id' => null], $this->identity(1), 'Title, year and ids fall back to what the path gives.');
    }

    public function testAFreshRowStaysWithItsNamesAndValue(): void
    {
        $this->expiry()->run()->log(new ResultHandler($this->logger));

        self::assertCount(1, $this->rows('SELECT id FROM metadataprovider_titles WHERE media_title_id = 2'));
        self::assertCount(1, $this->rows('SELECT id FROM media_title_names WHERE media_title_id = 2'));
        self::assertSame('Korean', $this->language(2));
        self::assertSame(['title' => 'TMDB 2', 'release_year' => 2020, 'imdb_id' => 'tt2'], $this->identity(2));
    }

    public function testAConfirmedMatchSurvivesTheSweep(): void
    {
        $this->expiry()->run()->log(new ResultHandler($this->logger));

        self::assertSame(
            [['media_title_id' => 1, 'provider_id' => '10']],
            $this->rows('SELECT media_title_id, provider_id FROM metadataprovider_title_choices'),
        );
    }

    /** An order fetched too long ago goes, and the series reads as one whose orders were never fetched. */
    public function testAnOldEpisodeOrderGoesWithTheRecordOfItsFetch(): void
    {
        foreach ([1 => '2020-01-01 00:00:00', 2 => '2199-01-01 00:00:00'] as $title => $fetched) {
            $this->exec("INSERT INTO metadataprovider_episode_orders (media_title_id, connection_id, service, episode_order, order_id, seasons_json, fetched_at, created_at, updated_at, members_json)
                SELECT 2, connection_id, service, 'alternate', 'g{$title}', '{}', '{$fetched}', '{$fetched}', '{$fetched}', '[]' FROM metadataprovider_titles WHERE media_title_id = 2");
        }
        $this->exec("UPDATE metadataprovider_titles SET episode_lists_fetched_at = '2020-01-01 00:00:00' WHERE media_title_id = 2");

        $this->expiry()->run()->log(new ResultHandler($this->logger));

        self::assertSame([['order_id' => 'g2']], $this->rows('SELECT order_id FROM metadataprovider_episode_orders'));
        self::assertSame([['episode_lists_fetched_at' => null]], $this->rows('SELECT episode_lists_fetched_at FROM metadataprovider_titles WHERE media_title_id = 2'));
    }

    /** The plots go with their rows, and the maintenance that runs the expiry sweeps their text after it. */
    public function testAnExpiredTitlesPlotsAreGoneOnceTheStringsAreSwept(): void
    {
        $old = gmdate('Y-m-d H:i:s', time() - (SettingsRegistry::METADATA_PROVIDER_KEEP_DAYS + 1) * 86400);
        foreach ([1 => 'Old title.', 2 => 'Old season.', 3 => 'Old episode.', 4 => 'Fresh title.'] as $id => $text) {
            $this->exec("INSERT INTO shared_strings (id, kind, hash, value) VALUES ({$id}, 2, {$id}, '{$text}')");
        }
        $this->exec('UPDATE metadataprovider_titles SET summary_id = CASE media_title_id WHEN 1 THEN 1 ELSE 4 END');
        $this->exec("INSERT INTO metadataprovider_volumes (media_title_id, connection_id, service, season_number, summary_id, fetched_at, created_at, updated_at) VALUES (1, 3, 'themoviedb', 1, 2, '{$old}', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO metadataprovider_entries (media_title_id, connection_id, service, season_number, episode_number, summary_id, directors_json, fetched_at, created_at, updated_at) VALUES (1, 3, 'themoviedb', 1, 1, 3, '[\"Ann Lee\"]', '{$old}', '" . self::NOW . "', '" . self::NOW . "')");
        $sweeper = new SharedStringSweeper($this->main, $this->factory, $this->logger);
        self::assertSame(0, $sweeper->run()->getValue(), 'A plot a provider row names stays.');

        $this->expiry()->run()->log(new ResultHandler($this->logger));

        self::assertSame(3, $sweeper->run()->getValue());
        self::assertSame([['value' => 'Fresh title.']], $this->rows('SELECT value FROM shared_strings'));
        self::assertSame([], $this->rows('SELECT id FROM metadataprovider_entries'));
    }

    /** Expired episodes take what they were asked with along, so the title is asked again. */
    public function testExpiredEpisodesTakeWhatTheyWereAskedWithAlong(): void
    {
        $old = gmdate('Y-m-d H:i:s', time() - (SettingsRegistry::METADATA_PROVIDER_KEEP_DAYS + 1) * 86400);
        $this->exec("UPDATE metadataprovider_titles SET episodes_fetched_at = '{$old}', episodes_asked_language = 'en-US', episodes_own_key = 1 WHERE media_title_id = 2");
        $this->exec("INSERT INTO metadataprovider_volumes (media_title_id, connection_id, service, season_number, fetched_at, created_at, updated_at) VALUES (2, 3, 'themoviedb', 1, '{$old}', '" . self::NOW . "', '" . self::NOW . "')");

        $this->expiry()->run()->log(new ResultHandler($this->logger));

        self::assertSame(
            [['episodes_fetched_at' => null, 'episodes_asked_language' => null, 'episodes_own_key' => null]],
            $this->rows('SELECT episodes_fetched_at, episodes_asked_language, episodes_own_key FROM metadataprovider_titles WHERE media_title_id = 2'),
        );
    }

    public function testASecondSweepFindsNothing(): void
    {
        $this->expiry()->run()->log(new ResultHandler($this->logger));

        self::assertSame(0, $this->expiry()->run()->getValue());
    }

    public function testASweepStoppedBetweenTheDeleteAndTheMergeIsRepaidByTheNextOne(): void
    {
        $stopped = self::createStub(MetadataMergeService::class);
        $stopped->method('mergeTitlesAfterSourceRemoval')->willReturn(Result::databaseFailure('The process stopped.'));

        $first = $this->expiry($stopped)->run();

        self::assertTrue($first->isFailure(), 'The merge after the delete failed.');
        self::assertSame([], $this->rows('SELECT id FROM metadataprovider_titles WHERE media_title_id = 1'), 'The delete committed.');
        self::assertSame('Tagalog', $this->language(1), 'The deleted row\'s value is still merged.');
        self::assertSame([['media_title_id' => 1]], $this->rows('SELECT media_title_id FROM owed_title_merges'), 'The merge is owed in the database, not in memory.');

        $second = $this->expiry()->run();

        self::assertTrue($second->isSuccess(), $second->getMessage());
        self::assertSame(0, $second->getValue(), 'Nothing was left to delete.');
        self::assertNull($this->language(1), 'A fresh process repaid the owed merge.');
        self::assertSame(['title' => 'Old', 'release_year' => null, 'imdb_id' => null], $this->identity(1));
        self::assertSame([], $this->rows('SELECT media_title_id FROM owed_title_merges'));
    }

    public function testOldSeasonsAndEpisodesGoWithTheirMergedNamesWhileTheTitleRowStays(): void
    {
        $old = gmdate('Y-m-d H:i:s', time() - (SettingsRegistry::METADATA_PROVIDER_KEEP_DAYS + 1) * 86400);
        $this->exec("UPDATE metadataprovider_titles SET episode_order = 'aired', episode_order_request = 'aired', episodes_fetched_at = '{$old}' WHERE media_title_id = 2");
        $this->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (20, 2, 1, '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES (200, 20, 2, 1, '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO metadataprovider_volumes (media_title_id, connection_id, service, season_number, name, fetched_at, created_at, updated_at) VALUES (2, 3, 'themoviedb', 1, 'Book One', '{$old}', '{$old}', '{$old}')");
        $this->exec("INSERT INTO metadataprovider_entries (media_title_id, connection_id, service, season_number, episode_number, provider_id, name, fetched_at, created_at, updated_at) VALUES (2, 3, 'themoviedb', 1, 1, '11', 'Pilot', '{$old}', '{$old}', '{$old}')");
        $this->exec('UPDATE connections SET enabled = 1 WHERE id = 3');
        $this->merge()->mergeTitles([2])->log(new ResultHandler($this->logger));
        $this->exec('UPDATE connections SET enabled = 0 WHERE id = 3');
        self::assertSame([['name' => 'Pilot']], $this->rows('SELECT name FROM media_entries WHERE id = 200'), 'The provider named the episode before the sweep.');
        self::assertSame([['name' => 'Book One']], $this->rows('SELECT name FROM media_volumes WHERE id = 20'));

        $result = $this->expiry()->run();

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([], $this->rows('SELECT id FROM metadataprovider_entries'));
        self::assertSame([], $this->rows('SELECT id FROM metadataprovider_volumes'));
        self::assertSame([['name' => null]], $this->rows('SELECT name FROM media_entries WHERE id = 200'), 'No source names the episode now, as a scan leaves it.');
        self::assertSame([['name' => null]], $this->rows('SELECT name FROM media_volumes WHERE id = 20'));
        self::assertSame([['episodes_fetched_at' => null]], $this->rows('SELECT episodes_fetched_at FROM metadataprovider_titles WHERE media_title_id = 2'));
        self::assertCount(1, $this->rows('SELECT id FROM metadataprovider_titles WHERE media_title_id = 2'), 'The title row is younger than the limit and stays.');
        self::assertNull($this->language(2), 'The merge after the sweep reads no row of a connection that is off.');
    }

    public function testAReviewAttemptOlderThanTheLimitGoesWithItsCandidatesAndAYoungerOneStays(): void
    {
        $old = gmdate('Y-m-d H:i:s', time() - (SettingsRegistry::METADATA_PROVIDER_KEEP_DAYS + 1) * 86400);
        $young = gmdate('Y-m-d H:i:s', time() - 86400);
        foreach ([1 => $old, 2 => $young] as $titleId => $at) {
            $this->exec("INSERT INTO runtime.metadataprovider_match_attempts (connection_id, media_title_id, inputs_hash, state, provider_id, attempted_at) VALUES (3, {$titleId}, 'h', 'review', '', '{$at}')");
            $this->exec("INSERT INTO runtime.metadataprovider_match_candidates (connection_id, media_title_id, rank, provider_id, title, original_title, year, original_language, poster_path, overview, score, signals_json) VALUES (3, {$titleId}, 0, '9', 'Candidate', 'Candidate', 2020, 'en', '/p.jpg', 'An overview.', 0.8, '{}')");
        }
        $this->exec("INSERT INTO runtime.metadataprovider_match_attempts (connection_id, media_title_id, inputs_hash, state, provider_id, attempted_at) VALUES (4, 1, 'h', 'not_found', '', '{$old}')");

        self::assertTrue($this->expiry()->run()->isSuccess());

        self::assertSame([['connection_id' => 3, 'media_title_id' => 2], ['connection_id' => 4, 'media_title_id' => 1]], $this->rows('SELECT connection_id, media_title_id FROM runtime.metadataprovider_match_attempts ORDER BY connection_id'), 'An old attempt holding no provider data stays.');
        self::assertSame([['media_title_id' => 2]], $this->rows('SELECT media_title_id FROM runtime.metadataprovider_match_candidates'));
    }

    public function testCalibrationAnswersAndRunsOlderThanTheLimitGo(): void
    {
        $old = gmdate('Y-m-d H:i:s', time() - (SettingsRegistry::METADATA_PROVIDER_KEEP_DAYS + 1) * 86400);
        $young = gmdate('Y-m-d H:i:s', time() - 86400);
        foreach (['old' => $old, 'young' => $young] as $key => $at) {
            $this->exec("INSERT INTO runtime.metadataprovider_calibration_answers (provider, request_key, answer_json, fetched_at) VALUES ('themoviedb', '{$key}', '{}', '{$at}')");
            $this->exec("INSERT INTO runtime.metadataprovider_calibration_runs (provider, level, scope, styles_json, state, titles, sent, recorded, missing, started_at) VALUES ('themoviedb', 'full', 'all', '[]', 'finished', 1, 1, 1, 0, '{$at}')");
            $this->exec("INSERT INTO runtime.metadataprovider_calibration_results (run_id, style, media_title_id, kind, library_path, language, folder_name, query_name, truth_state, truth_id, moved_to, named_json, truth_title, source_answer, source_answer_id, answered, without_year, candidate_count, top_id, top_score, margin, truth_rank, signal_tops_json, candidates_json, outcome, query_form) VALUES (last_insert_rowid(), 'as_named', 1, 'series', '/tv', 'en', 'Old', 'Old', 'clear', '10', '', '{}', 'A provider title', '', '', 1, 0, 1, '10', 1.0, 1.0, 0, '{}', '[]', 'accepted_right', '')");
        }

        self::assertTrue($this->expiry()->run()->isSuccess());

        self::assertSame([['request_key' => 'young']], $this->rows('SELECT request_key FROM runtime.metadataprovider_calibration_answers'));
        self::assertSame([['started_at' => $young]], $this->rows('SELECT started_at FROM runtime.metadataprovider_calibration_runs'));
        self::assertCount(1, $this->rows('SELECT run_id FROM runtime.metadataprovider_calibration_results'));
    }

    private function providerRow(int $titleId, string $language, string $fetchedAt): void
    {
        $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, title, year, imdb_id, original_language, fetched_at, created_at, updated_at)
            VALUES ({$titleId}, 3, 'themoviedb', '{$titleId}0', 'source_id', 'TMDB {$titleId}', 2020, 'tt{$titleId}', '{$language}', '{$fetchedAt}', '" . self::NOW . "', '" . self::NOW . "')");
    }

    private function expiry(?MetadataMergeService $merge = null): MetadataProviderExpiry
    {
        $owed = new MediaTitleOwedMergeRepository($this->main, $this->logger, $this->factory, new OwedWorkLedger($this->main, $this->logger, $this->factory));

        return new MetadataProviderExpiry(
            new MetadataProviderTitleRepository($this->main, $this->logger, $this->factory, $owed),
            new MetadataProviderEpisodeRepository($this->main, $this->logger, $this->factory, $owed),
            new MediaTitleOwedMerges($owed, $merge ?? $this->merge()),
            new MetadataProviderMatchRepository($this->main, $this->logger, $this->factory),
            new CalibrationAnswerRepository($this->main, $this->logger, $this->factory),
            new CalibrationRunRepository($this->main, $this->logger, $this->factory),
            new MetadataProviderConversionAbsenceRepository($this->main, $this->logger, $this->factory),
            new EpisodeOrderRepository($this->main, $this->logger, $this->factory),
            $this->logger,
        );
    }

    private function merge(): MetadataMergeService
    {
        $settings = self::createStub(AppSettingsRepository::class);
        $settings->method('getByKey')->willReturn(Result::successWithArray([]));
        $handler = new ResultHandler($this->logger);

        return new MetadataMergeService(
            $this->main,
            $this->factory,
            new MetadataSourcePrecedence($settings, $handler),
            $handler,
            $this->logger,
            titleParser: new TitleMetadataParser($this->logger, self::createStub(LibraryRegistry::class)),
            episodeMap: new EpisodeMapBuilder(new EpisodeMapRepository($this->main, $this->logger, $this->factory)),
        );
    }

    /** @return array<string, mixed> */
    private function identity(int $titleId): array
    {
        return $this->rows('SELECT title, release_year, imdb_id FROM media_titles WHERE id = ' . $titleId)[0];
    }

    private function language(int $titleId): mixed
    {
        return $this->rows('SELECT original_language FROM media_title_details WHERE media_title_id = ' . $titleId)[0]['original_language'] ?? null;
    }
}
