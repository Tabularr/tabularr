<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\Migration\Steps\V94JobTables;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationDatabaseSnapshot;
use Tests\Support\MigrationFailureConnection;
use Tests\Support\MigrationV81Fixture;

/**
 * V94 gives the job and task tables their foreign keys and standard names, and adds
 * `job_settings`.
 *
 * The v93 shape comes from the v81 fixture walked through the real steps V82 to V93, and
 * the rebuild runs against a real SQLite engine with foreign keys on.
 */
final class V94JobTablesTest extends TestCase
{
    private MigrationFailureConnection $db;

    protected function setUp(): void
    {
        $this->db = new MigrationFailureConnection(':memory:');
        MigrationV81Fixture::load($this->db);
        self::assertTrue($this->db->exec('PRAGMA foreign_keys = ON'));
        foreach (SchemaMigrator::migrationSteps() as $step) {
            if ($step->targetVersion() < 94) {
                self::assertTrue($this->applyStep($step)->isSuccess(), $step::class);
            }
        }

        $now = '2026-09-26 00:00:00';
        $this->exec("INSERT INTO media_titles (id, title, title_path, created_at, updated_at) VALUES (1, 'Show', '/tv', '{$now}', '{$now}')");
        $this->exec("INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at) VALUES (1, 1, 'title', '{$now}', '{$now}')");
        $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES
            (10, 1, '/tv/a.mkv', 'a.mkv', 'mkv', 1, 1, '{$now}'), (11, 1, '/tv/b.mkv', 'b.mkv', 'mkv', 1, 1, '{$now}'),
            (12, 1, '/tv/c.mkv', 'c.mkv', 'mkv', 1, 1, '{$now}')");
        $this->exec("INSERT INTO schedules (id, schedule_name, task_id, next_due_at, last_job_id) VALUES
            (1, 'Nightly', 'clean-subtitles', '2026-09-27 00:00:00', 2), (2, 'Gone', 'clean-subtitles', '2026-09-27 00:00:00', 99)");
        $this->exec("INSERT INTO task_presets (id, preset_name, task_id) VALUES (5, 'Default', 'clean-subtitles')");
        $this->exec("INSERT INTO jobs (id, task_id, status, schedule_id, progress_stages) VALUES
            (1, 'clean-subtitles', 'completed', 1, '[{\"key\":\"scan\"}]'), (2, 'fix-subtitles', 'completed', 77, NULL)");
        $this->exec("INSERT INTO job_preset_snapshots (job_id, position, source_preset_id, preset_name, task_id, options_json) VALUES
            (1, 0, 5, 'Default', 'clean-subtitles', '{}'), (2, 0, 6, 'Deleted', 'fix-subtitles', '{}')");
        $this->exec("INSERT INTO job_path_locks (path, job_id) VALUES ('/tv/a.mkv', 1), ('/tv/b.mkv', 55)");
        $this->exec("INSERT INTO media_file_events (id, media_file_id, job_id, task_id, event_type) VALUES
            (1, 10, 1, 'clean-subtitles', 'success'), (2, 11, 88, 'clean-subtitles', 'changed')");
        $this->exec("INSERT INTO task_file_processed (task_id, media_file_id, status, job_id) VALUES
            ('clean-subtitles', 10, 'evaluated', 1), ('clean-subtitles', 11, 'failed', 88)");
        $this->exec("INSERT INTO staged_outputs (id, job_id, task_id, media_file_id, source_path, source_size, source_mtime, outputs_json, staged_at) VALUES
            (1, 1, 'clean-subtitles', 10, '/tv/a.mkv', 1, 1, '[]', '2026-09-26 00:00:00'),
            (2, 66, 'fix-subtitles', 11, '/tv/b.mkv', 1, 1, '[]', '2026-09-26 00:00:00')");
    }

    /** Failed statements leave every schema object and row at the previous version. */
    #[DataProvider('failureStatements')]
    public function testFailurePreservesThePreviousDatabase(string $operation, string $statement): void
    {

        $this->db->exec('PRAGMA user_version = 93');
        if ($operation === 'trigger') {
            $this->db->exec($statement);
        } else {
            $this->db->failNext($operation, $statement);
        }
        $before = MigrationDatabaseSnapshot::read($this->db);
        $logger = self::createStub(LoggerInterface::class);
        $library = self::createStub(MainDatabase::class);
        $library->method('getDb')->willReturn($this->db);

        $result = (new V94JobTables())->apply($this->db, new SchemaDdlOperations($library, $logger), $logger);

        self::assertTrue($result->isFailure(), $result->getMessage());
        self::assertStringContainsString('migration_failure_probe', $result->getMessage());
        if ($statement !== 'BEGIN IMMEDIATE') {
            self::assertSame($before, MigrationDatabaseSnapshot::read($this->db));
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function failureStatements(): iterable
    {
        yield 'begin' => ['exec', 'BEGIN IMMEDIATE'];
        yield 'exec-1' => ['exec', 'CREATE TABLE staged_outputs_v94'];
        yield 'exec-2' => ['exec', 'CREATE TABLE IF NOT EXISTS job_settings'];
        yield 'commit' => ['exec', 'COMMIT'];
    }

    public function testNullStagesAndCaseVariantTaskIdsKeepTheirRows(): void
    {
        $this->exec("INSERT INTO jobs (id, task_id, schedule_id, progress_stages) VALUES
            (3, 'Fix-subtitles', NULL, NULL), (4, 'fix-subtitles', NULL, NULL)");

        self::assertTrue($this->apply()->isSuccess());

        self::assertSame(['task_id' => 'Fix-subtitles', 'schedule_id' => null, 'progress_stages_json' => null], $this->row('SELECT task_id, schedule_id, progress_stages_json FROM jobs WHERE id = 3'));
        self::assertSame('fix-subtitles|Fix-subtitles|fix-subtitles', $this->db->querySingle("SELECT group_concat(task_id, '|') FROM (SELECT task_id FROM jobs WHERE id IN (2, 3, 4) ORDER BY id)"));
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testTargetVersionIsNinetyFour(): void
    {
        self::assertSame(94, (new V94JobTables())->targetVersion());
    }

    public function testRowsKeepTheirValuesUnderTheNewNames(): void
    {
        self::assertTrue($this->apply()->isSuccess());

        self::assertSame('[{"key":"scan"}]', $this->db->querySingle('SELECT progress_stages_json FROM jobs WHERE id = 1'));
        self::assertSame(['id' => 1, 'kind' => 'success', 'job_id' => 1], $this->row('SELECT id, kind, job_id FROM media_file_events WHERE id = 1'));
        self::assertSame(
            ['task_id' => 'clean-subtitles', 'media_file_id' => 10, 'status' => 'evaluated', 'job_id' => 1],
            $this->row('SELECT task_id, media_file_id, status, job_id FROM task_processed_files WHERE media_file_id = 10'),
        );
        self::assertSame(0, (int) $this->db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE name = 'task_file_processed'"));
        self::assertSame(1, (int) $this->db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'job_settings'"));
    }

    /** History outlives a missing job or schedule, and loses only the reference. */
    public function testAMissingParentIsClearedWhereHistoryOutlivesIt(): void
    {
        self::assertTrue($this->apply()->isSuccess());

        self::assertNull($this->db->querySingle('SELECT schedule_id FROM jobs WHERE id = 2'));
        self::assertSame(1, $this->db->querySingle('SELECT schedule_id FROM jobs WHERE id = 1'));
        self::assertNull($this->db->querySingle('SELECT last_job_id FROM schedules WHERE id = 2'));
        self::assertSame(2, $this->db->querySingle('SELECT last_job_id FROM schedules WHERE id = 1'));
        self::assertNull($this->db->querySingle('SELECT job_id FROM media_file_events WHERE id = 2'));
        self::assertNull($this->db->querySingle('SELECT job_id FROM task_processed_files WHERE media_file_id = 11'));
        self::assertNull($this->db->querySingle('SELECT source_preset_id FROM job_preset_snapshots WHERE job_id = 2'));
    }

    /** A lock or a staged output whose job is gone has nothing left to belong to. */
    public function testARowThatCannotOutliveItsJobIsDropped(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->with(self::stringContains('Dropped 1 staged output'));

        self::assertTrue($this->applyStep(new V94JobTables(), $logger)->isSuccess());

        self::assertSame(['/tv/a.mkv'], $this->column('SELECT path FROM job_path_locks'));
        self::assertSame([1], $this->column('SELECT id FROM staged_outputs'));
        self::assertSame(0, (int) $this->db->querySingle('SELECT COUNT(*) FROM pragma_foreign_key_check'));
    }

    /** An event or marker of a purged file is dropped, and an event's missing output is cleared. */
    public function testARowOfAMissingFileIsDroppedAndAMissingOutputCleared(): void
    {
        $this->exec("INSERT INTO media_file_events (id, media_file_id, new_media_file_id, task_id, event_type) VALUES
            (3, 10, 12, 'clean-subtitles', 'replaced'), (4, 10, 404, 'clean-subtitles', 'replaced'), (5, 404, NULL, 'clean-subtitles', 'success')");
        $this->exec("INSERT INTO task_file_processed (task_id, media_file_id, status) VALUES ('fix-subtitles', 404, 'evaluated')");

        self::assertTrue($this->apply()->isSuccess());

        self::assertSame([1, 2, 3, 4], $this->column('SELECT id FROM media_file_events ORDER BY id'));
        self::assertSame(12, $this->db->querySingle('SELECT new_media_file_id FROM media_file_events WHERE id = 3'));
        self::assertNull($this->db->querySingle('SELECT new_media_file_id FROM media_file_events WHERE id = 4'));
        self::assertSame([10, 11], $this->column('SELECT media_file_id FROM task_processed_files ORDER BY media_file_id'));
        self::assertSame(0, (int) $this->db->querySingle('SELECT COUNT(*) FROM pragma_foreign_key_check'));
    }

    /** A file cannot be deleted while an event or marker still names it, so the purge clears them first. */
    public function testAFileNamedByHistoryIsNotDeletable(): void
    {
        self::assertTrue($this->apply()->isSuccess());

        self::assertFalse(@$this->db->exec('DELETE FROM media_files WHERE id = 10'), 'An event and a marker name file 10.');
        $this->exec('DELETE FROM media_file_events WHERE media_file_id = 10 OR new_media_file_id = 10');
        $this->exec('DELETE FROM task_processed_files WHERE media_file_id = 10');
        $this->exec('DELETE FROM staged_outputs WHERE media_file_id = 10');
        self::assertTrue($this->db->exec('DELETE FROM media_files WHERE id = 10'), $this->db->lastErrorMsg());
    }

    public function testEachReferenceDeletesAsDecided(): void
    {
        self::assertTrue($this->apply()->isSuccess());

        $actions = [];
        foreach (['jobs', 'schedules', 'job_preset_snapshots', 'job_path_locks', 'media_file_events', 'task_processed_files', 'staged_outputs', 'job_settings'] as $table) {
            $result = $this->db->query("SELECT \"from\", \"table\", on_delete FROM pragma_foreign_key_list('" . $table . "') ORDER BY \"from\"");
            self::assertNotFalse($result);
            while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
                $actions[] = $table . '.' . RowCast::string($row['from']) . ' ' . RowCast::string($row['table']) . ' ' . RowCast::string($row['on_delete']);
            }
            $result->finalize();
        }

        self::assertSame([
            'jobs.schedule_id schedules SET NULL',
            'schedules.last_job_id jobs SET NULL',
            'job_preset_snapshots.job_id jobs CASCADE',
            'job_preset_snapshots.source_preset_id task_presets SET NULL',
            'job_path_locks.job_id jobs CASCADE',
            'media_file_events.job_id jobs SET NULL',
            'media_file_events.media_file_id media_files NO ACTION',
            'media_file_events.new_media_file_id media_files NO ACTION',
            'task_processed_files.job_id jobs SET NULL',
            'task_processed_files.media_file_id media_files NO ACTION',
            'staged_outputs.job_id jobs RESTRICT',
            'job_settings.job_id jobs CASCADE',
        ], $actions);
    }

    /** Pruning a job clears history's reference, takes its settings, and cannot take a staged job. */
    public function testDeletingAJobFollowsTheForeignKeys(): void
    {
        self::assertTrue($this->apply()->isSuccess());
        $this->exec("INSERT INTO job_settings (job_id, settings_json) VALUES (2, '{}')");
        $this->exec("INSERT INTO staged_outputs (job_id, task_id, media_file_id, source_path, source_size, source_mtime, outputs_json, staged_at)
            VALUES (1, 'fix-subtitles', 12, '/tv/c.mkv', 1, 1, '[]', '2026-09-26 00:00:00')");

        $this->exec('DELETE FROM jobs WHERE id = 2');

        self::assertNull($this->db->querySingle('SELECT last_job_id FROM schedules WHERE id = 1'));
        self::assertSame(0, (int) $this->db->querySingle('SELECT COUNT(*) FROM job_settings'));
        self::assertSame(0, (int) $this->db->querySingle('SELECT COUNT(*) FROM job_preset_snapshots WHERE job_id = 2'));
        self::assertFalse(@$this->db->exec('DELETE FROM jobs WHERE id = 1'), 'A job with staged output is kept.');
        self::assertSame(1, (int) $this->db->querySingle('SELECT COUNT(*) FROM jobs WHERE id = 1'));
    }

    public function testAnIdTheOldTableIssuedIsNeverIssuedAgain(): void
    {
        $this->exec("INSERT INTO jobs (id, task_id) VALUES (500, 'clean-subtitles')");
        $this->exec('DELETE FROM jobs WHERE id = 500');

        self::assertTrue($this->apply()->isSuccess());
        $this->exec("INSERT INTO jobs (task_id) VALUES ('clean-subtitles')");

        self::assertSame(501, $this->db->lastInsertRowID());
    }

    public function testStatisticsFollowTheRenamedTableAndIndexes(): void
    {
        $this->exec('ANALYZE');
        self::assertTrue($this->apply()->isSuccess());

        $carried = $this->column("SELECT idx FROM sqlite_stat1 WHERE tbl = 'task_processed_files' ORDER BY idx");
        self::assertSame(['idx_task_processed_files_file', 'sqlite_autoindex_task_processed_files_1'], $carried);
        self::assertSame(0, (int) $this->db->querySingle("SELECT COUNT(*) FROM sqlite_stat1 WHERE tbl = 'task_file_processed'"));
        self::assertSame(1, (int) $this->db->querySingle("SELECT COUNT(*) FROM sqlite_stat1 WHERE tbl = 'jobs' AND idx = 'idx_jobs_status'"));
    }

    public function testASecondRunChangesNothing(): void
    {
        self::assertTrue($this->apply()->isSuccess());
        $snapshot = MigrationDatabaseSnapshot::read($this->db);
        $before = $this->column("SELECT sql FROM sqlite_master WHERE sql IS NOT NULL ORDER BY name");

        self::assertTrue($this->apply()->isSuccess());
        self::assertSame($snapshot, MigrationDatabaseSnapshot::read($this->db));

        self::assertSame($before, $this->column("SELECT sql FROM sqlite_master WHERE sql IS NOT NULL ORDER BY name"));
        self::assertSame(1, (int) $this->db->querySingle('PRAGMA foreign_keys'));
    }

    /** @return Result<mixed> */
    private function applyStep(MigrationStep $step, ?LoggerInterface $logger = null): Result
    {
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);
        $logger ??= self::createStub(LoggerInterface::class);

        return $step->apply($this->db, new SchemaDdlOperations($mainDatabase, $logger), $logger);
    }

    /** @return Result<mixed> */
    private function apply(): Result
    {
        return $this->applyStep(new V94JobTables());
    }

    private function exec(string $sql): void
    {
        self::assertTrue($this->db->exec($sql), $sql . ' | ' . $this->db->lastErrorMsg());
    }

    /** @return array<string, mixed> */
    private function row(string $sql): array
    {
        $row = $this->db->querySingle($sql, true);
        self::assertIsArray($row, $sql);
        /** @var array<string, mixed> $row */

        return $row;
    }

    /** @return list<mixed> */
    private function column(string $sql): array
    {
        $result = $this->db->query($sql);
        self::assertNotFalse($result, $sql);
        $values = [];
        while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            $values[] = $row[0];
        }
        $result->finalize();

        return $values;
    }
}
