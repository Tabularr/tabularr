<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteConnectionFactory;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Library\Files\MediaWriteTransaction;
use PHPUnit\Framework\TestCase;

/** Builds library mutation fixtures against the current schema in memory. */
abstract class LibraryMutationDatabaseTest extends TestCase
{
    use AssertsResults;

    protected SqliteConnection $db;
    protected MainDatabase $main;
    protected LoggerInterface $logger;
    protected SqliteRunnerFactory $factory;
    protected MediaWriteTransaction $transaction;

    protected function setUp(): void
    {
        $this->db = $this->openDatabase($this->databasePath());
        $this->logger = self::createStub(LoggerInterface::class);
        (new SqliteConnectionFactory())->configure($this->db, $this->logger);
        $this->main = self::createStub(MainDatabase::class);
        $this->main->method('getDb')->willReturn($this->db);
        $this->main->method('getDatabasePath')->willReturn($this->databasePath());
        $this->factory = new SqliteRunnerFactory();
        (new CurrentSchema($this->main, new SchemaDdlOperations($this->main, $this->logger)))->create();
        OwedWorkViews::create($this->db);
        $this->transaction = new MediaWriteTransaction($this->main, $this->logger, $this->factory);
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /**
     * The database the test opens, which is in memory unless a test names a file, as a test does
     * whose second connection stands for another process.
     */
    protected function databasePath(): string
    {
        return ':memory:';
    }

    /** The connection to that database. A test that reads the statements the code prepares opens one that records them. */
    protected function openDatabase(string $path): SqliteConnection
    {
        return new SqliteConnection($path);
    }

    /** Executes fixture SQL and checks the seed before testing behavior. */
    protected function exec(string $sql): void
    {
        self::assertTrue($this->db->exec($sql), $this->db->lastErrorMsg());
    }

    /** @return list<array<string, mixed>> */
    protected function rows(string $sql): array
    {
        $result = $this->db->query($sql);
        self::assertNotFalse($result);
        $rows = $result->fetchAll(SQLITE3_ASSOC);
        self::assertNotFalse($rows);
        $result->finalize();

        return $rows;
    }

    /** Seeds one album track with matching title, item, volume, entry, and file ids. */
    protected function seedTrack(int $id = 1): void
    {
        $this->exec("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at)
            VALUES ({$id}, '/music/Album {$id}', 'album', '2026-01-01 00:00:00', '2026-01-01 00:00:00')");
        $this->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at)
            VALUES ({$id}, {$id}, 1, '2026-01-01 00:00:00', '2026-01-01 00:00:00')");
        $this->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at)
            VALUES ({$id}, {$id}, {$id}, 1, '2026-01-01 00:00:00', '2026-01-01 00:00:00')");
        $this->exec("INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at)
            VALUES ({$id}, {$id}, 'media', '2026-01-01 00:00:00', '2026-01-01 00:00:00')");
        $this->exec("INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at)
            VALUES ({$id}, {$id}, {$id}, 1, '2026-01-01 00:00:00')");
        $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
            VALUES ({$id}, {$id}, '/music/Album {$id}/01.flac', '01.flac', 'flac', 1, 1, '2026-01-01 00:00:00')");
    }
}
