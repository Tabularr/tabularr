<?php

declare(strict_types=1);

namespace Tests\Unit\MetadataProvider\EpisodeMap;

use App\Connections\Registry\Connection;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MetadataProvider\EpisodeMap\EpisodeIdConversions;
use App\MetadataProvider\EpisodeMap\EpisodeMapBuilder;
use App\MetadataProvider\EpisodeMap\EpisodeMapRepository;
use App\MetadataProvider\MetadataProviderEpisodeIds;
use App\MetadataProvider\MetadataProviderEpisodeIdsRegistry;
use App\MetadataProvider\MetadataProviderSyncContext;
use App\MetadataProvider\MetadataProviderTitles;
use App\MetadataProvider\MetadataProviderTitlesRegistry;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\MetadataProvider\Models\MetadataProviderLocale;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * A pass asks a provider for the episode ids the map leaves open, once each, and the answer is a
 * proof of the next map.
 *
 * The file S02E01 is sure on TheTVDB as episode 9. TMDB lists it under another name on another day,
 * with an id the answer gives.
 */
final class EpisodeIdConversionsTest extends LibraryMutationDatabaseTest
{
    private const string NOW = '2026-11-23 12:00:00';

    /** @var list<mixed> */
    private array $asked = [];

    private string $answer = '41';

