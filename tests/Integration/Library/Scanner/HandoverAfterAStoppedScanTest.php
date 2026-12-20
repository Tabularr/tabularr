<?php

declare(strict_types=1);

namespace Tests\Integration\Library\Scanner;

use App\Config\AppDataRoot;
use App\Config\Config;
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
use App\Core\Database\SqliteConnectionFactory;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use App\Kernel\Definitions;
use App\Library\Identity\TitleHandoverRepository;
use App\Library\Scanner\LibraryScanner;
use App\Library\ValueObjects\ScanGates;
use App\Library\ValueObjects\ScanStart;
use DI\Container;
use DI\ContainerBuilder;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\StubConnectionRegistry;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A library added inside a removed library's folder at another title depth relinks every file of
 * an artist folder's title to a title per album folder, and the artist's title hands its matches
 * to the album titles. A scan whose hand-over fails after the relinks leaves the album titles
 * without them, and the next scan hands them over, because each relink wrote its pair of items
 * down in runtime.db. See docs/MEDIA_IDENTITY.md "A title emptied
 * by a new title depth hands its matches on".
 *
 * The scans are the real {@see LibraryScanner} over the application's container and a migrated
 * database, with the reconcile gate alone, so nothing asks a connection or a provider.
 */
final class HandoverAfterAStoppedScanTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $root = '';
    private ?Container $container = null;
    private ?SqliteConnection $db = null;
    private string|false $previousDataDir = false;

    /** @var array<string, mixed> Definitions that replace the container's own, for the scan whose hand-over fails. */
    private array $overrides = [];

    /** @var list<string> The library's paths, below the data root, each with its folders one level down as titles. */
    private array $paths = ['Music'];

    protected function setUp(): void
    {
        $this->previousDataDir = getenv(AppDataRoot::ENV_VAR);
    }

    protected function tearDown(): void
    {
        $this->container = null;
        if ($this->db !== null) {
            $this->db->close();
            $this->db = null;
        }
        gc_collect_cycles();
        putenv($this->previousDataDir === false ? AppDataRoot::ENV_VAR : AppDataRoot::ENV_VAR . '=' . $this->previousDataDir);
        AppDataRoot::resetForTests();
        parent::tearDown();
    }

    /**
     * The scan after the one whose hand-over failed relinks nothing, because every file is on its
     * album's title already, and still hands the artist's tag, metadata choices, and hidden TMDB
     * match to both albums. A scan killed between its relinks and its hand-over leaves the same
     * rows, which the lab check of verify/scan-handover-fixes-2026-12-04 shows.
     */
    public function testTheNextScanHandsOverWhatAFailedHandOverLeft(): void
    {
        $this->openLibrary();
        $artist = $this->root . '/Music/2 Chainz';
        foreach (['ColleGrove (2016)/01.mp3', 'ColleGrove (2016)/02.mp3', 'So Help Me God! (2020)/01.mp3'] as $track) {
            $this->writeAt($artist . '/' . $track);
        }
        $this->scan();
        $artistId = RowCast::int($this->value("SELECT id FROM media_titles WHERE title_path = '" . $artist . "'"));
        self::assertGreaterThan(0, $artistId, 'The first scan makes the artist folder one title.');
        $this->exec("INSERT INTO tags (id, tag_key, label, label_normalized, created_at, updated_at) VALUES (1, 'keep', 'Keep', 'keep', '2026-12-01 09:00:00', '2026-12-01 09:00:00')");
        $this->exec("INSERT INTO media_title_tags (media_title_id, tag_id, source_kind, source_key, changed_at) VALUES ($artistId, 1, 'person', '', '2026-12-01 09:00:00')");
        $this->exec("INSERT INTO media_title_metadata_choices (media_title_id, first_source, provider_language, chosen_at) VALUES ($artistId, 'lidarr', 'ja', '2026-12-01 09:00:00')");
        $this->exec("INSERT INTO metadataprovider_title_choices (media_title_id, service, provider_id, hidden_at) VALUES ($artistId, 'tmdb', NULL, '2026-12-01 09:00:00')");

        // The library moves to the artist's folder, with each album folder a title, and the scan's
        // hand-over fails after its relinks.
        $this->paths = ['Music/2 Chainz'];
        $this->overrides = [TitleHandoverRepository::class => $this->failingHandovers()];
        $this->buildContainer();
        $this->scan();
        $albums = $this->albumIds($artist);
        self::assertCount(2, $albums, 'The stopped scan relinked the tracks to a title per album.');
        self::assertSame(0, RowCast::int($this->value('SELECT COUNT(*) FROM media_title_tags WHERE media_title_id <> ' . $artistId)), 'The stopped scan handed nothing over.');

        $this->overrides = [];
        $this->buildContainer();
        $this->scan();

        foreach ($albums as $album) {
            self::assertSame(['Keep:tabularr'], $this->column("SELECT t.label || ':' || mt.source_kind FROM media_title_tags mt JOIN tags t ON t.id = mt.tag_id WHERE mt.media_title_id = $album"));
            self::assertSame(['lidarr:ja'], $this->column("SELECT first_source || ':' || provider_language FROM media_title_metadata_choices WHERE media_title_id = $album"));
            self::assertSame(['tmdb'], $this->column("SELECT service FROM metadataprovider_title_choices WHERE media_title_id = $album AND hidden_at IS NOT NULL"));
        }
        self::assertSame(0, RowCast::int($this->value("SELECT COUNT(*) FROM scan_owed_work_items WHERE reason = '" . \App\Library\Owed\OwedWorkLedger::TITLE_HANDOVER . "'")), 'The next scan settled every relink.');
    }

    /** The handovers repository of a scan whose hand-over fails: its read of the emptied titles fails. */
    private function failingHandovers(): TitleHandoverRepository
    {
        return new class ($this->mainDatabase(), new SpyLogger(), new SqliteRunnerFactory()) extends TitleHandoverRepository {
            #[\Override]
            public function titlesWithoutLiveFiles(array $titleIds): Result
            {
                return Result::databaseFailure('The hand-over could not read the emptied titles.');
            }
        };
    }

    /** @return list<int> The titles under the artist's folder, in the order of their paths. */
    private function albumIds(string $artist): array
    {
        return array_map(
            static fn(string $id): int => (int) $id,
            $this->column("SELECT id FROM media_titles WHERE title_path > '" . $artist . "/' AND title_path < '" . $artist . "0' ORDER BY title_path"),
        );
    }

    private function openLibrary(): void
    {
        $this->root = str_replace('\\', '/', $this->createTemporaryDirectory('handover-after-a-stopped-scan'));
        mkdir($this->root . '/Music');
        mkdir($this->root . '/trash');
        putenv(AppDataRoot::ENV_VAR . '=' . $this->root);
        AppDataRoot::resetForTests();
        file_put_contents($this->root . '/config.json', json_encode([
            'schema_version' => 4,
            'global_config'  => ['db_dir' => $this->root, 'trash_dir' => $this->root . '/trash', 'library_cache_size_mb' => 0],
            'libraries'      => [],
            'connections'    => [],
        ], JSON_THROW_ON_ERROR) . "\n");
        $this->db = new SqliteConnection($this->root . '/tabularr.db');
        (new SqliteConnectionFactory())->configure($this->db, self::createStub(LoggerInterface::class));
        $logger = new SpyLogger();
        (new SchemaMigrator(
            new SystemMonotonicClock(),
            $this->mainDatabase(),
            $logger,
            new RuntimeDatabase($logger, $this->root),
            new CacheSchema($logger),
            new MigrationState($this->root . '/migration.json'),
            new MigrationLock($this->root . '/migration.lock'),
        ))->migrate();
        $this->exec("INSERT INTO libraries (id, config_key, name) VALUES (1, 'library', 'Library')");
        $this->buildContainer();
    }

    /** Builds the container over the same database with the library's paths now, as a saved Libraries page does. */
    private function buildContainer(): void
    {
        $this->exec('DELETE FROM library_paths');
        $paths = [];
        foreach ($this->paths as $path) {
            $this->exec("INSERT INTO library_paths (library_id, path, media_type, title_depth) VALUES (1, '" . $this->root . '/' . $path . "', 'music', 1)");
            $paths[] = new LibraryPath($this->root . '/' . $path, 'music', 1, null, false);
        }
        $logger = new SpyLogger();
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
            MainDatabase::class       => $this->mainDatabase(),
            Config::class             => new Config([], $this->root . '/config.json'),
            LoggerInterface::class    => $logger,
            RuntimeDatabase::class    => new RuntimeDatabase($logger, $this->root),
            CacheSchema::class        => new CacheSchema($logger),
            LibraryRegistry::class    => FixedLibraryRegistry::withPaths($paths),
            ConnectionRegistry::class => StubConnectionRegistry::empty(),
        ]);
        $builder->addDefinitions($this->overrides);
        $this->container = $builder->build();
    }

    private function mainDatabase(): MainDatabase
    {
        self::assertNotNull($this->db);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $main->method('getDatabasePath')->willReturn($this->root . '/tabularr.db');

        return $main;
    }

    /** A plain scan of every library, which must succeed. */
    private function scan(): void
    {
        $result = $this->scanResult();
        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /** @return Result<mixed> */
    private function scanResult(): Result
    {
        self::assertNotNull($this->container);
        $config = $this->container->get(Config::class);
        self::assertInstanceOf(Config::class, $config);
        $config->runOptions()->beginRun(['directories' => [], 'files' => [], 'run_all' => true]);
        $scanner = $this->container->get(LibraryScanner::class);
        self::assertInstanceOf(LibraryScanner::class, $scanner);

        return $scanner->scan(new ScanGates(reconcileFiles: true), ScanStart::Person);
    }

    private function writeAt(string $path): void
    {
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, $path . str_repeat('.', 64));
    }

    private function exec(string $sql): void
    {
        self::assertNotNull($this->db);
        self::assertTrue($this->db->exec($sql), $sql . ': ' . $this->db->lastErrorMsg());
    }

    private function value(string $sql): mixed
    {
        self::assertNotNull($this->db);

        return $this->db->querySingle($sql);
    }

    /** @return list<string> */
    private function column(string $sql): array
    {
        self::assertNotNull($this->db);
        $rows = $this->db->query($sql);
        self::assertNotFalse($rows);
        $values = [];
        while (($row = $rows->fetchArray(SQLITE3_NUM)) !== false) {
            $values[] = RowCast::string($row[0] ?? null);
        }
        $rows->finalize();

        return $values;
    }
}
