<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Services;

use App\Config\Model\MediaKind;
use App\Config\Registry\LibraryRegistry;
use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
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

/**
 * The "Re-read Names" maintenance action over a library path whose episode notations were
 * turned on after it was scanned.
 *
 * Four files sit under one title, each on a dedicated item because a strict scan read no
 * episode from any of them. The extended notations reach three, and the fourth is a date this
 * app refuses to read as an episode. What the rows assert is that the three link, the fourth is
 * left exactly as it was, and no file row is inserted, soft-deleted or repointed at a new
 * title.
 */
final class UnparsedNameRereaderTest extends TestCase
{
    private const string PATTERN = '/S(?P<season>\d{1,4})E(?P<start>\d{1,4})-E(?P<end>\d{1,4})/i';

    private const string LIBRARY_PATH = '/media/series';

    private const string TITLE_PATH = '/media/series/56 Days';

    private SqliteConnection $db;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $this->db->exec("CREATE TABLE media_titles (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT, title_path TEXT NOT NULL DEFAULT '', kind TEXT NOT NULL DEFAULT 'series', year INTEGER, created_at TEXT, updated_at TEXT)");
        $this->db->exec("CREATE TABLE media_items (id INTEGER PRIMARY KEY AUTOINCREMENT, media_title_id INTEGER, part_number INTEGER NOT NULL DEFAULT 1, kind TEXT NOT NULL DEFAULT 'media', created_at TEXT, updated_at TEXT)");
        $this->db->exec('CREATE TABLE media_volumes (id INTEGER PRIMARY KEY AUTOINCREMENT, media_title_id INTEGER, number INTEGER, name TEXT, created_at TEXT, updated_at TEXT, edition TEXT NOT NULL DEFAULT \'\', UNIQUE(media_title_id, edition, number))');
        $this->db->exec('CREATE TABLE media_entries (id INTEGER PRIMARY KEY AUTOINCREMENT, media_volume_id INTEGER, media_title_id INTEGER, number INTEGER, name TEXT, duration REAL, release_date TEXT, created_at TEXT, updated_at TEXT, UNIQUE (media_volume_id, number))');
        $this->db->exec('CREATE TABLE media_entry_items (media_entry_id INTEGER NOT NULL, media_item_id INTEGER NOT NULL, media_title_id INTEGER NOT NULL, position INTEGER NOT NULL DEFAULT 1, created_at TEXT, PRIMARY KEY (media_entry_id, media_item_id), UNIQUE (media_item_id, position))');
        $this->db->exec('CREATE TABLE media_files (id INTEGER PRIMARY KEY AUTOINCREMENT, media_item_id INTEGER, library_id INTEGER, file_path TEXT NOT NULL, filename TEXT NOT NULL, file_extension TEXT NOT NULL, file_size INTEGER NOT NULL DEFAULT 0, edge_hash BLOB, file_mtime INTEGER NOT NULL DEFAULT 0, deleted_at TEXT, deleted_reason TEXT, created_at TEXT)');
        // The candidate read carries the same INDEXED BY hint the live schema satisfies, so the
        // index has to exist here or the statement will not prepare.
        $this->db->exec('CREATE INDEX IF NOT EXISTS idx_media_files_path_range ON media_files(file_path)');

        $this->db->exec("INSERT INTO media_titles (id, title, title_path, kind) VALUES (1, '56 Days', '" . self::TITLE_PATH . "', 'series')");

        // Four media files, each on a line of its own that links no episode, which is what a strict
        // scan does with a name it cannot read.
        $names = [
            '56 Days 1x01.mkv',
            '56 Days Ep06.mkv',
            '56 Days - 08 - Name.mkv',
            '56 Days 2026-01-15.mkv',
        ];
        foreach ($names as $index => $name) {
            $itemId = 100 + $index;
            $this->db->exec("INSERT INTO media_items (id, media_title_id, kind) VALUES ({$itemId}, 1, 'media')");
            $path = self::TITLE_PATH . '/Season 1/' . $name;
            $this->db->exec(
                'INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, created_at) VALUES ('
                . (200 + $index) . ", {$itemId}, '" . SQLite3::escapeString($path) . "', '"
                . SQLite3::escapeString($name) . "', 'mkv', '2026-09-01 00:00:00')",
            );
        }

