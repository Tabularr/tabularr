<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeSteps\R38TrashRecordsToMain;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use PHPUnit\Framework\TestCase;

/**
 * R38 copies each usable trash entry and the live track edit records into the main database,
 * then drops both runtime columns.
 *
 * An entry the media ledger already records, a bare file name and an entry that is not an
 * object stay behind. A copy that runs again adds nothing, and a main database below V165
 * holds the data in runtime.db until it is migrated.
 */
final class R38TrashRecordsToMainTest extends TestCase
{
    private SqliteConnection $db;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $this->db->enableExceptions(true);
        $this->db->exec(<<<'SQL'
            CREATE TABLE media_files (id INTEGER PRIMARY KEY, file_path TEXT NOT NULL, deleted_at TEXT);
            CREATE TABLE libraries (id INTEGER PRIMARY KEY, deleted_at TEXT);
            CREATE TABLE library_paths (id INTEGER PRIMARY KEY, library_id INTEGER NOT NULL, path TEXT NOT NULL, deleted_at TEXT);
            CREATE TABLE jobs (id INTEGER PRIMARY KEY, task_key TEXT NOT NULL);
            CREATE TABLE media_file_events (id INTEGER PRIMARY KEY, media_file_id INTEGER NOT NULL, job_id INTEGER, task_key TEXT);
            CREATE TABLE media_file_trash_entries (media_file_id INTEGER PRIMARY KEY, trashed_path TEXT NOT NULL);
            INSERT INTO media_files VALUES (100, '/tv/Show/a.mkv', NULL), (200, '/tv/Show/b.mkv', '2026-01-01'),
                (201, '/tv/Show/b.v2.mkv', '2026-01-02'), (202, '/tv/Show/b.v3.mkv', NULL),
                (300, '/tv/Show/c.mkv', '2026-01-01'), (301, '/tv/Show/c.v2.mkv', '2026-01-02');
            INSERT INTO libraries VALUES (1, NULL), (2, '2026-01-01');
            INSERT INTO library_paths VALUES (1, 1, '/tv/', NULL), (2, 2, '/tv/Show', NULL);
            INSERT INTO jobs VALUES (10, 'clean-subtitles');
            INSERT INTO media_file_events (media_file_id, job_id, task_key) VALUES (999, 11, 'extract-subtitles');
            INSERT INTO media_file_trash_entries VALUES (100, '/srv/trash/Task/Show/a.mkv.trashed');
            ATTACH DATABASE ':memory:' AS runtime;
            CREATE TABLE runtime.job_files (
                id INTEGER PRIMARY KEY, job_id INTEGER NOT NULL, media_file_id INTEGER NOT NULL,
                new_media_file_id INTEGER, file_path TEXT, trash_files_json TEXT, track_revert_json TEXT, created_at TEXT
            );
            SQL);
        $this->insertJobFile(1, 10, 100, null, '/tv/Show/a.mkv', (string) json_encode([
            ['role' => 'original', 'filename' => 'Task/Show/a.mkv.trashed'],
            ['role' => 'extracted_subtitle', 'filename' => 'Task/Show/a.en.srt', 'track' => 2],
            ['role' => 'cleaned_subtitle', 'filename' => 'Task\\Show\\a.en.clean.srt', 'track' => 'two'],
            ['role' => 'original_subtitle', 'filename' => 'legacy.srt'],
            'Task/Show/not-an-object.srt',
            ['role' => 'original_subtitle'],
        ]), null, '2026-10-01 10:00:00');
        $this->insertJobFile(2, 10, 100, null, null, '{broken', null, '2026-10-01 10:00:00');
        $this->insertJobFile(3, 11, 999, null, '/gone/Show/d.mkv', '[{"role":"extracted_subtitle","filename":"/gone/.trash/d.srt"}]', null, null);
        // Two edits of one version, the newer one current, and one whose output was replaced.
        $this->insertJobFile(4, 10, 200, 201, null, null, '{"older":1}', '2026-10-01 10:00:00');
        $this->insertJobFile(5, 12, 200, 202, null, null, '{"newer":1}', '2026-10-02 10:00:00');
        $this->insertJobFile(6, 12, 300, 301, null, null, '{"spent":1}', '2026-10-02 10:00:00');
        $this->insertJobFile(7, 12, 300, null, null, null, '{"no output":1}', '2026-10-02 10:00:00');
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testEachUsableEntryAndLiveRecordIsCopiedAndTheColumnsAreDropped(): void
    {
        $this->createMainTables();

        self::assertSame(38, (new R38TrashRecordsToMain())->targetVersion());
        self::assertTrue($this->apply()->isSuccess());

        self::assertSame([
            [100, '/tv/Show/a.mkv', '/tv', 10, 'clean-subtitles', 'extracted_subtitle', 'Task/Show/a.en.srt', 2, '2026-10-01 10:00:00'],
            [100, '/tv/Show/a.mkv', '/tv', 10, 'clean-subtitles', 'cleaned_subtitle', 'Task/Show/a.en.clean.srt', null, '2026-10-01 10:00:00'],
            [999, '/gone/Show/d.mkv', null, 11, 'extract-subtitles', 'extracted_subtitle', '/gone/.trash/d.srt', null, null],
        ], $this->rows('SELECT media_file_id, source_path, library_root, job_id, task_key, role, trash_path, track,
            CASE WHEN job_id = 11 THEN NULL ELSE created_at END FROM task_trash_copies ORDER BY id'));
        self::assertSame([[200, 202, 12, '{"newer":1}']], $this->rows('SELECT media_file_id, output_media_file_id, job_id, revert_json FROM task_track_reverts'));
        self::assertSame([false, false], [$this->hasColumn('trash_files_json'), $this->hasColumn('track_revert_json')]);
        self::assertSame(7, $this->db->querySingle('SELECT COUNT(*) FROM runtime.job_files'), 'The run rows stay.');

        self::assertTrue($this->apply()->isSuccess(), 'A second boot finds nothing to move.');
        self::assertSame(3, $this->db->querySingle('SELECT COUNT(*) FROM task_trash_copies'));
    }

    /** The copy commits before the drop, so a step that stopped between them runs again without duplicates. */
    public function testACopyThatRunsAgainAddsNothing(): void
    {
        $this->createMainTables();
        $this->db->exec("INSERT INTO task_trash_copies (media_file_id, source_path, job_id, task_key, role, trash_path, track, created_at)
            VALUES (100, '/tv/Show/a.mkv', 10, 'clean-subtitles', 'extracted_subtitle', 'Task/Show/a.en.srt', 2, '2026-10-01 10:00:00')");
        $this->db->exec("INSERT INTO task_track_reverts VALUES (200, 202, 12, '{\"newer\":1}', '2026-10-02 10:00:00')");

        self::assertTrue($this->apply()->isSuccess());

        self::assertSame([3, 1], [
            $this->db->querySingle('SELECT COUNT(*) FROM task_trash_copies'),
            $this->db->querySingle('SELECT COUNT(*) FROM task_track_reverts'),
        ]);
    }

    /** A main database below V165 keeps the records in runtime.db, and the step retries on the next boot. */
    public function testRecordsWaitForTheMainTables(): void
    {
        $result = $this->apply();

        self::assertTrue($result->isDatabaseFailure());
        self::assertSame([true, true], [$this->hasColumn('trash_files_json'), $this->hasColumn('track_revert_json')]);
    }

    /** With nothing to move the columns go at once, whatever version the main database is. */
    public function testNothingToMoveDropsTheColumnsWithoutTheMainTables(): void
    {
        $this->db->exec('UPDATE runtime.job_files SET trash_files_json = \'["legacy.srt"]\', track_revert_json = NULL');

        self::assertTrue($this->apply()->isSuccess());

        self::assertSame([false, false], [$this->hasColumn('trash_files_json'), $this->hasColumn('track_revert_json')]);
    }

    /** @return Result<mixed> */
    private function apply(): Result
    {
        return (new R38TrashRecordsToMain())->apply($this->db, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class));
    }

    private function createMainTables(): void
    {
        $this->db->exec(CurrentSchema::taskTrashCopiesDdl());
        $this->db->exec(CurrentSchema::taskTrackRevertsDdl());
    }

    private function hasColumn(string $column): bool
    {
        return (new RuntimeDdlOperations())->columnExists($this->db, 'job_files', $column);
    }

    private function insertJobFile(int $id, int $jobId, int $mediaFileId, ?int $newId, ?string $path, ?string $trash, ?string $revert, ?string $createdAt): void
    {
        $stmt = $this->db->prepare('INSERT INTO runtime.job_files VALUES (:id, :job, :file, :new, :path, :trash, :revert, :created)');
        self::assertNotFalse($stmt);
        $stmt->bindValue(':id', $id, SQLITE3_INTEGER);
        $stmt->bindValue(':job', $jobId, SQLITE3_INTEGER);
        $stmt->bindValue(':file', $mediaFileId, SQLITE3_INTEGER);
        $stmt->bindValue(':new', $newId, $newId === null ? SQLITE3_NULL : SQLITE3_INTEGER);
        $stmt->bindValue(':path', $path, $path === null ? SQLITE3_NULL : SQLITE3_TEXT);
        $stmt->bindValue(':trash', $trash, $trash === null ? SQLITE3_NULL : SQLITE3_TEXT);
        $stmt->bindValue(':revert', $revert, $revert === null ? SQLITE3_NULL : SQLITE3_TEXT);
        $stmt->bindValue(':created', $createdAt, $createdAt === null ? SQLITE3_NULL : SQLITE3_TEXT);
        self::assertNotFalse($stmt->execute());
        $stmt->close();
    }

    /** @return list<list<mixed>> */
    private function rows(string $sql): array
    {
        $result = $this->db->query($sql);
        self::assertNotFalse($result);
        $rows = [];
        while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            $rows[] = array_values($row);
        }
        $result->finalize();

        return $rows;
    }
}
