<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Connections\Registry\Connection;
use App\Connections\Tmdb\TmdbArtwork;
use App\Connections\Tmdb\TmdbModule;
use App\Connections\Tvdb\TvdbArtwork;
use App\Connections\Tvdb\TvdbModule;
use App\Core\Http\HttpClient;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Library\Artwork\TitleSourceOrder;
use App\Library\Merge\MetadataMergeService;
use App\Library\Merge\MetadataSourcePrecedence;
use App\Library\MetadataChoices\MetadataChoiceResolver;
use App\Library\MetadataChoices\TitleMetadataChoiceRepository;
use App\MetadataProvider\EpisodeText\SeriesTextRepository;
use App\MetadataProvider\EpisodeText\SeriesTexts;
use App\MetadataProvider\MetadataProviderArtworkRegistry;

/**
 * Two series in the real schema with the episodes TMDB and TheTVDB list for the first.
 *
 * Some Show has three files in season 1 and two in season 2. TMDB lists one season of five, so the
 * files of season 2 are its episodes 4 and 5. Every match is sure unless a test says otherwise.
 */
abstract class SeriesTextDatabaseTest extends LibraryMutationDatabaseTest
{
    protected const string NOW = '2026-11-24 12:00:00';
    protected const int TMDB = 3;
    protected const int TVDB = 4;

    /** The key of the TheTVDB connection, or '' for the build's own. */
    protected string $tvdbKey = '';

    /** @var list<string>|null The install's source order, `metadata.source_precedence`, or null for the default. */
    protected ?array $precedence = null;

