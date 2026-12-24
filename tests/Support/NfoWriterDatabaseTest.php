<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Config\Model\Library;
use App\Config\Model\LibraryPath;
use App\Config\Registry\LibraryRegistry;
use App\Core\Database\SharedStrings;
use App\Core\Files\FileTransfer;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Artwork\ProviderArtworkSources;
use App\Library\Merge\MediaTitleOwedMergeRepository;
use App\Library\Merge\MetadataMergeService;
use App\Library\Merge\MetadataSourcePrecedence;
use App\Library\MetadataChoices\LibraryPathChoices;
use App\Library\MetadataChoices\MetadataChoiceResolver;
use App\Library\MetadataChoices\TitleMetadataChoiceRepository;
use App\Library\Owed\OwedWorkLedger;
use App\Library\Scanner\TitleMetadataParser;
use App\MediaServer\Repositories\MediaServerNfoEchoRepository;
use App\MetadataProvider\MetadataProviderArtwork;
use App\MetadataProvider\MetadataProviderArtworkRegistry;
use App\MetadataProvider\MetadataProviderIdChanges;
use App\MetadataProvider\MetadataProviderTitles;
use App\MetadataProvider\MetadataProviderTitlesRegistry;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\Nfo\Source\NfoSource;
use App\Nfo\Storage\NfoFileRepository;
use App\Nfo\Storage\NfoIdChanges;
use App\Nfo\Storage\NfoJoin;
use App\Nfo\Storage\NfoTitleIdRepository;
use App\Nfo\Storage\NfoValueWriter;
use App\Nfo\Writing\NfoDisk;
use App\Nfo\Writing\NfoPlan;
use App\Nfo\Writing\NfoPlanner;
use App\Nfo\Writing\NfoPosterAddresses;
use App\Nfo\Writing\NfoSheetLoader;
use App\Nfo\Writing\NfoTarget;
use App\Nfo\Writing\NfoTargets;
use App\Nfo\Writing\NfoWriteOptions;
use App\Nfo\Writing\NfoWriter;
use App\Nfo\Writing\NfoWrittenRepository;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\Files\NfoWriteGates;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A movie and a series on disk and in the real schema, with Sonarr, Radarr, Plex, Jellyfin, and TMDB
 * connected, and the writer over them. Only the provider's own service is a stand-in.
 *
 * The series is title 1 with the episodes S01E01 (entry 21) and S01E02 (entry 22), and the movie is title 2.
 */
abstract class NfoWriterDatabaseTest extends LibraryMutationDatabaseTest
{
    use CreatesTemporaryDirectories;

    protected const string NOW = '2026-11-25 12:00:00';

    protected string $show;

    protected string $movie;

    /** The album's folder, which {@see album()} makes. */
    protected string $album;

    protected string $trash;

    protected bool $readsNfo = false;

    /** Whether Allow Tabularr to Write NFO Files is on for the writer. */
    protected bool $nfoWriting = true;

    /** The installation the writer runs as. */
    protected string $installation = FixedInstallationId::ID;

    /** Where the writer runs, see {@see \App\Config\InstallationId::place()}. */
    protected string $place = FixedInstallationId::PLACE;

    private int $summaryId = 100;