    /** @var list<int> The series the last pass gave the scan to merge. */
    private array $written = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'sonarr-1', 'Sonarr', 'sonarr'), (3, 'tmdb-3', 'TMDB', 'themoviedb'), (4, 'tvdb-4', 'TheTVDB', 'thetvdb')");
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (1, 'Some Show', '/tv/Some Show', 'series', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (12, 1, 2, '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES (201, 12, 1, 1, '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at) VALUES (201, 1, 'media', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES (201, 201, 1, 1, '" . self::NOW . "')");
        $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES (201, 201, '/tv/Some Show/S02E01.mkv', 'S02E01.mkv', 'mkv', 1, 1, '" . self::NOW . "')");
        $this->exec("INSERT INTO mediamanager_entries (media_entry_id, connection_id, service, title, release_date, created_at, updated_at) VALUES (201, 1, 'sonarr', 'The Amber Gate', '2024-01-01', '" . self::NOW . "', '" . self::NOW . "')");
        foreach ([[3, 'themoviedb', '1399', 1, 13, '41', 'Die Bernsteinpforte', '2024-01-01'], [4, 'thetvdb', '500', 2, 1, '9', 'The Amber Gate', '2024-01-01']] as [$connection, $service, $series, $season, $number, $id, $name, $date]) {
            $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, fetched_at, episode_order, episode_order_request, episodes_fetched_at, created_at, updated_at)
                VALUES (1, {$connection}, '{$service}', '{$series}', 'source_id', '" . self::NOW . "', 'aired', 'aired', '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");
            $this->exec("INSERT INTO metadataprovider_entries (media_title_id, connection_id, service, season_number, episode_number, provider_id, name, air_date, fetched_at, created_at, updated_at)
                VALUES (1, {$connection}, '{$service}', {$season}, {$number}, '{$id}', '{$name}', '{$date}', '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");
        }
        // Another episode of the same day, so the date alone names neither.
        $this->exec("INSERT INTO metadataprovider_entries (media_title_id, connection_id, service, season_number, episode_number, provider_id, name, air_date, fetched_at, created_at, updated_at)
            VALUES (1, 3, 'themoviedb', 1, 14, '42', 'Salz und Kupfer', '2024-01-01', '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");
    }

    public function testTheProvidersAnswerAndTheDateMatchTheFile(): void
    {
        $this->ask();

        self::assertSame([['seriesId' => '1399', 'episodeId' => '9']], $this->asked);
        self::assertTrue($this->builder()->rebuild([1])->isSuccess());
        $row = $this->rows("SELECT state, provider_id, proofs_json FROM metadataprovider_entry_matches WHERE service = 'themoviedb'")[0];
        self::assertSame(['sure', '41', '["Converted ID","Date"]'], [$row['state'], $row['provider_id'], $row['proofs_json']]);
    }

    public function testAnAnswerIsAskedOnceUntilTheIdChangesOrItAges(): void
    {
        $this->answer = '';
        $this->ask();
        $this->ask();
        self::assertCount(1, $this->asked);

        $this->exec("UPDATE metadataprovider_entry_matches SET converted_at = '2025-01-01 00:00:00' WHERE service = 'themoviedb'");
        $this->ask();
        self::assertCount(2, $this->asked);

        $this->exec("UPDATE metadataprovider_entry_matches SET converted_from = '8' WHERE service = 'themoviedb'");
        $this->ask();
        self::assertCount(3, $this->asked);
    }

    public function testNothingIsAskedOfAFileTheMapMatchesOrAnEntryWithNoFileOrATitleWithNoEpisodeFree(): void
    {
        $this->exec("UPDATE media_files SET deleted_at = '" . self::NOW . "'");
        $this->ask();
        $this->exec('UPDATE media_files SET deleted_at = NULL');
        $this->exec("UPDATE metadataprovider_entries SET name = 'The Amber Gate' WHERE provider_id = '41'");
        $this->ask();
        $this->exec("UPDATE metadataprovider_entries SET name = 'Die Bernsteinpforte' WHERE provider_id = '41'");
        $this->exec("DELETE FROM metadataprovider_entries WHERE service = 'themoviedb'");
        $this->ask();

        self::assertSame([], $this->asked);
    }

    public function testASecondEpisodeAFileHoldsIsNotFree(): void
    {
        self::assertTrue($this->builder()->rebuild([1])->isSuccess());
        $this->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES (202, 12, 1, 2, '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO metadataprovider_entry_matches (media_entry_id, service, state, provider_id, provider_ids_json, joined, created_at, updated_at)
            VALUES (202, 'themoviedb', 'person', '41', '[\"41\",\"42\"]', 1, '" . self::NOW . "', '" . self::NOW . "')");
        $this->ask();

        self::assertSame([], $this->asked);
    }

    /**
     * A file Sonarr manages is asked for though TMDB lists no episode no entry holds, because TMDB's
     * link to the TheTVDB episode Sonarr has the file on is its episode on TMDB, sure. See
     * docs/METADATA_PROVIDERS.md.
     */
    public function testAFileSonarrManagesIsAskedThoughNoEpisodeIsFree(): void
    {
        // Another entry holds both of TMDB's episodes, so TMDB lists none that no entry holds.
        $this->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES (202, 12, 1, 2, '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO metadataprovider_entry_matches (media_entry_id, service, state, provider_id, provider_ids_json, joined, created_at, updated_at)
            VALUES (202, 'themoviedb', 'person', '41', '[\"41\",\"42\"]', 1, '" . self::NOW . "', '" . self::NOW . "')");
        $this->ask();
        self::assertSame([], $this->asked, 'Sonarr does not manage the file, and TMDB lists no free episode.');

        $this->exec("INSERT INTO mediamanager_files (media_file_id, connection_id, service, remote_file_id, created_at, updated_at) VALUES (201, 1, 'sonarr', '7', '" . self::NOW . "', '" . self::NOW . "')");
        $this->ask();
        self::assertSame([['seriesId' => '1399', 'episodeId' => '9']], $this->asked);

        self::assertTrue($this->builder()->rebuild([1])->isSuccess());
        $row = $this->rows("SELECT state, provider_id, proofs_json FROM metadataprovider_entry_matches WHERE service = 'themoviedb' AND media_entry_id = 201")[0];
        self::assertSame(['sure', '41'], [$row['state'], $row['provider_id']]);
        self::assertIsString($row['proofs_json']);
        self::assertStringContainsString('"Converted ID"', $row['proofs_json']);
        self::assertStringContainsString('"Sonarr"', $row['proofs_json']);
    }

    /**
     * A file Sonarr manages whose TMDB match is sure by its title and date is asked for too, because
     * TMDB's link wins over a title that names another TMDB episode, and the link then decides.
     */
    public function testAFileSonarrManagesWhoseMatchIsSureIsAskedAndTheLinkWins(): void
    {
        $this->exec("INSERT INTO mediamanager_files (media_file_id, connection_id, service, remote_file_id, created_at, updated_at) VALUES (201, 1, 'sonarr', '7', '" . self::NOW . "', '" . self::NOW . "')");
        // TMDB titles its episode 42 as Sonarr titles the file's, and links Sonarr's TheTVDB episode to 41.
        $this->exec("UPDATE metadataprovider_entries SET name = 'The Amber Gate' WHERE provider_id = '42'");
        self::assertTrue($this->builder()->rebuild([1])->isSuccess());
        self::assertSame('42', $this->rows("SELECT provider_id FROM metadataprovider_entry_matches WHERE service = 'themoviedb' AND media_entry_id = 201")[0]['provider_id']);

        $this->ask();

        self::assertSame([['seriesId' => '1399', 'episodeId' => '9']], $this->asked);
        self::assertTrue($this->builder()->rebuild([1])->isSuccess());
        $row = $this->rows("SELECT state, provider_id FROM metadataprovider_entry_matches WHERE service = 'themoviedb' AND media_entry_id = 201")[0];
        self::assertSame(['sure', '41'], [$row['state'], $row['provider_id']]);
    }

    /**
     * An answer for a TheTVDB episode that is no longer the one the entry's TheTVDB match is sure of,
     * as after Sonarr moved the file, is no link until it is asked again.
     */
    public function testAnAnswerForAnotherTheTvdbEpisodeIsNoLink(): void
    {
        $this->exec("INSERT INTO mediamanager_files (media_file_id, connection_id, service, remote_file_id, created_at, updated_at) VALUES (201, 1, 'sonarr', '7', '" . self::NOW . "', '" . self::NOW . "')");
        $this->ask();
        $repository = new EpisodeMapRepository($this->main, $this->logger, $this->factory);
        self::assertSame([201 => '41'], $repository->conversions(1, 'themoviedb')->getValue());

        $this->exec("UPDATE metadataprovider_entry_matches SET converted_from = '8' WHERE service = 'themoviedb'");
        self::assertSame([], $repository->conversions(1, 'themoviedb')->getValue());
    }

    /**
     * 567 2 TMDB-LINKS-WAIT-FOR-EACH-SERIES-REFETCH: the TMDB link of a file Sonarr manages was asked
     * only when a pass wrote the series' episodes, so an install that had its series before the links
     * got them with each series' refetch, months later. Each daily refresh asks the links of a series
     * Sonarr manages files of that has none yet, and leaves a series whose links were answered.
     */
    public function testEachRefreshAsksTheLinksOfASeriesThatHasNoneYet(): void
    {
        $this->exec("INSERT INTO mediamanager_files (media_file_id, connection_id, service, remote_file_id, created_at, updated_at) VALUES (201, 1, 'sonarr', '7', '" . self::NOW . "', '" . self::NOW . "')");
        self::assertTrue($this->builder()->rebuild([1])->isSuccess());
        $repository = new EpisodeMapRepository($this->main, $this->logger, $this->factory);
        self::assertSame([1], $repository->titlesNeverConverted('themoviedb', 3)->getValue(), 'The series has a file Sonarr manages and no link was asked.');

        $this->ask(missing: true);
        self::assertSame([['seriesId' => '1399', 'episodeId' => '9']], $this->asked, 'The refresh asks its link.');
        self::assertSame([], $repository->titlesNeverConverted('themoviedb', 3)->getValue(), 'A series whose link was answered is not asked again.');
        self::assertSame([1], $this->written, 'The scan merges the series once its link is kept, which matches its files by the link.');

        $this->ask(missing: true);
        self::assertCount(1, $this->asked, 'The next refresh asks nothing more.');

        $this->exec("UPDATE metadataprovider_entry_matches SET converted_at = NULL WHERE service = 'themoviedb'");
        $this->exec('DELETE FROM mediamanager_files');
        self::assertSame([], $repository->titlesNeverConverted('themoviedb', 3)->getValue(), 'A series of which Sonarr manages no file is left to its refetch.');
        $this->ask(missing: true);
        self::assertCount(1, $this->asked);
    }

    private function ask(bool $missing = false): void
    {
        $port = self::createStub(MetadataProviderEpisodeIds::class);
        $port->method('convertsFrom')->willReturn(ExternalIdScheme::Tvdb);
        $port->method('episodeIds')->willReturnCallback(function (Connection $connection, array $requests): array {
            array_push($this->asked, ...array_values($requests));

            return array_map(fn(): Result => Result::successWithString($this->answer), $requests);
        });
        $titles = [];
        foreach (['themoviedb' => ExternalIdScheme::Tmdb, 'thetvdb' => ExternalIdScheme::Tvdb] as $type => $scheme) {
            $titles[$type] = self::createStub(MetadataProviderTitles::class);
            $titles[$type]->method('idScheme')->willReturn($scheme);
        }
        $context = new MetadataProviderSyncContext(
            new Connection('tmdb-3', 'TMDB', 'themoviedb', true, '', 443, true, '', '', ''),
            3,
            new MetadataProviderLocale('en-US', 'US'),
            [],
            self::NOW,
        );
        $conversions = new EpisodeIdConversions(
            new MetadataProviderEpisodeIdsRegistry(['themoviedb' => $port]),
            new MetadataProviderTitlesRegistry($titles),
            $this->builder(),
            new EpisodeMapRepository($this->main, $this->logger, $this->factory),
            new ResultHandler($this->logger),
        );
        $missing ? $conversions->askMissing($context) : $conversions->ask($context, [1]);
        $this->written = $context->stats->writtenTitleIds();
    }

    private function builder(): EpisodeMapBuilder
    {
        return new EpisodeMapBuilder(new EpisodeMapRepository($this->main, $this->logger, $this->factory));
    }
}
