<?php

declare(strict_types=1);

namespace Tests\Support\Web;

use App\Config\AppDataRoot;
use App\Config\Config;
use App\Config\ConfigSchema;
use App\Config\Model\LibraryPath;
use App\Config\Registry\LibraryRegistry;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\MigrationLock;
use App\Core\Database\Migration\MigrationState;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Kernel\Definitions;
use App\Web\Http\Response;
use App\Web\Templating\ViewRenderer;
use DI\Container;
use DI\ContainerBuilder;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\Library\LiveFileCounts;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\StubConnectionRegistry;
use Tests\Support\Tasks\MigratedDatabaseFiles;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Builds controller collaborators over a migrated library and the application views. */
abstract class ControllerDatabaseTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use SeedsMediaTableRows {
        insert as protected;
        seedFile as protected;
        seedTitle as protected;
        seedGeneral as protected;
    }

    protected string $root;
    protected string $libraryPath;
    protected SqliteConnection $db;
    private Container $container;
    protected Config $config;
    private RuntimeDatabase $runtime;
    private string|false $previousDataDir;
    private mixed $previousSession;
    private bool $hadSession;

    protected function setUp(): void
    {
        $this->root = str_replace('\\', '/', $this->createTemporaryDirectory('detail-controller'));
        $this->libraryPath = $this->root . '/Library';
        mkdir($this->libraryPath);
        mkdir($this->root . '/trash');
        $this->previousDataDir = getenv(AppDataRoot::ENV_VAR);
        putenv(AppDataRoot::ENV_VAR . '=' . $this->root);
        AppDataRoot::resetForTests();
        $this->hadSession = isset($_SESSION);
        $this->previousSession = $_SESSION ?? null;
        $_SESSION = ['_csrf_token' => 'controller-token'];
        file_put_contents($this->root . '/config.json', json_encode([
            'schema_version' => ConfigSchema::VERSION,
            'global_config' => ['db_dir' => $this->root, 'trash_dir' => $this->root . '/trash', 'library_cache_size_mb' => 0],
        ], JSON_THROW_ON_ERROR) . "\n");
        $this->config = new Config([], $this->root . '/config.json');
        $logger = new SpyLogger();
        MigratedDatabaseFiles::putInto($this->root, 'app');
        $this->db = new SqliteConnection($this->root . '/tabularr.db');
        (new \App\Core\Database\SqliteConnectionFactory())->configure($this->db, self::createStub(\App\Core\Logging\LoggerInterface::class));
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $main->method('getDatabasePath')->willReturn($this->root . '/tabularr.db');
        $this->runtime = new RuntimeDatabase($logger, $this->root);
        $schema = new CacheSchema($logger);
        (new SchemaMigrator(
            new \App\Core\Utils\SystemMonotonicClock(),
            $main,
            $logger,
            $this->runtime,
            $schema,
            new MigrationState($this->root . '/migration.json'),
            new MigrationLock($this->root . '/migration.lock'),
        ))->migrate();
        MigratedDatabaseFiles::keep($this->root, $this->db, 'app');
        $builder = new ContainerBuilder();
        $builder->addDefinitions(array_merge(
            Definitions\BackupDefinitions::definitions(),
            Definitions\ConnectionsDefinitions::definitions(),
            Definitions\CoreDefinitions::definitions(),
            Definitions\MediaInfoDefinitions::definitions(),
            Definitions\LibraryDefinitions::definitions(),
            Definitions\MediaServerDefinitions::definitions(),
            Definitions\MetadataProviderDefinitions::definitions(),
            Definitions\MediaProcessingDefinitions::definitions(),
            Definitions\RealtimeDefinitions::definitions(),
            Definitions\TasksDefinitions::definitions(),
            Definitions\UpdatesDefinitions::definitions(),
            Definitions\WebDefinitions::definitions(),
            Definitions\MediaManagerDefinitions::definitions(),
        ));
        $builder->addDefinitions([
            MainDatabase::class => $main, Config::class => $this->config, LoggerInterface::class => $logger,
            RuntimeDatabase::class => $this->runtime, CacheSchema::class => $schema,
            LibraryRegistry::class => FixedLibraryRegistry::withPaths([new LibraryPath($this->libraryPath, 'series', 1, null, false)]),
            ConnectionRegistry::class => StubConnectionRegistry::empty(),
        ]);
        $builder->addDefinitions($this->definitionOverrides());
        $this->container = $builder->build();
        $renderer = $this->service(ViewRenderer::class);
        $renderer->setGlobal('mediaRowPresenterFactory', $this->service(\App\Web\Presenters\MediaRowPresenterFactory::class));
        $renderer->setGlobal('titlePathResolver', $this->service(\App\Library\Paths\TitlePathResolver::class));
        $renderer->setGlobal('byteFormatter', $this->service(\App\Core\Utils\ByteFormatter::class));
        $renderer->setGlobal('dateFormatter', $this->service(\App\Core\Utils\DateFormatterFactory::class)->create());
        $this->insert('libraries', ['id' => 1, 'config_key' => 'small', 'name' => 'Small library']);
        $this->insert('library_paths', ['library_id' => 1, 'path' => $this->libraryPath]);
        mkdir($this->libraryPath . '/Example');
        $this->seedTitle(1, 'Example & Friends', $this->libraryPath . '/Example', ['kind' => 'series', 'release_year' => 2026]);
        $this->seedFile(1, 1, $this->libraryPath . '/Example/episode.mkv');
        $this->seedFile(2, 1, $this->libraryPath . '/Example/old.mkv', '2026-09-01 00:00:00');
        $this->seedFile(3, 1, $this->libraryPath . '/Example/unscanned.mkv');
        $this->db->exec('UPDATE media_files SET library_id = 1');
        file_put_contents($this->libraryPath . '/Example/episode.mkv', 'fixture');
        $this->seedGeneral(1, 'Matroska', 120.0);
        $this->insert('mediainfo_video_tracks', ['media_file_id' => 1, 'stream_order' => 0, 'unique_id' => 'video-uid', 'format' => 'AVC', 'width' => 1920, 'height' => 1080]);
        $this->insert('mediainfo_audio_tracks', ['media_file_id' => 1, 'stream_order' => 1, 'unique_id' => 'audio-uid', 'format' => 'AAC', 'language' => 'eng', 'title' => 'Main & audio']);
        $this->insert('mediainfo_text_tracks', ['media_file_id' => 1, 'stream_order' => 2, 'format' => 'UTF-8', 'language' => 'eng']);
    }

    /** @return array<string, mixed> Container entries that replace the application's. */
    protected function definitionOverrides(): array
    {
        return [];
    }

    protected function tearDown(): void
    {
        if (isset($this->container)) {
            unset($this->container);
        }
        if (isset($this->db)) {
            $this->db->setAuthorizer(null);
            LiveFileCounts::assertKeptWhereCounted($this->db);
            $this->db->close();
        }
        unset($this->runtime);
        gc_collect_cycles();
        if (isset($this->previousDataDir)) {
            putenv($this->previousDataDir === false ? AppDataRoot::ENV_VAR : AppDataRoot::ENV_VAR . '=' . $this->previousDataDir);
            AppDataRoot::resetForTests();
        }
        if ($this->hadSession) {
            $_SESSION = $this->previousSession;
        } else {
            unset($_SESSION);
        }
        parent::tearDown();
    }

    /**
     * @template T of object
     * @param class-string<T> $class
     * @return T
     */
    protected function service(string $class): object
    {
        $service = $this->container->get($class);
        if (!$service instanceof $class) {
            self::fail('The container does not resolve ' . $class);
        }
        return $service;
    }

    /** Replaces an environment boundary before the controller resolves it. */
    protected function replaceService(string $class, object $service): void
    {
        $this->container->set($class, $service);
    }

    /** Reads a JSON response field without hiding a missing field behind a default. */
    protected function responseValue(Response $response, string $path): mixed
    {
        $value = json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        foreach (explode('.', $path) as $key) {
            if (!is_array($value) || !array_key_exists($key, $value)) {
                return null;
            }
            $value = $value[$key];
        }
        return $value;
    }

    /**
     * @param list<string> $contains
     * @param list<string> $absent
     * @param list<string> $visible
     */
    protected function assertHtml(Response $response, int $status, array $contains, array $absent = [], array $visible = []): void
    {
        $withoutScripts = preg_replace('~<script\b[^>]*>.*?</script>~s', '', $response->getBody()) ?? '';
        $text = html_entity_decode(strip_tags($withoutScripts), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        self::assertSame([$status, 'text/html; charset=UTF-8', array_fill(0, count($contains), true), array_fill(0, count($absent), false), array_fill(0, count($visible), true)], [
            $response->getStatusCode(), $response->getHeaders()['Content-Type'] ?? null,
            // A text is found in the markup or in the words a person reads, so a name the page draws in
            // its own span leaves the sentence around it whole.
            array_map(static fn(string $words): bool => str_contains($response->getBody(), $words) || str_contains($text, $words), $contains),
            array_map(static fn(string $text): bool => str_contains($response->getBody(), $text), $absent),
            array_map(static fn(string $value): bool => str_contains($text, $value), $visible),
        ], $response->getBody());
    }

    /** @param array<string, mixed> $expected */
    protected function assertJsonResponse(Response $response, int $status, array $expected): void
    {
        self::assertSame([$status, 'application/json; charset=UTF-8', $expected], [
            $response->getStatusCode(), $response->getHeaders()['Content-Type'] ?? null,
            json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR),
        ]);
    }
}