    /** @var list<Connection> Connections a test adds to config.json beside TMDB and TheTVDB. */
    protected array $moreConnections = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (3, 'tmdb-3', 'TMDB', 'themoviedb'), (4, 'tvdb-4', 'TheTVDB', 'thetvdb')");
        $this->series(1, '/tv/Some Show (2020)', 1111, 2222);
        $this->series(2, '/tv/Other Show', 3333, null);
        foreach ([[1, 1], [1, 2], [1, 3], [2, 1], [2, 2]] as $n => [$season, $number]) {
            $this->episode(1, $season, $number, "/tv/Some Show (2020)/Season 0{$season}/Some Show - S0{$season}E0{$number}.mkv");
            $this->match($this->entryId(1, $season, $number), 'themoviedb', (string) ($n + 1));
        }
        $this->episode(2, 1, 1, '/tv/Other Show/Season 01/Other Show - S01E01.mkv');
        $this->provider(1, self::TMDB, 'themoviedb', 'Some Show on TMDB', 'TMDB plot', ownKey: 0);
        foreach (range(1, 5) as $n) {
            $this->providerEpisode(1, self::TMDB, 'themoviedb', 1, $n, (string) $n, 'TMDB name ' . $n, '2024-01-0' . $n, 'TMDB summary ' . $n);
        }
    }

    protected function texts(): SeriesTexts
    {
        $precedence = new MetadataSourcePrecedence($this->settings(), new ResultHandler($this->logger));
        $choices = $this->choices();

        return new SeriesTexts(
            new SeriesTextRepository($this->main, $this->factory, $this->logger),
            StubConnectionRegistry::of([
                $this->connection('tmdb-3', 'TMDB', 'themoviedb', 'a-key'),
                $this->connection('tvdb-4', 'TheTVDB', 'thetvdb', $this->tvdbKey),
                ...$this->moreConnections,
            ]),
            new TitleSourceOrder($precedence, $choices, new ResultHandler($this->logger)),
            new ResultHandler($this->logger),
            new MetadataProviderArtworkRegistry([TmdbModule::TYPE => new TmdbArtwork(self::createStub(HttpClient::class)), TvdbModule::TYPE => new TvdbArtwork(self::createStub(HttpClient::class))]),
            $this->merge(),
        );
    }

    /** The merge whose picks the texts are, with the install's order the settings give and each title's own choices. */
    protected function merge(): MetadataMergeService
    {
        return new MetadataMergeService(
            $this->main,
            $this->factory,
            new MetadataSourcePrecedence($this->settings(), new ResultHandler($this->logger)),
            new ResultHandler($this->logger),
            $this->logger,
            choices: $this->choices(),
        );
    }

    /**
     * The install's settings: none but `metadata.source_precedence`, which a test may set to rank
     * the sources, so every other setting is its default.
     */
    protected function settings(): AppSettingsRepository
    {
        $settings = self::createStub(AppSettingsRepository::class);
        $settings->method('getByKey')->willReturnCallback(fn(string $key): \App\Core\Models\Result => $key === 'metadata.source_precedence' && $this->precedence !== null
            ? \App\Core\Models\Result::successWithArray(['value' => $this->precedence])
            : \App\Core\Models\Result::databaseFailure('No settings here.'));

        return $settings;
    }

    private function choices(): MetadataChoiceResolver
    {
        return new MetadataChoiceResolver(new TitleMetadataChoiceRepository($this->main, $this->logger, $this->factory), self::createStub(Config::class), new \App\Library\MetadataChoices\LibraryPathChoices(\Tests\Support\Config\FixedLibraryRegistry::of([])));
    }

    protected function connection(string $id, string $name, string $type, string $apiKey): Connection
    {
        return new Connection($id, $name, $type, true, '', 443, true, '', $apiKey, '');
    }

    protected function entryId(int $titleId, int $season, int $number): int
    {
        return $titleId * 10_000 + $season * 100 + $number;
    }

    protected function series(int $id, string $path, ?int $tvdb, ?int $tmdb): void
    {
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, tvdb_id, tmdb_id, created_at, updated_at)
            VALUES ({$id}, 'Title {$id}', '{$path}', 'series', " . ($tvdb ?? 'NULL') . ', ' . ($tmdb ?? 'NULL') . ", '" . self::NOW . "', '" . self::NOW . "')");
    }

    protected function episode(int $titleId, int $season, int $number, string $path): void
    {
        $id = $this->entryId($titleId, $season, $number);
        $volume = $titleId * 100 + $season;
        $now = self::NOW;
        $this->exec("INSERT OR IGNORE INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES ({$volume}, {$titleId}, {$season}, '{$now}', '{$now}')");
        $this->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES ({$id}, {$volume}, {$titleId}, {$number}, '{$now}', '{$now}')");
        $this->exec("INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at) VALUES ({$id}, {$titleId}, 'media', '{$now}', '{$now}')");
        $this->exec("INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES ({$id}, {$id}, {$titleId}, 1, '{$now}')");
        $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
            VALUES ({$id}, {$id}, '{$path}', '" . basename($path) . "', 'mkv', 1, 1, '{$now}')");
    }

    /** A movie with its one file, as a scan of a library of movies stores it. */
    protected function movie(int $id, string $path, ?int $tmdb): void
    {
        $now = self::NOW;
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, tmdb_id, created_at, updated_at)
            VALUES ({$id}, 'Movie {$id}', '" . dirname($path) . "', 'movie', " . ($tmdb ?? 'NULL') . ", '{$now}', '{$now}')");
        $this->exec("INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at) VALUES ({$id}, {$id}, 'media', '{$now}', '{$now}')");
        $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
            VALUES ({$id}, {$id}, '{$path}', '" . basename($path) . "', 'mkv', 1, 1, '{$now}')");
    }

    protected function match(int $entryId, string $service, string $providerId, string $state = 'sure', int $joined = 1, ?string $ids = null): void
    {
        $now = self::NOW;
        $this->exec("INSERT INTO metadataprovider_entry_matches (media_entry_id, service, state, provider_id, provider_ids_json, joined, created_at, updated_at)
            VALUES ({$entryId}, '{$service}', '{$state}', '{$providerId}', " . ($ids === null ? 'NULL' : "'{$ids}'") . ", {$joined}, '{$now}', '{$now}')");
    }

    protected function provider(int $titleId, int $connectionId, string $service, string $title, string $plot, int $ownKey, string $matchKind = 'source_id', int $conflict = 0): void
    {
        $now = self::NOW;
        $plotId = $plot === '' ? 'NULL' : (string) $this->sharedText($plot);
        $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, title, year, release_date, summary_id,
                own_key, episodes_own_key, fetched_at, episodes_fetched_at, created_at, updated_at)
            VALUES ({$titleId}, {$connectionId}, '{$service}', '9', '{$matchKind}', '{$title}', 2020, '2020-03-04', {$plotId},
                {$ownKey}, {$ownKey}, '{$now}', '{$now}', '{$now}', '{$now}')");
        if ($conflict === 1) {
            $this->exec("INSERT INTO media_title_id_conflicts (media_title_id, connection_id) VALUES ({$titleId}, {$connectionId})");
        }
    }

    protected function providerEpisode(int $titleId, int $connectionId, string $service, int $season, int $number, string $id, string $name, string $date, string $summary): void
    {
        $now = self::NOW;
        $summaryId = $summary === '' ? 'NULL' : (string) $this->sharedText($summary);
        $this->exec("INSERT INTO metadataprovider_entries (media_title_id, connection_id, service, season_number, episode_number, provider_id, name, air_date, summary_id, fetched_at, created_at, updated_at)
            VALUES ({$titleId}, {$connectionId}, '{$service}', {$season}, {$number}, '{$id}', '{$name}', '{$date}', {$summaryId}, '{$now}', '{$now}', '{$now}')");
    }

    /** A provider's season, `$joined` 1 where the episode map marked the files of its number as its episodes. */
    protected function providerSeason(int $titleId, int $connectionId, string $service, int $season, ?string $name, string $plot = '', int $joined = 1): void
    {
        $now = self::NOW;
        $plotId = $plot === '' ? 'NULL' : (string) $this->sharedText($plot);
        $this->exec("INSERT INTO metadataprovider_volumes (media_title_id, connection_id, service, season_number, name, summary_id, joined, fetched_at, created_at, updated_at)
            VALUES ({$titleId}, {$connectionId}, '{$service}', {$season}, " . ($name === null ? 'NULL' : "'{$name}'") . ", {$plotId}, {$joined}, '{$now}', '{$now}', '{$now}')");
    }

    protected function sharedText(string $value): int
    {
        $this->exec("INSERT INTO shared_strings (kind, hash, value) VALUES (2, " . crc32($value) . ", '{$value}')");

        return Cast::toInt($this->rows('SELECT MAX(id) AS id FROM shared_strings')[0]['id']);
    }
}