        // A side file on a line of its own, and a file that already parsed. Neither is Unparsed, so
        // neither is a candidate.
        $this->db->exec("INSERT INTO media_items (id, media_title_id, kind) VALUES (110, 1, 'companion')");
        $this->db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension) VALUES (210, 110, '" . self::TITLE_PATH . "/poster.jpg', 'poster.jpg', 'jpg')");
        $this->db->exec("INSERT INTO media_items (id, media_title_id, kind) VALUES (111, 1, 'media')");
        $this->db->exec('INSERT INTO media_volumes (id, media_title_id, number) VALUES (500, 1, 1)');
        $this->db->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number) VALUES (600, 500, 1, 2)");
        $this->db->exec("INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES (600, 111, 1, 1, '2026-09-01 00:00:00')");
        $this->db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension) VALUES (211, 111, '" . self::TITLE_PATH . "/Season 1/56 Days S01E02.mkv', '56 Days S01E02.mkv', 'mkv')");
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testTheNamesTheExtendedNotationsReachAreLinked(): void
    {
        $result = $this->rereader(SettingsRegistry::LIBRARY_EPISODE_NOTATIONS_EXTENDED)
            ->rereadUnder([self::LIBRARY_PATH]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['examined' => 4, 'linked' => 3, 'unchanged' => 1], $result->getValue());
        self::assertStringContainsString('linked 3 to an episode', $result->getMessage());

        // Season 1 episodes 1, 6 and 8, from the three notations that reach them.
        self::assertSame([1, 6, 8], $this->linkedEpisodesOf([200, 201, 202]));

        // The date is refused, so its file stays on the item it arrived on.
        self::assertSame(103, $this->itemOf(203));
    }

    /** Strict notations read none of these four names, so the action moves nothing. */
    public function testStrictNotationsLeaveEveryFileWhereItIs(): void
    {
        $result = $this->rereader(SettingsRegistry::LIBRARY_EPISODE_NOTATIONS_STRICT)
            ->rereadUnder([self::LIBRARY_PATH]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['examined' => 4, 'linked' => 0, 'unchanged' => 4], $result->getValue());
        self::assertStringContainsString('none of them names an episode', $result->getMessage());
        self::assertSame([100, 101, 102, 103], array_map($this->itemOf(...), [200, 201, 202, 203]));
    }

    /**
     * The file rows are relinked and nothing else. A purge was the only way to re-read a name
     * before this, and it takes the history with it.
     */
    public function testNoFileRowIsAddedSoftDeletedOrMovedToAnotherTitle(): void
    {
        $before = $this->fileRows();

        $result = $this->rereader(SettingsRegistry::LIBRARY_EPISODE_NOTATIONS_EXTENDED)
            ->rereadUnder([self::LIBRARY_PATH]);
        self::assertTrue($result->isSuccess(), $result->getMessage());

        $after = $this->fileRows();
        self::assertSame(array_keys($before), array_keys($after), 'no file row was added or removed');
        foreach ($before as $id => $row) {
            self::assertSame($row['file_path'], $after[$id]['file_path'], 'file_path moved for id ' . $id);
            self::assertSame($row['created_at'], $after[$id]['created_at'], 'created_at moved for id ' . $id);
            self::assertNull($after[$id]['deleted_at'], 'file ' . $id . ' was soft-deleted');
        }

        $titles = $this->db->querySingle('SELECT COUNT(*) FROM media_titles');
        self::assertSame(1, $titles, 'the action minted a title');
    }

    /** A file that already parsed, and a companion, are not candidates and are not re-read. */
    public function testOnlyUnparsedFilesAreCandidates(): void
    {
        $result = $this->rereader(SettingsRegistry::LIBRARY_EPISODE_NOTATIONS_EXTENDED)
            ->rereadUnder([self::LIBRARY_PATH]);
        self::assertTrue($result->isSuccess(), $result->getMessage());

        self::assertSame(110, $this->itemOf(210), 'the companion moved off the title item');
        self::assertSame(111, $this->itemOf(211), 'a file that already parsed was re-read');
    }

    /** A path holding no unparsed file says so rather than answering with silence. */
    public function testAPathWithNothingToReadSaysSo(): void
    {
        $result = $this->rereader(SettingsRegistry::LIBRARY_EPISODE_NOTATIONS_EXTENDED)
            ->rereadUnder(['/media/elsewhere']);

        self::assertTrue($result->isSuccess());
        self::assertSame(['examined' => 0, 'linked' => 0, 'unchanged' => 0], $result->getValue());
        self::assertStringContainsString('already been read', $result->getMessage());
    }

    /** An empty scope is refused rather than read as every path. */
    public function testAnEmptyScopeIsRefused(): void
    {
        $result = $this->rereader(SettingsRegistry::LIBRARY_EPISODE_NOTATIONS_EXTENDED)->rereadUnder([]);

        self::assertTrue($result->isFailure());
    }

    private function rereader(string $notations): UnparsedNameRereader
    {
        $logger = self::createStub(LoggerInterface::class);
        $runnerFactory = new SqliteRunnerFactory();

        $libraryDb = self::createStub(MainDatabase::class);
        $libraryDb->method('getDb')->willReturn($this->db);

        $identity = new MediaIdentityRepository($libraryDb, $logger, $runnerFactory);

        $mediaTypeClassifier = self::createStub(MediaTypeClassifier::class);
        $mediaTypeClassifier->method('getMediaKind')->willReturn(MediaKind::Series);

        $optionsFactory = self::createStub(LibraryOptionsFactory::class);
        $optionsFactory->method('create')->willReturn(new LibraryScanOptions(self::PATTERN));

        $libraryRegistry = self::createStub(LibraryRegistry::class);
        $libraryRegistry->method('getEpisodeNotationsForPath')->willReturn($notations);

        // The real resolver, because the season every extended notation needs comes from the
        // folder above the file and a stub would supply it for free.
        $titlePathResolver = self::createStub(TitlePathResolver::class);
        $titlePathResolver->method('extractSeasonNumber')->willReturn(1);

        $resolver = new MediaItemIdentityResolver(
            $identity,
            $mediaTypeClassifier,
            new MediaKindEntryParsers(new SeriesEntryParser(new EpisodeParserFactory($logger), $optionsFactory, $libraryRegistry, $titlePathResolver, $logger)),
            new FilmFileRoleParser(),
            new \App\Library\Identity\FilmPartStacks($identity, new FilmFileRoleParser(), new \App\Library\Scanner\MediaPartParser(), $logger),
            new \App\Library\Identity\EntryPartStacks($identity, new \App\Library\Scanner\MediaPartParser(), $logger),
            $logger,
        );

        return new UnparsedNameRereader(
            new MediaFileLifecycleRepository(
                $libraryDb,
                $logger,
                $runnerFactory,
                self::createStub(MediaWriteTransaction::class),
                new MediaFileRepository($libraryDb, $logger, $runnerFactory),
            ),
            new MediaFileScopeRepository($libraryDb, $logger, $runnerFactory),
            $resolver,
            self::createStub(ResultHandler::class),
            $logger,
        );
    }

    private function itemOf(int $fileId): int
    {
        return (int) $this->db->querySingle('SELECT media_item_id FROM media_files WHERE id = ' . $fileId);
    }

    /**
     * The episode number each file now reaches through its item, in the order asked.
     *
     * @param list<int> $fileIds
     * @return list<int>
     */
    private function linkedEpisodesOf(array $fileIds): array
    {
        $episodes = [];
        foreach ($fileIds as $fileId) {
            $episodes[] = (int) $this->db->querySingle(
                'SELECT me.number FROM media_files mf
                 JOIN media_entry_items mei ON mei.media_item_id = mf.media_item_id
                 JOIN media_entries me ON me.id = mei.media_entry_id
                 WHERE mf.id = ' . $fileId,
            );
        }

        return $episodes;
    }

    /** @return array<int, array{file_path: string, created_at: string|null, deleted_at: string|null}> */
    private function fileRows(): array
    {
        $rows = [];
        $result = $this->db->query('SELECT id, file_path, created_at, deleted_at FROM media_files ORDER BY id');
        self::assertNotFalse($result);
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $rows[RowCast::int($row['id'] ?? null)] = [
                'file_path'  => RowCast::string($row['file_path'] ?? ''),
                'created_at' => RowCast::nullableString($row['created_at'] ?? null),
                'deleted_at' => RowCast::nullableString($row['deleted_at'] ?? null),
            ];
        }

        return $rows;
    }
}
