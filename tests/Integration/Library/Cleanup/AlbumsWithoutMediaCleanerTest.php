<?php

declare(strict_types=1);

namespace Tests\Integration\Library\Cleanup;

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
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use App\Kernel\Definitions;
use App\Library\Cleanup\AlbumsWithoutMediaCleaner;
use App\Library\Models\ScanStats;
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
 * The albums whose files never held audio or video are listed with what they hold, and only the
 * chosen ones are removed, with their file records and never a file on disk. Such an album was
 * made before a music library stopped making one of a cover alone, so each is seeded as that
 * older scan left it, beside albums a real scan makes.
 */
final class AlbumsWithoutMediaCleanerTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $root = '';
    private string $music = '';
    private string $movies = '';
    private ?Container $container = null;
    private ?SqliteConnection $db = null;
    private string|false $previousDataDir = false;
    private int $contentSerial = 0;

    protected function setUp(): void
    {
        $this->previousDataDir = getenv(AppDataRoot::ENV_VAR);
    }

    protected function tearDown(): void
    {
        $this->closeLibrary();
        putenv($this->previousDataDir === false ? AppDataRoot::ENV_VAR : AppDataRoot::ENV_VAR . '=' . $this->previousDataDir);
        AppDataRoot::resetForTests();
        parent::tearDown();
    }

    /**
     * Covers alone, a cover-only folder whose name differs from a real album's in case alone, and
     * an `.nfo` are listed. An album with a track, one whose track went missing, and a film are not.
     */
    public function testItListsTheAlbumsThatNeverHeldATrackWithWhatTheyHold(): void
    {
        $this->openLibrary();
        $this->seedLibrary();

        $albums = $this->cleaner()->albums();

        self::assertTrue($albums->isSuccess(), $albums->getMessage());
        $listed = [];
        foreach ($albums->getValue() as $album) {
            $listed[$this->relative($album['title_path'])] = $album['files'];
        }
        self::assertSame([
            'Music/Kelp/Deep (2021)'    => ['cover.jpg', 'folder.png'],
            'Music/Kelp/Notes (2018)'   => ['album.nfo'],
            'Music/Kelp/surface (2020)' => ['cover.jpg'],
        ], $listed);
    }

    /**
     * The chosen albums go with their file records, the album beside them and every file on disk
     * stay, and the next scan lists the covers without an album.
     */
    public function testItRemovesOnlyTheChosenAlbumsAndNoFile(): void
    {
        $this->openLibrary();
        $ids = $this->seedLibrary();

        $removed = $this->cleaner()->remove([$ids['deep'], $ids['variant']]);

        self::assertTrue($removed->isSuccess(), $removed->getMessage());
        self::assertSame(2, $removed->getValue()['titles_deleted']);
        self::assertSame(3, $removed->getValue()['files_deleted']);
        self::assertSame(0, RowCast::int($this->value('SELECT COUNT(*) FROM media_titles WHERE id IN (' . $ids['deep'] . ', ' . $ids['variant'] . ')')));
        self::assertSame(1, RowCast::int($this->value('SELECT COUNT(*) FROM media_titles WHERE id = ' . $ids['notes'])), 'An album left unchecked stays.');
        self::assertSame(1, RowCast::int($this->value('SELECT COUNT(*) FROM media_titles WHERE id = ' . $ids['surface'])));
        self::assertSame(2, RowCast::int($this->value('SELECT COUNT(*) FROM media_files f JOIN media_items i ON i.id = f.media_item_id WHERE i.media_title_id = ' . $ids['surface'] . ' AND f.deleted_at IS NULL')), 'The real album keeps its track and cover.');
        self::assertFileExists($this->music . '/Kelp/Deep (2021)/cover.jpg');
        self::assertFileExists($this->music . '/Kelp/Deep (2021)/folder.png');

        $this->scan();

        self::assertSame([
            'Movies/Film (2001)/disc.img'          => 'Movies/Film (2001)',
            'Music/Kelp/Deep (2021)/cover.jpg'     => null,
            'Music/Kelp/Deep (2021)/folder.png'    => null,
            'Music/Kelp/Gone (2019)/cover.jpg'     => 'Music/Kelp/Gone (2019)',
            'Music/Kelp/Notes (2018)/album.nfo'    => 'Music/Kelp/Notes (2018)',
            'Music/Kelp/Surface (2020)/01 - Tide.flac' => 'Music/Kelp/Surface (2020)',
            'Music/Kelp/Surface (2020)/cover.jpg'  => 'Music/Kelp/Surface (2020)',
        ], $this->fileTitles());
    }

    /** An album that gained a track after the list was read rolls the whole removal back. */
    public function testAnAlbumThatGainedATrackStopsTheRemoval(): void
    {
        $this->openLibrary();
        $ids = $this->seedLibrary();
        $item = RowCast::int($this->value('SELECT id FROM media_items WHERE media_title_id = ' . $ids['deep']));
        $this->row('Kelp/Deep (2021)/01 - Rise.mp3', $item, null);

        $removed = $this->cleaner()->remove([$ids['deep'], $ids['variant']]);

        self::assertTrue($removed->isFailure());
        self::assertSame(AlbumsWithoutMediaCleaner::CHANGED, $removed->getMessage());
        self::assertSame(2, RowCast::int($this->value('SELECT COUNT(*) FROM media_titles WHERE id IN (' . $ids['deep'] . ', ' . $ids['variant'] . ')')));
    }

    /** A removal with nothing chosen, or a title that is no such album, removes nothing. */
    public function testItRemovesNothingItWasNotToldTo(): void
    {
        $this->openLibrary();
        $ids = $this->seedLibrary();
        $titles = RowCast::int($this->value('SELECT COUNT(*) FROM media_titles'));

        self::assertTrue($this->cleaner()->remove([])->isFailure());
        self::assertTrue($this->cleaner()->remove([$ids['surface']])->isFailure(), 'An album with a track is refused.');
        self::assertTrue($this->cleaner()->remove([$ids['gone']])->isFailure(), 'An album that held a track is refused.');
        self::assertTrue($this->cleaner()->remove([$ids['film']])->isFailure(), 'A film is refused.');
        self::assertSame($titles, RowCast::int($this->value('SELECT COUNT(*) FROM media_titles')));
    }

    /**
     * Surface holds a track and a cover, from a real scan. Gone's track is missing. Deep holds two
     * pictures, Notes an `.nfo`, and a cover-only `surface (2020)` sits beside Surface, as Linux
     * keeps both, which this seeds as rows because Windows cannot hold the two folders. A film
     * holds an `.img`.
     *
     * @return array{surface: int, gone: int, deep: int, notes: int, variant: int, film: int}
     */
    private function seedLibrary(): array
    {
        $this->write('Kelp/Surface (2020)/01 - Tide.flac');
        $this->write('Kelp/Surface (2020)/cover.jpg');
        $track = $this->write('Kelp/Gone (2019)/01 - Away.flac');
        $this->write('Kelp/Gone (2019)/cover.jpg');
        $this->write('Kelp/Deep (2021)/cover.jpg');
        $this->write('Kelp/Deep (2021)/folder.png');
        $this->write('Kelp/Notes (2018)/album.nfo');
        $this->writeAt($this->movies . '/Film (2001)/disc.img');
        $this->scan();
        unlink($track);
        $this->scan();

        $deep = $this->legacyAlbum('Kelp/Deep (2021)', 'Deep');
        $notes = $this->legacyAlbum('Kelp/Notes (2018)', 'Notes');
        $variant = $this->legacyAlbum('Kelp/surface (2020)', 'surface');
        $this->row('Kelp/surface (2020)/cover.jpg', RowCast::int($this->value('SELECT id FROM media_items WHERE media_title_id = ' . $variant)), null);
        $film = RowCast::int($this->value("SELECT id FROM media_titles WHERE kind = 'movie'"));
        if ($film === 0) {
            $this->exec("INSERT INTO media_titles (kind, title, title_path, created_at, updated_at) VALUES ('movie', 'Film', '" . $this->movies . "/Film (2001)', '2026-01-01 00:00:00', '2026-01-01 00:00:00')");
            $film = RowCast::int($this->db()->lastInsertRowID());
            $this->exec("INSERT INTO media_items (media_title_id, kind, created_at, updated_at) VALUES ($film, 'media', '2026-01-01 00:00:00', '2026-01-01 00:00:00')");
            $this->exec('UPDATE media_files SET media_item_id = ' . $this->db()->lastInsertRowID() . " WHERE filename = 'disc.img'");
        }

        return [
            'surface' => RowCast::int($this->value("SELECT id FROM media_titles WHERE title_path LIKE '%/Surface (2020)'")),
            'gone'    => RowCast::int($this->value("SELECT id FROM media_titles WHERE title_path LIKE '%/Gone (2019)'")),
            'deep'    => $deep,
            'notes'   => $notes,
            'variant' => $variant,
            'film'    => $film,
        ];
    }

    /** An album an older scan made of the files in a folder, which the files below it then joined. */
    private function legacyAlbum(string $relative, string $title): int
    {
        $path = $this->music . '/' . $relative;
        $this->exec("INSERT INTO media_titles (kind, title, artist, title_path, created_at, updated_at) VALUES ('album', '" . $title . "', 'Kelp', '" . $path . "', '2026-01-01 00:00:00', '2026-01-01 00:00:00')");
        $titleId = RowCast::int($this->db()->lastInsertRowID());
        $this->exec("INSERT INTO media_items (media_title_id, kind, created_at, updated_at) VALUES ($titleId, 'media', '2026-01-01 00:00:00', '2026-01-01 00:00:00')");
        $itemId = RowCast::int($this->db()->lastInsertRowID());
        $this->exec("UPDATE media_files SET media_item_id = $itemId WHERE file_path LIKE '" . $path . "/%' AND deleted_at IS NULL AND media_item_id IS NULL");

        return $titleId;
    }

    /** A live or removed file row on an item, for a file no scan of this disk can make. */
    private function row(string $relative, int $itemId, ?string $deletedAt): void
    {
        $path = $this->music . '/' . $relative;
        $statement = $this->db()->prepare('INSERT INTO media_files (media_item_id, library_id, file_path, filename, file_extension, file_size, file_mtime, created_at, deleted_at)
            VALUES (:item, 1, :path, :name, :ext, 10, 1700000000, \'2026-11-01 00:00:00\', :deleted)');
        self::assertNotFalse($statement);
        $statement->bindValue(':item', $itemId, SQLITE3_INTEGER);
        $statement->bindValue(':path', $path, SQLITE3_TEXT);
        $statement->bindValue(':name', basename($path), SQLITE3_TEXT);
        $statement->bindValue(':ext', pathinfo($path, PATHINFO_EXTENSION), SQLITE3_TEXT);
        $statement->bindValue(':deleted', $deletedAt, $deletedAt === null ? SQLITE3_NULL : SQLITE3_TEXT);
        self::assertNotFalse($statement->execute(), $this->db()->lastErrorMsg());
    }

    private function cleaner(): AlbumsWithoutMediaCleaner
    {
        $cleaner = $this->container()->get(AlbumsWithoutMediaCleaner::class);
        self::assertInstanceOf(AlbumsWithoutMediaCleaner::class, $cleaner);

        return $cleaner;
    }

    private function exec(string $sql): void
    {
        self::assertTrue($this->db()->exec($sql), $this->db()->lastErrorMsg() . "
" . $sql);
    }

    private function db(): SqliteConnection
    {
        self::assertNotNull($this->db);

        return $this->db;
    }

    private function openLibrary(): void
    {
        $this->root = str_replace('\\', '/', $this->createTemporaryDirectory('albums-without-media'));
        $this->music = $this->root . '/Music';
        $this->movies = $this->root . '/Movies';
        mkdir($this->music);
        mkdir($this->movies);
        mkdir($this->root . '/trash');
        putenv(AppDataRoot::ENV_VAR . '=' . $this->root);
        AppDataRoot::resetForTests();
        file_put_contents($this->root . '/config.json', json_encode([
            'schema_version' => 4,
            'global_config'  => ['db_dir' => $this->root, 'trash_dir' => $this->root . '/trash', 'library_cache_size_mb' => 0],
            'libraries'      => [],
            'connections'    => [],
        ], JSON_THROW_ON_ERROR) . "\n");
        $config = new Config([], $this->root . '/config.json');
        $logger = new SpyLogger();
        $this->db = new SqliteConnection($this->root . '/tabularr.db');
        (new SqliteConnectionFactory())->configure($this->db, self::createStub(LoggerInterface::class));
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $main->method('getDatabasePath')->willReturn($this->root . '/tabularr.db');
        $runtime = new RuntimeDatabase($logger, $this->root);
        $schema = new CacheSchema($logger);
        (new SchemaMigrator(
            new SystemMonotonicClock(),
            $main,
            $logger,
            $runtime,
            $schema,
            new MigrationState($this->root . '/migration.json'),
            new MigrationLock($this->root . '/migration.lock'),
        ))->migrate();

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
            MainDatabase::class        => $main,
            Config::class              => $config,
            LoggerInterface::class     => $logger,
            RuntimeDatabase::class     => $runtime,
            CacheSchema::class         => $schema,
            LibraryRegistry::class     => FixedLibraryRegistry::withPaths([
                new LibraryPath($this->music, 'music', 2, null, false),
                new LibraryPath($this->movies, 'movie', 1, null, false),
            ]),
            ConnectionRegistry::class  => StubConnectionRegistry::empty(),
        ]);
        $this->container = $builder->build();
        $this->db->exec("INSERT INTO libraries (id, config_key, name) VALUES (1, 'library', 'Library')");
        $this->db->exec("INSERT INTO library_paths (library_id, path, media_type, title_depth) VALUES (1, '" . $this->music . "', 'music', 2)");
        $this->db->exec("INSERT INTO library_paths (library_id, path, media_type, title_depth) VALUES (1, '" . $this->movies . "', 'movie', 1)");
    }

    private function closeLibrary(): void
    {
        $this->container = null;
        if ($this->db !== null) {
            $this->db->close();
            $this->db = null;
        }
        gc_collect_cycles();
    }

    private function container(): Container
    {
        self::assertNotNull($this->container);

        return $this->container;
    }

    /**
     * A plain scan of every library, or of the given folders and files.
     *
     * @param list<string> $directories
     * @param list<string> $files
     */
    private function scan(array $directories = [], array $files = []): ScanStats
    {
        $config = $this->container()->get(Config::class);
        self::assertInstanceOf(Config::class, $config);
        $config->runOptions()->beginRun([
            'directories' => $directories,
            'files'       => $files,
            'run_all'     => $directories === [] && $files === [],
        ]);
        $scanner = $this->container()->get(LibraryScanner::class);
        self::assertInstanceOf(LibraryScanner::class, $scanner);
        $result = $scanner->scan(new ScanGates(reconcileFiles: true), ScanStart::Person);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $stats = $result->getValue();
        self::assertInstanceOf(ScanStats::class, $stats);

        return $stats;
    }


    private function write(string $relative): string
    {
        return $this->writeAt($this->music . '/' . $relative);
    }

    private function writeAt(string $path): string
    {
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, $path . '#' . (++$this->contentSerial) . str_repeat('.', 64));

        return $path;
    }



    /** @return array<string, string|null> Each live file's title path, below the data root. */
    private function fileTitles(): array
    {
        $titles = [];
        $paths = [];
        foreach ($this->rows(
            'SELECT f.file_path, t.title_path FROM media_files f
             LEFT JOIN media_items i ON i.id = f.media_item_id
             LEFT JOIN media_titles t ON t.id = i.media_title_id
             WHERE f.deleted_at IS NULL ORDER BY f.file_path',
        ) as $row) {
            $title = RowCast::nullableString($row['title_path']);
            $paths[] = $this->relative(RowCast::string($row['file_path']));
            $titles[$this->relative(RowCast::string($row['file_path']))] = $title === null ? null : $this->relative($title);
        }
        self::assertSame(array_values(array_unique($paths)), $paths, 'One live row per path.');

        return $titles;
    }

    private function relative(string $path): string
    {
        return substr($path, strlen($this->root) + 1);
    }

    private function value(string $sql): mixed
    {
        self::assertNotNull($this->db);

        return $this->db->querySingle($sql);
    }

    /** @return list<array<string, mixed>> */
    private function rows(string $sql): array
    {
        self::assertNotNull($this->db);
        $result = $this->db->query($sql);
        self::assertNotFalse($result);
        $rows = [];
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $rows[] = $row;
        }
        $result->finalize();

        return $rows;
    }
}
