<?php

declare(strict_types=1);

namespace Tests\Integration\Connections;

use App\Config\AppDataRoot;
use App\Config\Config;
use App\Connections\Registry\ConnectionTypes;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\MigrationLock;
use App\Core\Database\Migration\MigrationState;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteConnectionFactory;
use App\Core\Http\HttpClient;
use App\Core\Logging\LoggerInterface;
use App\Kernel\Bootstrap;
use App\Kernel\Definitions\ConnectionsDefinitions;
use App\Library\Merge\MetadataMergeService;
use App\Library\Merge\MetadataSourcePrecedence;
use App\Library\Models\ArtworkFlags;
use App\Library\Models\ArtworkKind;
use App\Library\Services\LibrariesAndConnectionsImport;
use App\Library\Statistics\LibraryStatisticsCalculator;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\MediaTable\Fields\MediaTableMetadata;
use App\Web\Config\GeneralSearchTypeCatalog;
use App\Web\Controllers\MediaArtworkController;
use App\Web\Controllers\PersonPhotoController;
use App\Web\Http\Request;
use App\Web\Models\GeneralSearchResult;
use App\Web\Models\MediaQueryState;
use App\Web\Presenters\LibraryVocabulary;
use App\Web\Query\MediaTableQueryBuilder;
use App\Web\Repositories\GeneralSearchRepository;
use App\Web\Services\TitleArtworkUrls;
use DI\Container;
use DI\ContainerBuilder;
use PHPUnit\Framework\TestCase;
use Tests\Support\Artwork\TinyImages;
use Tests\Support\Connections\FakeConnectionModule;
use Tests\Support\Connections\FakeServer\FakeServerArtworkSource;
use Tests\Support\Connections\FakeServer\FakeServerCastPhotoSource;
use Tests\Support\Connections\FakeServer\FakeServerModule;
use Tests\Support\Library\ConfigJsonLibraries;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A new media server gets artwork, cast photos, statistics coverage, search presence and the
 * linked-row filter from its module alone.
 *
 * `fakeserver` is installed through {@see FakeConnectionModule} beside
 * `ConnectionsDefinitions::MODULES`, with an artwork source and a cast photo source and no
 * other service. Each check builds the real container from every DI provider over a migrated
 * database, and restores the shipped catalog in `finally`.
 */
final class MediaServerArtworkExtensibilityTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** The memoized folds of the catalog, which a test that changes the catalog must reset. */
    private const array MEMOIZED_CATALOGS = [
        MediaColumnReferenceCatalog::class,
        LibraryVocabulary::class,
        MediaTableMetadata::class,
        MetadataMergeService::class,
    ];

    /** Every artwork kind, so a source that holds one passes the availability check. */
    private const int ALL_ART = ArtworkFlags::POSTER | ArtworkFlags::FANART | ArtworkFlags::BANNER;

    private string $root;
    private SqliteConnection $db;
    private Container $container;

    /** @var list<string> the precedence values the walk reads, as the setting stores them */
    private array $precedence = [];

    /** @var list<string> the URLs the real Plex sources requested */
    private array $plexRequests = [];

    /** A type the precedence setting cannot rank yet is asked after the ranked sources. */
    public function testAnUnrankedTypeServesArtworkAfterTheRankedServers(): void
    {
        $this->withFakeServer(function (): void {
            $this->precedence = ['servarr', 'plex', 'jellyfin', 'emby', 'mediainfo'];
            // Plex ranks first but reports no art, so the walk reaches the fake.
            $this->linkPlex(1, '500', 0);
            $this->linkFakeServer(1, 'fs-alpha', self::ALL_ART);

            $response = $this->service(MediaArtworkController::class)->proxy($this->artworkRequest(1, 'fanart'));

            self::assertSame(200, $response->getStatusCode());
            self::assertSame('fakeserver:fs-alpha:fanart', $response->getBody());
            self::assertSame([], $this->plexRequests, 'Plex reported no art, so it is never asked.');
            self::assertSame('fs-alpha', $this->fakeArtwork()->requests[0]['remote_id']);
        });
    }

    /** The walk asks each ranked source in order and stops at the first image. */
    public function testArtworkFollowsThePrecedenceOrder(): void
    {
        $this->withFakeServer(function (): void {
            $this->linkPlex(1, '500', self::ALL_ART);
            $this->linkFakeServer(1, 'fs-alpha', self::ALL_ART);
            $this->linkPlex(2, '501', self::ALL_ART);
            $this->linkFakeServer(2, 'fs-beta', self::ALL_ART);
            $controller = $this->service(MediaArtworkController::class);

            $this->precedence = ['fakeserver', 'plex', 'servarr', 'mediainfo'];
            $first = $controller->proxy($this->artworkRequest(1, 'poster'));
            self::assertSame('fakeserver:fs-alpha:poster', $first->getBody());
            self::assertSame([], $this->plexRequests, 'Plex ranks below the fake and is never asked.');

            $this->precedence = ['plex', 'fakeserver', 'servarr', 'mediainfo'];
            $second = $controller->proxy($this->artworkRequest(2, 'poster'));
            self::assertSame(TinyImages::jpeg(0x0a0b0c), $second->getBody());
            $asked = $this->plexRequests();
            self::assertStringEndsWith('/library/metadata/501', $asked[0] ?? '', 'Plex is asked for the version of its picture first.');
            self::assertStringEndsWith('/library/metadata/501/thumb', $asked[count($asked) - 1] ?? '');
            self::assertCount(1, $this->fakeArtwork()->requests, 'The fake ranks below Plex and is not asked for title 2.');
        });
    }

    /** A cast photo comes from the type's source, with the type's connections linked to the person. */
    public function testACastPhotoComesFromTheTypesSource(): void
    {
        $this->withFakeServer(function (): void {
            $this->linkPlex(1, '500', self::ALL_ART);
            $this->linkFakeServer(1, 'fs-alpha', self::ALL_ART);
            $now = '2026-10-13 00:00:00';
            self::assertTrue($this->db->exec("INSERT INTO people (id, name, photo_url, created_at, updated_at) VALUES (7, 'Ada', '/people/7/thumb', '{$now}', '{$now}')"));
            self::assertTrue($this->db->exec("INSERT INTO media_title_people (media_title_id, person_id, role_kind, created_at, updated_at) VALUES (1, 7, 'actor', '{$now}', '{$now}')"));

            $response = $this->service(PersonPhotoController::class)->proxy(new Request('GET', '/people/7/photo', [], [], [], ['id' => '7']));

            self::assertSame(200, $response->getStatusCode());
            self::assertSame('fakeserver-photo:fake_main', $response->getBody());
            self::assertSame([['url' => '/people/7/thumb', 'connections' => ['fake_main']]], $this->service(FakeServerCastPhotoSource::class)->requests);
            self::assertCount(1, $this->plexRequests, 'Plex is asked first in catalog order, and misses.');
        });
    }

    /** Statistics count the type's linked titles, and a title it alone holds joins the shelf with its poster. */
    public function testStatisticsCoverTheType(): void
    {
        $this->withFakeServer(function (): void {
            $this->linkFakeServer(1, 'fs-alpha', ArtworkFlags::POSTER);
            $libraryId = $this->db->querySingle('SELECT id FROM libraries LIMIT 1');
            self::assertIsInt($libraryId);

            $stats = $this->service(LibraryStatisticsCalculator::class)->computeStats($libraryId);

            $coverage = $stats['media_server_coverage'];
            self::assertIsArray($coverage);
            self::assertSame(['total' => 2, 'linked' => 1], $coverage['fakeserver'] ?? null);
            $recentTitles = $stats['recently_added_titles'];
            self::assertIsArray($recentTitles);
            /** @var array<int, array<string, mixed>> $recent */
            $recent = array_column($recentTitles, null, 'id');
            self::assertArrayHasKey(1, $recent, 'A title the fake alone holds joins the shelf.');
            $artwork = $this->service(TitleArtworkUrls::class)->forTitle(1, [ArtworkKind::Poster, ArtworkKind::Banner]);
            self::assertSame('/media/1/artwork?type=poster', $artwork->url('poster'), 'The fake holds the poster.');
            self::assertSame('', $artwork->url('banner'), 'The fake reports no banner, and no other source is linked.');
        });
    }

    /** The artwork authority counts the type as a source of the posters a search's hits show. */
    public function testSearchHitsTakeTheTypesPoster(): void
    {
        $this->withFakeServer(function (): void {
            $this->linkFakeServer(1, 'fs-alpha', ArtworkFlags::POSTER);

            $result = $this->service(GeneralSearchRepository::class)->search('Alpha', GeneralSearchTypeCatalog::parse(null), 10);

            self::assertTrue($result->isSuccess(), $result->getMessage());
            $hits = array_values(array_filter(
                $result->getValue()['items'],
                static fn(GeneralSearchResult $hit): bool => $hit->mediaTitleId === 1,
            ));
            self::assertNotSame([], $hits);
            self::assertSame([1 => '/media/1/artwork?type=poster'], $this->service(TitleArtworkUrls::class)->posters([1]));
            $this->db->exec("UPDATE mediaserver_titles SET artwork_flags = 0 WHERE service = 'fakeserver'");
            self::assertSame([1 => ''], $this->service(TitleArtworkUrls::class)->posters([1]), 'The fake proves the poster absent and nothing else holds one.');
        });
    }

    /** The media table's linked-row filter selects the files of the titles the type holds. */
    public function testTheLinkedRowFilterSelectsTheTypesTitles(): void
    {
        $this->withFakeServer(function (): void {
            $this->linkFakeServer(1, 'fs-alpha', null);

            $state = new MediaQueryState();
            $state->q = '';
            $state->type = 'all';
            $state->sort = 'created_at';
            $state->dir = 'desc';
            $state->page = 1;
            $state->perPage = 200;
            $state->view = 'flat';
            $state->path = '';
            $state->activeLibraryIds = [];
            $state->mode = 'paged';
            $state->filterRules = [['source' => 'fakeserver_title', 'field' => 'linked', 'operator' => 'eq', 'values' => ['linked']]];
            $query = (new MediaTableQueryBuilder())->buildDataQuery($state, ['file.filename']);
            self::assertStringContainsString("service = 'fakeserver'", $query->sql);

            $statement = $this->db->prepare($query->sql);
            self::assertNotFalse($statement, $this->db->lastErrorMsg());
            foreach ($query->bindings as $name => [$value, $type]) {
                $statement->bindValue($name, $value, $type);
            }
            $result = $statement->execute();
            self::assertNotFalse($result, $this->db->lastErrorMsg());
            $files = [];
            while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
                $files[] = $row['id'] ?? null;
            }
            $result->finalize();
            $statement->close();
            self::assertSame([1], $files, 'Only Alpha is linked to the fake.');
        });
    }

    /**
     * Installs `fakeserver` with its artwork and cast photo sources, builds the container and
     * runs the check, then restores the shipped catalog and its memoized folds whatever happens.
     */
    private function withFakeServer(\Closure $check): void
    {
        $previousDataDir = getenv(AppDataRoot::ENV_VAR);
        FakeConnectionModule::$descriptors = FakeServerModule::descriptors();
        FakeConnectionModule::$services = [FakeServerArtworkSource::class, FakeServerCastPhotoSource::class];
        ConnectionTypes::install([...ConnectionsDefinitions::MODULES, FakeConnectionModule::class]);
        self::resetMemoizedCatalogs();
        try {
            $this->boot();
            $check();
        } finally {
            unset($this->container);
            if (isset($this->db)) {
                $this->db->close();
            }
            gc_collect_cycles();
            putenv($previousDataDir === false ? AppDataRoot::ENV_VAR : AppDataRoot::ENV_VAR . '=' . $previousDataDir);
            AppDataRoot::resetForTests();
            FakeConnectionModule::$descriptors = [];
            FakeConnectionModule::$services = [];
            ConnectionTypes::install(ConnectionsDefinitions::MODULES);
            self::resetMemoizedCatalogs();
        }
    }

    /** A data root with a Plex and a fakeserver connection, one library and two titles. */
    private function boot(): void
    {
        $this->root = str_replace('\\', '/', $this->createTemporaryDirectory('media-server-artwork-extensibility'));
        $movies = $this->root . '/Movies';
        mkdir($this->root . '/trash');
        mkdir($movies);
        putenv(AppDataRoot::ENV_VAR . '=' . $this->root);
        AppDataRoot::resetForTests();
        file_put_contents($this->root . '/config.json', json_encode([
            'schema_version' => 4,
            'global_config'  => ['db_dir' => $this->root, 'trash_dir' => $this->root . '/trash', 'library_cache_size_mb' => 0],
            'connections'    => [
                'plex_main' => ['id' => 'plex_main', 'name' => 'Plex Main', 'type' => 'plex', 'address' => '127.0.0.1', 'api_key' => 'plex-token'],
                'fake_main' => ['id' => 'fake_main', 'name' => 'FakeServer Main', 'type' => FakeServerModule::TYPE, 'address' => '127.0.0.1', 'api_key' => 'fake-key'],
            ],
            'libraries'      => [
                ['id' => 'movies', 'name' => 'Movies', 'paths' => [['path' => $movies, 'media_type' => 'movie']]],
            ],
        ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . "\n");

        $logger = new SpyLogger();
        $this->db = new SqliteConnection($this->root . '/tabularr.db');
        (new SqliteConnectionFactory())->configure($this->db, $logger);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $main->method('getDatabasePath')->willReturn($this->root . '/tabularr.db');
        $runtime = new RuntimeDatabase($logger, $this->root);
        $schema = new CacheSchema($logger);
        (new SchemaMigrator(
            new \App\Core\Utils\SystemMonotonicClock(),
            $main,
            $logger,
            $runtime,
            $schema,
            new MigrationState($this->root . '/migration.json'),
            new MigrationLock($this->root . '/migration.lock'),
        ))->migrate();

        $this->precedence = ['servarr', 'plex', 'jellyfin', 'emby', 'mediainfo'];
        $this->plexRequests = [];
        $precedence = self::createStub(MetadataSourcePrecedence::class);
        $precedence->method('resolveValues')->willReturnCallback(fn(): array => $this->precedence);
        $http = self::createStub(HttpClient::class);
        $http->method('get')->willReturnCallback(function (string $url): array {
            $this->plexRequests[] = $url;
            $found = str_contains($url, '/library/metadata/');
            return ['ok' => $found, 'status' => $found ? 200 : 404, 'body' => $found ? TinyImages::jpeg(0x0a0b0c) : '', 'error' => null, 'errno' => 0, 'content_type' => $found ? 'image/jpeg' : ''];
        });

        $builder = new ContainerBuilder();
        $builder->addDefinitions(array_merge(...array_values((new Bootstrap())->definitionSources())));
        $builder->addDefinitions([
            MainDatabase::class             => $main,
            Config::class                   => new Config([], $this->root . '/config.json'),
            LoggerInterface::class          => $logger,
            RuntimeDatabase::class          => $runtime,
            CacheSchema::class              => $schema,
            MetadataSourcePrecedence::class => $precedence,
            HttpClient::class               => $http,
        ]);
        $this->container = $builder->build();

        $sync = $this->service(LibrariesAndConnectionsImport::class)->replace(ConfigJsonLibraries::of($this->service(Config::class)));
        self::assertTrue($sync->isSuccess(), $sync->getMessage());
        foreach ([1 => 'Alpha', 2 => 'Beta'] as $id => $name) {
            $this->seedTitle($id, $name, $movies);
        }
    }

    private function seedTitle(int $id, string $name, string $movies): void
    {
        $path = $movies . '/' . $name;
        $file = $path . '/' . strtolower($name) . '.mkv';
        $libraryId = $this->db->querySingle('SELECT id FROM libraries LIMIT 1');
        self::assertIsInt($libraryId, 'The config sync wrote no library row.');
        $now = '2026-10-13 00:00:00';
        $normalized = strtolower($name);
        self::assertTrue($this->db->exec("INSERT INTO media_titles (id, title, title_normalized, title_path, kind, created_at, updated_at) VALUES ({$id}, '{$name}', '{$normalized}', '{$path}', 'movie', '{$now}', '{$now}')"));
        self::assertTrue($this->db->exec("INSERT INTO media_items (id, media_title_id, created_at, updated_at) VALUES ({$id}, {$id}, '{$now}', '{$now}')"));
        self::assertTrue($this->db->exec("INSERT INTO media_files (id, media_item_id, library_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES ({$id}, {$id}, {$libraryId}, '{$file}', '" . basename($file) . "', 'mkv', 7, 1, '{$now}')"));
    }

    private function linkPlex(int $titleId, string $ratingKey, ?int $artworkFlags): void
    {
        $this->link('plex_main', 'plex', $titleId, $ratingKey, $artworkFlags);
    }

    private function linkFakeServer(int $titleId, string $remoteId, ?int $artworkFlags): void
    {
        $this->link('fake_main', FakeServerModule::TYPE, $titleId, $remoteId, $artworkFlags);
    }

    private function link(string $configKey, string $service, int $titleId, string $remoteId, ?int $artworkFlags): void
    {
        $connectionId = $this->db->querySingle("SELECT id FROM connections WHERE config_key = '{$configKey}'");
        self::assertIsInt($connectionId, 'The config sync wrote no row for ' . $configKey . '.');
        $flags = $artworkFlags === null ? 'NULL' : (string) $artworkFlags;
        $now = '2026-10-13 00:00:00';
        self::assertTrue($this->db->exec(
            "INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, library_type, remote_id, artwork_flags, remote_added_at, created_at, updated_at)
             VALUES ({$titleId}, {$connectionId}, '{$service}', 'lib', 'movie', '{$remoteId}', {$flags}, '{$now}', '{$now}', '{$now}')",
        ), $this->db->lastErrorMsg());
    }

    private function artworkRequest(int $titleId, string $kind): Request
    {
        return new Request('GET', '/media/' . $titleId . '/artwork', ['type' => $kind], [], [], ['id' => (string) $titleId]);
    }

    /** @return list<string> read through a call, which an earlier assertion on the property cannot narrow */
    private function plexRequests(): array
    {
        return $this->plexRequests;
    }

    private function fakeArtwork(): FakeServerArtworkSource
    {
        return $this->service(FakeServerArtworkSource::class);
    }

    /**
     * @template T of object
     * @param class-string<T> $class
     * @return T
     */
    private function service(string $class): object
    {
        $service = $this->container->get($class);
        self::assertInstanceOf($class, $service);

        return $service;
    }

    private static function resetMemoizedCatalogs(): void
    {
        foreach (self::MEMOIZED_CATALOGS as $class) {
            foreach ((new \ReflectionClass($class))->getProperties(\ReflectionProperty::IS_STATIC) as $property) {
                if (str_ends_with($property->getName(), 'Memo')) {
                    $property->setValue(null, null);
                }
            }
        }
    }
}
