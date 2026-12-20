<?php

declare(strict_types=1);

namespace Tests\Integration\Library;

use App\Config\Config;
use App\Config\Loading\ConfigNormalizer;
use App\Config\Model\MediaKind;
use App\Config\Model\MountMap;
use App\Config\Registry\LibraryRegistry;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\StoredLibrariesAndConnections;
use App\Core\Cache\VersionedCache;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\MountMapResolver;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Library\Factories\EpisodeParserFactory;
use App\Library\Factories\LibraryOptionsFactory;
use App\Library\Files\MediaFileLifecycleRepository;
use App\Library\Files\MediaFileRepository;
use App\Library\Files\MediaFileScopeRepository;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Identity\MediaItemIdentityResolver;
use App\Library\Paths\MediaTypeClassifier;
use App\Library\Paths\TitlePathResolver;
use App\Library\Scanner\FilmFileRoleParser;
use App\Library\Scanner\MediaKindEntryParsers;
use App\Library\Scanner\SeriesEntryParser;
use App\Library\Services\UnparsedNameRereader;
use App\Library\ValueObjects\LibraryScanOptions;
use PHPUnit\Framework\TestCase;
use SQLite3;
use Tests\Support\Library\StoresLibrariesAndConnections;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Re-read Names asks the library path which notations it reads, and takes the season from the
 * folder above the file.
 *
 * Both collaborators are real here, over a real store of the libraries: the registry that answers
 * `episode_notations` for a path, and the resolver that reads the season folder. The unit test
 * beside this one stubs both, so it proves the service's own logic and cannot prove that the
 * setting reaches it.
 *
 * That distinction is the failure this covers, and it is not hypothetical. The episode
 * notations first shipped with the walk never asking the setting, and a lab pass rather than
 * the unit suite is what caught it.
 *
 * Two paths in one run, holding the same four names, and only the one asking for the extended
 * notations moves. One run rather than two, because a setting read once and applied to
 * everything under it would pass two separate runs and fail this.
 */
final class RereadNamesReadsThePathSettingTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use StoresLibrariesAndConnections;

    private const string PATTERN = '/S(?P<season>\d{1,4})E(?P<start>\d{1,4})-E(?P<end>\d{1,4})/i';

    /** One per extended notation, plus a date the app refuses to read as an episode. */
    private const array NAMES = [
        '56 Days 1x01.mkv',
        '56 Days Ep06.mkv',
        '56 Days - 08 - Name.mkv',
        '56 Days 2026-01-15.mkv',
    ];

    private SqliteConnection $db;

    private string $root;

    private string $extendedPath;

    private string $strictPath;

    protected function setUp(): void
    {
        $this->root = str_replace('\\', '/', $this->createTemporaryDirectory('reread-names'));
        $this->extendedPath = $this->root . '/extended';
        $this->strictPath = $this->root . '/strict';

        $this->db = new SqliteConnection(':memory:');
        $this->db->exec("CREATE TABLE media_titles (id INTEGER PRIMARY KEY, title TEXT, title_path TEXT NOT NULL DEFAULT '', kind TEXT NOT NULL DEFAULT 'series', year INTEGER, created_at TEXT, updated_at TEXT)");
        $this->db->exec("CREATE TABLE media_items (id INTEGER PRIMARY KEY AUTOINCREMENT, media_title_id INTEGER, part_number INTEGER NOT NULL DEFAULT 1, kind TEXT NOT NULL DEFAULT 'title', created_at TEXT, updated_at TEXT)");
        $this->db->exec('CREATE TABLE media_volumes (id INTEGER PRIMARY KEY AUTOINCREMENT, media_title_id INTEGER, number INTEGER, name TEXT, created_at TEXT, updated_at TEXT, edition TEXT NOT NULL DEFAULT \'\', UNIQUE(media_title_id, edition, number))');
        $this->db->exec('CREATE TABLE media_entries (id INTEGER PRIMARY KEY AUTOINCREMENT, media_volume_id INTEGER, media_title_id INTEGER, number INTEGER, name TEXT, duration REAL, release_date TEXT, created_at TEXT, updated_at TEXT, UNIQUE (media_volume_id, number))');
        $this->db->exec('CREATE TABLE media_entry_items (media_entry_id INTEGER NOT NULL, media_item_id INTEGER NOT NULL, media_title_id INTEGER NOT NULL, position INTEGER NOT NULL DEFAULT 1, created_at TEXT, PRIMARY KEY (media_entry_id, media_item_id), UNIQUE (media_item_id, position))');
        $this->db->exec('CREATE TABLE media_files (id INTEGER PRIMARY KEY, media_item_id INTEGER, library_id INTEGER, file_path TEXT NOT NULL, filename TEXT NOT NULL, file_extension TEXT NOT NULL, file_size INTEGER NOT NULL DEFAULT 0, edge_hash BLOB, file_mtime INTEGER NOT NULL DEFAULT 0, deleted_at TEXT, deleted_reason TEXT, created_at TEXT)');
        $this->db->exec('CREATE INDEX idx_media_files_path_range ON media_files(file_path)');

        // One title per path, and the same four unreadable names under each, every one on a
        // dedicated item under a `Season 1` folder the real resolver has to read.
        $this->seedTitle(1, $this->extendedPath . '/56 Days', 100, 200);
        $this->seedTitle(2, $this->strictPath . '/56 Days', 300, 400);

    }

    protected function tearDown(): void
    {
        $this->db->close();
        $this->storedDb?->close();
        $this->removeTemporaryDirectories();
    }

    /** The path asking for the extended notations moves, and the one beside it does not. */
    public function testOnlyThePathAskingForTheExtendedNotationsIsReadAgain(): void
    {
        $result = $this->rereader()->rereadUnder([$this->extendedPath, $this->strictPath]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['examined' => 8, 'linked' => 3, 'unchanged' => 5], $result->getValue());

        // The real season folder above each file supplies the season the three notations need.
        self::assertSame([1, 6, 8], $this->linkedEpisodesOf([200, 201, 202]));
        self::assertNull($this->linkedEpisodeOf(203), 'the date must stay unread');

        foreach ([400, 401, 402, 403] as $fileId) {
            self::assertNull(
                $this->linkedEpisodeOf($fileId),
                'file ' . $fileId . ' is under the strict path and must not move',
            );
        }
    }

    /**
     * Without a season folder only `1x01` links, because it is the one notation carrying its
     * own season.
     *
     * `Ep06` and ` - 08 - ` name an episode and no season, and the folder is the only thing
     * that can supply one, so a file with no season folder is left unparsed rather than filed
     * under a season nothing states. This is what pins that the real resolver reads the real
     * path: a stub answering a season for free would link all three.
     */
    public function testWithoutASeasonFolderOnlyTheNotationCarryingItsOwnSeasonLinks(): void
    {
        $this->db->exec('UPDATE media_files SET file_path = replace(file_path, \'/Season 1/\', \'/\')');

        $result = $this->rereader()->rereadUnder([$this->extendedPath, $this->strictPath]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['examined' => 8, 'linked' => 1, 'unchanged' => 7], $result->getValue());
        self::assertSame(1, $this->linkedEpisodeOf(200), '1x01 states its own season');
        self::assertNull($this->linkedEpisodeOf(201), 'Ep06 has no season to take');
        self::assertNull($this->linkedEpisodeOf(202), '- 08 - has no season to take');
    }

    private function seedTitle(int $titleId, string $titlePath, int $firstItemId, int $firstFileId): void
    {
        $this->db->exec(sprintf(
            "INSERT INTO media_titles (id, title, title_path, kind) VALUES (%d, '56 Days', '%s', 'series')",
            $titleId,
            SQLite3::escapeString($titlePath),
        ));

        foreach (self::NAMES as $index => $name) {
            $itemId = $firstItemId + $index;
            $this->db->exec(sprintf(
                "INSERT INTO media_items (id, media_title_id, kind) VALUES (%d, %d, 'media')",
                $itemId,
                $titleId,
            ));
            $this->db->exec(sprintf(
                "INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, created_at)"
                . " VALUES (%d, %d, '%s', '%s', 'mkv', '2026-09-01 00:00:00')",
                $firstFileId + $index,
                $itemId,
                SQLite3::escapeString($titlePath . '/Season 1/' . $name),
                SQLite3::escapeString($name),
            ));
        }
    }

    /** The two libraries as the store holds them, because the registry reads the store rather than an array. */
    private function theTwoLibraries(): StoredLibrariesAndConnections
    {
        $folder = $this->root . '/store';
        if (!is_dir($folder)) {
            mkdir($folder);
        }

        return $this->storeLibrariesAndConnections($folder, [], [
            ['id' => 'extended', 'name' => 'Extended', 'paths' => [
                ['path' => $this->extendedPath, 'media_type' => 'series', 'episode_notations' => 'extended'],
            ]],
            // No episode_notations key at all, which is how every upgraded install reads.
            ['id' => 'strict', 'name' => 'Strict', 'paths' => [
                ['path' => $this->strictPath, 'media_type' => 'series'],
            ]],
        ]);
    }

    private function rereader(): UnparsedNameRereader
    {
        $logger = self::createStub(LoggerInterface::class);
        $runnerFactory = new SqliteRunnerFactory();

        $libraryDb = self::createStub(MainDatabase::class);
        $libraryDb->method('getDb')->willReturn($this->db);
        $identity = new MediaIdentityRepository($libraryDb, $logger, $runnerFactory);

        $config = self::createStub(Config::class);
        $config->method('getMountMap')->willReturn(new MountMap([]));

        $cache = self::createStub(VersionedCache::class);
        $cache->method('get')->willReturnCallback(
            static fn(string $namespace, string $key, callable $loader): mixed => $loader(),
        );

        $stored = $this->theTwoLibraries();
        $normalizer = new ConfigNormalizer();
        $mountMapResolver = new MountMapResolver($config, $logger);
        $libraryRegistry = new LibraryRegistry(
            $config,
            $stored,
            $normalizer,
            $cache,
            new ConnectionRegistry($stored, $normalizer, $cache, $logger),
            $logger,
            $mountMapResolver,
        );

        $mediaTypeClassifier = self::createStub(MediaTypeClassifier::class);
        $mediaTypeClassifier->method('getMediaKind')->willReturn(MediaKind::Series);

        $optionsFactory = self::createStub(LibraryOptionsFactory::class);
        $optionsFactory->method('create')->willReturn(new LibraryScanOptions(self::PATTERN));

        return new UnparsedNameRereader(
            new MediaFileLifecycleRepository(
                $libraryDb,
                $logger,
                $runnerFactory,
                self::createStub(MediaWriteTransaction::class),
                new MediaFileRepository($libraryDb, $logger, $runnerFactory),
            ),
            new MediaFileScopeRepository($libraryDb, $logger, $runnerFactory),
            new MediaItemIdentityResolver(
                $identity,
                $mediaTypeClassifier,
                new MediaKindEntryParsers(new SeriesEntryParser(new EpisodeParserFactory($logger), $optionsFactory, $libraryRegistry, new TitlePathResolver($libraryRegistry, $mountMapResolver), $logger)),
                new FilmFileRoleParser(),
                new \App\Library\Identity\FilmPartStacks($identity, new FilmFileRoleParser(), new \App\Library\Scanner\MediaPartParser(), new \App\Library\Identity\PartsReadAgain($identity, new \App\Library\Scanner\MediaPartParser(), $logger), $logger),
                new \App\Library\Identity\EntryPartStacks($identity, new \App\Library\Scanner\MediaPartParser(), new \App\Library\Identity\PartsReadAgain($identity, new \App\Library\Scanner\MediaPartParser(), $logger), $logger),
                $logger,
            ),
            self::createStub(ResultHandler::class),
            $logger,
        );
    }

    /**
     * @param list<int> $fileIds
     * @return list<int|null>
     */
    private function linkedEpisodesOf(array $fileIds): array
    {
        return array_map($this->linkedEpisodeOf(...), $fileIds);
    }

    private function linkedEpisodeOf(int $fileId): ?int
    {
        $row = $this->db->querySingle(
            'SELECT me.number AS number FROM media_files mf
             JOIN media_entry_items mei ON mei.media_item_id = mf.media_item_id
             JOIN media_entries me ON me.id = mei.media_entry_id
             WHERE mf.id = ' . $fileId,
            true,
        );

        return is_array($row) && $row !== [] ? RowCast::nullableInt($row['number'] ?? null) : null;
    }
}
