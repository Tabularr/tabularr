<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V166TrashEntriesOutlivePurge;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationFailureConnection;

/** V166 drops the foreign key, fills the carried columns from the file and its events, and runs once. */
final class V166TrashEntriesOutlivePurgeTest extends TestCase
{
    private MigrationFailureConnection $db;

    protected function setUp(): void
    {
        $this->db = new MigrationFailureConnection(':memory:');
        $this->db->exec('CREATE TABLE libraries (id INTEGER PRIMARY KEY, deleted_at TEXT)');
        $this->db->exec('CREATE TABLE library_paths (id INTEGER PRIMARY KEY, library_id INTEGER NOT NULL, path TEXT NOT NULL, deleted_at TEXT)');
        $this->db->exec('CREATE TABLE jobs (id INTEGER PRIMARY KEY, task_key TEXT NOT NULL)');
        $this->db->exec('CREATE TABLE media_files (
            id INTEGER PRIMARY KEY, file_path TEXT NOT NULL, filename TEXT NOT NULL, file_size INTEGER NOT NULL,
            deleted_at TEXT, deleted_reason TEXT
        )');
        $this->db->exec('CREATE TABLE media_file_events (
            id INTEGER PRIMARY KEY, media_file_id INTEGER NOT NULL, new_media_file_id INTEGER, job_id INTEGER,
            task_key TEXT NOT NULL, details_json TEXT, created_at TEXT NOT NULL
        )');
        $this->db->exec('CREATE TABLE media_file_trash_entries (
            media_file_id INTEGER PRIMARY KEY, trashed_path TEXT NOT NULL, deleted_at TEXT, deleted_reason TEXT,
            FOREIGN KEY (media_file_id) REFERENCES media_files(id)
        )');
        $this->db->exec("INSERT INTO libraries VALUES (1, NULL)");
        $this->db->exec("INSERT INTO library_paths VALUES (1, 1, '/tv', NULL)");
        $this->db->exec("INSERT INTO jobs VALUES (9, 'job-key')");
        $this->db->exec("INSERT INTO media_files VALUES (5, '/tv/Show/a.mkv', 'a.mkv', 1234, '2026-08-01 10:00:00', 'processed')");
        $this->db->exec("INSERT INTO media_files VALUES (6, '/tv/Show/b.mkv', 'b.mkv', 77, '2026-08-02 10:00:00', 'trashed')");
        $this->db->exec("INSERT INTO media_file_events VALUES (1, 5, 8, 9, 'event-key', '{}', '2026-08-01 10:00:00')");
        $this->db->exec("INSERT INTO media_file_trash_entries VALUES (5, '/trash/a.mkv.trashed', NULL, NULL)");
        $this->db->exec("INSERT INTO media_file_trash_entries VALUES (6, '/trash/b.mkv.trashed', '2026-09-01 00:00:00', 'expired')");
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testTheRebuiltRowsCarryWhatAPurgeWouldTakeAndNoForeignKey(): void
    {
        $step = new V166TrashEntriesOutlivePurge();

        self::assertSame(166, $step->targetVersion());
        self::assertTrue($this->apply($step)->isSuccess());

        self::assertSame(0, $this->db->querySingle("SELECT COUNT(*) FROM pragma_foreign_key_list('media_file_trash_entries')"));
        self::assertSame(
            ['/trash/a.mkv.trashed', null, null, '/tv/Show/a.mkv', 'a.mkv', 1234, '2026-08-01 10:00:00', 'processed', '/tv', 'job-key'],
            $this->row(5),
        );
        self::assertSame(
            ['/trash/b.mkv.trashed', '2026-09-01 00:00:00', 'expired', '/tv/Show/b.mkv', 'b.mkv', 77, '2026-08-02 10:00:00', 'trashed', '/tv', null],
            $this->row(6),
            'A marked row keeps its mark, and a file with no replacing run has no task.',
        );
    }

    public function testASecondRunChangesNothing(): void
    {
        $step = new V166TrashEntriesOutlivePurge();
        self::assertTrue($this->apply($step)->isSuccess());
        $this->db->exec("UPDATE media_file_trash_entries SET filename = 'kept.mkv' WHERE media_file_id = 5");

        self::assertTrue($this->apply($step)->isSuccess());

        self::assertSame('kept.mkv', $this->db->querySingle('SELECT filename FROM media_file_trash_entries WHERE media_file_id = 5'));
    }

    public function testAFailedRebuildLeavesTheOldTable(): void
    {
        $this->db->failNext('exec', 'DROP TABLE media_file_trash_entries');

        $result = $this->apply(new V166TrashEntriesOutlivePurge());

        self::assertTrue($result->isDatabaseFailure());
        self::assertSame(2, $this->db->querySingle('SELECT COUNT(*) FROM media_file_trash_entries'));
        self::assertSame(1, $this->db->querySingle("SELECT COUNT(*) FROM pragma_foreign_key_list('media_file_trash_entries')"));
    }

    /** @return list<mixed> */
    private function row(int $mediaFileId): array
    {
        $result = $this->db->query(
            'SELECT trashed_path, deleted_at, deleted_reason, source_path, filename, file_size, trashed_at, trashed_reason, library_root, task_key
               FROM media_file_trash_entries WHERE media_file_id = ' . $mediaFileId,
        );
        self::assertNotFalse($result);
        $row = $result->fetchArray(SQLITE3_NUM);
        self::assertIsArray($row);

        return array_values($row);
    }

    /** @return Result<null> */
    private function apply(V166TrashEntriesOutlivePurge $step): Result
    {
        $logger = self::createStub(LoggerInterface::class);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);

        return $step->apply($this->db, new SchemaDdlOperations($main, $logger), $logger);
    }
}