    protected function setUp(): void
    {
        parent::setUp();
        $root = PathNormalizer::normalize($this->createTemporaryDirectory('nfo-writer'));
        $this->show = $root . '/Series/Firefly (2002)';
        $this->movie = $root . '/Movies/Alien (1979)';
        $this->trash = $root . '/trash';
        $this->album = $root . '/Music/Lanternfish/First Light (2001)';
        foreach ([$this->show . '/Season 01', $this->movie, $this->trash] as $folder) {
            mkdir($folder, 0o777, true);
        }
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'sonarr-1', 'Sonarr', 'sonarr'), (2, 'plex-1', 'Plex', 'plex'), (3, 'jellyfin-1', 'Jellyfin', 'jellyfin'), (4, 'tmdb-1', 'TMDB', 'themoviedb'), (5, 'radarr-1', 'Radarr', 'radarr')");
        $this->insert('media_titles', ['id' => 1, 'title' => 'Firefly', 'title_path' => $this->show, 'kind' => 'series']);
        $this->insert('media_titles', ['id' => 2, 'title' => 'Alien', 'title_path' => $this->movie, 'kind' => 'movie']);
        $this->insert('media_volumes', ['id' => 11, 'media_title_id' => 1, 'number' => 1]);
        foreach ([1 => 'Serenity', 2 => 'The Train Job'] as $number => $name) {
            $this->insert('media_entries', ['id' => 20 + $number, 'media_volume_id' => 11, 'media_title_id' => 1, 'number' => $number]);
            $this->video('Firefly (2002) - S01E0' . $number . ' - ' . $name . '.mkv', [$number]);
        }
        $this->insert('media_items', ['id' => 50, 'media_title_id' => 2, 'kind' => 'media']);
        $this->mediaFile(50, $this->movie . '/Alien (1979).mkv');
    }

    protected function tearDown(): void
    {
        parent::tearDown();
    }

    /** @param list<int> $numbers The episodes of season 1 the video holds. */
    protected function video(string $name, array $numbers): string
    {
        $item = 30 + (int) $this->db->querySingle('SELECT COUNT(*) FROM media_items');
        $this->insert('media_items', ['id' => $item, 'media_title_id' => 1, 'kind' => 'media']);
        foreach ($numbers as $index => $number) {
            $this->exec("INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES (" . (20 + $number) . ", {$item}, 1, " . ($index + 1) . ", 'n')");
        }

        return $this->mediaFile($item, $this->show . '/Season 01/' . $name);
    }

    protected function mediaFile(int $item, string $path): string
    {
        file_put_contents($path, 'video');
        $this->exec("INSERT INTO media_files (media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES ({$item}, '" . $path . "', '" . basename($path) . "', 'mkv', 5, 1, 'n')");

        return $path;
    }

    /** Sonarr's values of the series and its two episodes. */
    protected function sonarr(string $plot = 'A crew takes any job.'): void
    {
        $this->insert('mediamanager_titles', [
            'id' => 1, 'media_title_id' => 1, 'connection_id' => 1, 'service' => 'sonarr', 'title' => 'Firefly', 'year' => 2002, 'release_date' => '2002-09-20', 'status' => 'ended',
            'tvdb_id' => 78874, 'tmdb_id' => 1437, 'imdb_id' => 'tt0303461', 'certification' => 'TV-14', 'genres_json' => '["Drama","Science Fiction"]', 'studio' => 'FOX',
            'rating_imdb' => 9.0, 'duration' => 2700, 'summary_id' => $this->summary($plot),
        ]);
        foreach ([1 => ['Serenity', '2002-12-20'], 2 => ['The Train Job', '2002-09-20']] as $number => [$name, $date]) {
            $this->insert('mediamanager_entries', ['media_entry_id' => 20 + $number, 'connection_id' => 1, 'service' => 'sonarr', 'title' => $name, 'release_date' => $date, 'summary_id' => $this->summary('Plot of ' . $name . '.')]);
        }
    }

    protected function summary(string $text): int
    {
        $id = ++$this->summaryId;
        $this->insert('shared_strings', ['id' => $id, 'kind' => SharedStrings::KIND_OVERVIEW, 'hash' => SharedStrings::hash($text), 'value' => $text]);

        return $id;
    }

    /** @param array<string, int|float|string|null> $values */
    protected function insert(string $table, array $values): void
    {
        $columns = array_column($this->rows("SELECT name FROM pragma_table_info('{$table}')"), 'name');
        foreach (['created_at', 'updated_at'] as $column) {
            if (in_array($column, $columns, true)) {
                $values[$column] ??= self::NOW;
            }
        }
        $literals = array_map(static fn(int|float|string|null $value): string => match (true) {
            $value === null   => 'NULL',
            is_string($value) => "'" . str_replace("'", "''", $value) . "'",
            default           => (string) $value,
        }, $values);
        $this->exec("INSERT INTO {$table} (" . implode(', ', array_keys($values)) . ') VALUES (' . implode(', ', $literals) . ')');
    }

    protected function credit(string $role, string $name, string $character = '', ?int $connection = null): void
    {
        $id = 200 + (int) $this->db->querySingle('SELECT COUNT(*) FROM people');
        $this->insert('people', ['id' => $id, 'name' => $name]);
        $this->insert('media_title_people', ['media_title_id' => 1, 'person_id' => $id, 'role_kind' => $role, 'character_name' => $character === '' ? null : $character, 'provider_connection_id' => $connection]);
    }

    protected function seriesFile(): string
    {
        return $this->show . '/tvshow.nfo';
    }

    protected function episodeFile(int $number = 1): string
    {
        return $this->show . '/Season 01/Firefly (2002) - S01E0' . $number . ' - ' . [1 => 'Serenity', 2 => 'The Train Job'][$number] . '.nfo';
    }

    /**
     * Plans the series' own file.
     *
     * @phpstan-impure
     */
    protected function planSeries(NfoWriteOptions $options = new NfoWriteOptions(), ?NfoWriter $writer = null): NfoPlan
    {
        $target = self::value($this->targets()->series($this->show));
        self::assertInstanceOf(NfoTarget::class, $target);

        return self::value(($writer ?? $this->writer())->plan($target, $options));
    }

    /** Plans a video's file, the one of the name the options choose. */
    protected function planVideo(string $path, NfoWriteOptions $options = new NfoWriteOptions()): NfoPlan
    {
        $targets = self::value($this->targets()->ofVideo($path, $options->movieNfo));
        self::assertNotSame([], $targets);

        return self::value($this->writer()->plan($targets[0], $options));
    }

    protected function planEpisode(int $number = 1, NfoWriteOptions $options = new NfoWriteOptions()): NfoPlan
    {
        return $this->planVideo(substr($this->episodeFile($number), 0, -4) . '.mkv', $options);
    }

    /** Carries a plan out and answers where the replaced file went. */
    protected function write(NfoPlan $plan): string
    {
        return self::value($this->writer()->carryOut($plan));
    }

    protected function merged(int $titleId = 1): void
    {
        self::value($this->merge()->mergeTitles([$titleId]));
    }

    protected function writer(?FileTransfer $files = null): NfoWriter
    {
        $disk = $this->disk($files);

        return new NfoWriter(
            new NfoSheetLoader($this->main, $this->logger, $this->factory, $this->merge(), new MetadataProviderTitlesRegistry(['themoviedb' => $this->provider(ExternalIdScheme::Tmdb), 'thetvdb' => $this->provider(ExternalIdScheme::Tvdb)]), $this->posterAddresses()),
            new NfoPlanner($disk, $this->written()),
            $disk,
            $this->written(),
            new ResultHandler($this->logger),
        );
    }

    /**
     * The posters the providers' rows name: the title's, by season, and by season and episode as `s1e1`.
     *
     * @var array{title?: list<array{type: string, poster_path: string}>, seasons?: array<int, list<array{type: string, path: string}>>, episodes?: array<string, list<array{type: string, path: string}>>}
     */
    protected array $artwork = [];

    protected function posterAddresses(): NfoPosterAddresses
    {
        $sources = self::createStub(ProviderArtworkSources::class);
        $row = static fn(array $r): array => $r + ['connection_id' => 4, 'config_key' => 'tmdb-1', 'backdrop_path' => '', 'banner_path' => '', 'poster_path' => '', 'path' => ''];
        $sources->method('title')->willReturnCallback(fn(): array => array_map($row, $this->artwork['title'] ?? []));
        $sources->method('season')->willReturnCallback(fn(int $title, int $season): array => array_map($row, $this->artwork['seasons'][$season] ?? []));
        $sources->method('episode')->willReturnCallback(fn(int $title, int $season, int $episode): array => array_map($row, $this->artwork['episodes']['s' . $season . 'e' . $episode] ?? []));
        $artwork = new class implements MetadataProviderArtwork {
            public function types(): array
            {
                return ['themoviedb', 'thetvdb'];
            }

            public function fetchTitleArt(\App\Connections\Registry\Connection $connection, string $path, \App\Library\Models\ArtworkKind $kind, bool $original = false, ?\App\ImageCache\ArtworkFetchDiagnostics $diagnostics = null): ?\App\ImageCache\CoverImage
            {
                return null;
            }

            public function fetchEpisodeStill(\App\Connections\Registry\Connection $connection, string $path): ?\App\ImageCache\CoverImage
            {
                return null;
            }

            public function fetchPersonPhoto(\App\Connections\Registry\Connection $connection, string $path, ?\App\ImageCache\ArtworkFetchDiagnostics $diagnostics = null): ?\App\ImageCache\CoverImage
            {
                return null;
            }

            public function publicAddress(string $path): ?string
            {
                return preg_match('~^/[a-z0-9]+\.jpg$~', $path) === 1 ? 'https://image.example/p' . $path : null;
            }
        };

        return new NfoPosterAddresses($this->main, $this->logger, $this->factory, $sources, new MetadataProviderArtworkRegistry(['themoviedb' => $artwork, 'thetvdb' => $artwork]));
    }

    protected function targets(): NfoTargets
    {
        return new NfoTargets($this->main, $this->logger, $this->factory, $this->disk());
    }

    protected function disk(?FileTransfer $files = null): NfoDisk
    {
        return new NfoDisk(
            $files ?? ($this->nfoWriting ? FileTransferFactory::sameDevice() : FileTransferFactory::nfoWritingOff()),
            new FlatTrashPathProvider(fn(): string => $this->trash),
            new ResultHandler($this->logger),
            new FixedInstallationId($this->installation, $this->place),
            $this->nfoWriting ? NfoWriteGates::on() : NfoWriteGates::off(),
        );
    }

    protected function written(): NfoWrittenRepository
    {
        $owed = new MediaTitleOwedMergeRepository($this->main, $this->logger, $this->factory, new OwedWorkLedger($this->main, $this->logger, $this->factory));
        $providers = self::createStub(MetadataProviderIdChanges::class);
        $providers->method('nfoIdsChanged')->willReturn(Result::success());
        $providers->method('nfoOrdersChanged')->willReturn(Result::success());

        return new NfoWrittenRepository(
            $this->main,
            $this->logger,
            $this->factory,
            new NfoFileRepository($this->main, $this->logger, $this->factory),
            new NfoJoin($this->main, $this->logger, $this->factory, $owed),
            new NfoIdChanges(new NfoTitleIdRepository($this->main, FixedLibraryRegistry::of($this->libraries()), $this->logger, $this->factory), $providers, $owed),
            new NfoValueWriter($this->main, $this->logger, $this->factory),
            $owed,
            $this->transaction,
            new ResultHandler($this->logger),
        );
    }

    protected function merge(): MetadataMergeService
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
            nfoSource: new NfoSource(FixedLibraryRegistry::of($this->libraries()), $this->main, $this->logger, $this->factory, new ResultHandler($this->logger)),
            nfoEchoes: new MediaServerNfoEchoRepository($this->main, $this->factory, $this->logger, self::createStub(MetadataProviderIdChanges::class)),
        );
    }

    /** @return list<Library> */
    protected function libraries(): array
    {
        return [new Library('lib', 'Lib', '', [
            new LibraryPath(dirname($this->show), 'series', 1, null, false, readNfo: $this->readsNfo),
            new LibraryPath(dirname($this->movie), 'movie', 1, null, false, readNfo: $this->readsNfo),
            new LibraryPath(dirname($this->album, 2), 'music', 2, null, false, readNfo: $this->readsNfo),
        ])];
    }

    /** The album, title 3, with Lidarr as connection 6, Emby as 7, and one track whose tags name its release. */
    protected function album(): void
    {
        mkdir($this->album, 0o777, true);
        $this->insert('connections', ['id' => 6, 'config_key' => 'lidarr-1', 'name' => 'Lidarr', 'type' => 'lidarr']);
        $this->insert('connections', ['id' => 7, 'config_key' => 'emby-1', 'name' => 'Emby', 'type' => 'emby']);
        $this->insert('media_titles', ['id' => 3, 'title' => 'First Light', 'title_path' => $this->album, 'kind' => 'album', 'artist' => 'Lanternfish']);
        $this->track(1, ['album' => 'First Light', 'musicbrainz_release_id' => '33333333-3333-4333-8333-333333333333']);
    }

    /** @param array<string, string> $tags */
    protected function track(int $number, array $tags): string
    {
        $item = 79 + $number;
        $this->insert('media_items', ['id' => $item, 'media_title_id' => 3, 'kind' => 'media']);
        $path = $this->album . '/0' . $number . '.flac';
        file_put_contents($path, 'audio');
        $this->insert('media_files', ['id' => $item, 'media_item_id' => $item, 'file_path' => $path, 'filename' => basename($path), 'file_extension' => 'flac', 'file_size' => 5, 'file_mtime' => 1, 'created_at' => 'n']);
        if ($tags !== []) {
            $this->insert('mediainfo_music_tags', ['media_file_id' => $item, ...$tags]);
        }

        return $path;
    }

    protected function provider(ExternalIdScheme $scheme): MetadataProviderTitles
    {
        $provider = self::createStub(MetadataProviderTitles::class);
        $provider->method('idScheme')->willReturn($scheme);

        return $provider;
    }

    /**
     * @template T
     * @param Result<T> $result
     * @return T
     */
    protected static function value(Result $result): mixed
    {
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return $result->getValue();
    }
}
