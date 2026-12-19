<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V363OwedTablesIntoTheLedger;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use App\Library\Owed\OwedWorkLedger;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Mirrors: src/Core/Database/Migration/Steps/V363OwedTablesIntoTheLedger.php
 *
 * The owed work of the five tables of v362 becomes rows of the ledger, each table a reason of its own,
 * with every value the reason keeps, the tables, their indexes, and their triggers go, the ledger takes
 * the indexes their reads need, the triggers that record a connection turned off and settle a trash
 * record write the ledger, and a second run changes nothing.
 */
final class V363OwedTablesIntoTheLedgerTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string THEN = '2026-12-01 10:00:00';

    private MainDatabase $main;

    private SqliteConnection $db;

    protected function setUp(): void
    {
        $dir = $this->createTemporaryDirectory('owed-ledger');
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($dir);
        $logger = self::createStub(LoggerInterface::class);
        $this->main = new MainDatabase(new SystemMonotonicClock(), $config, $logger);
        $this->db = $this->main->getDb();
        (new CurrentSchema($this->main, new SchemaDdlOperations($this->main, $logger)))->create();
        // The shape of v362: the five tables with their indexes and triggers, and the ledger without
        // the indexes and triggers the step gives it.
        foreach (['idx_scan_owed_work_items_path', 'idx_scan_owed_work_items_remote'] as $index) {
            $this->exec('DROP INDEX ' . $index);
        }
        foreach (['connections_file_added_in_use', 'scan_owed_work_items_settle_trash_entry', 'scan_owed_work_items_settle_trash_entry_path', 'scan_owed_work_items_settle_trash_copy'] as $trigger) {
            $this->exec('DROP TRIGGER ' . $trigger);
        }
        $this->exec('CREATE TABLE media_title_owed_merges (media_title_id INTEGER PRIMARY KEY, owed_at TEXT NOT NULL, generation INTEGER NOT NULL DEFAULT 1,
            data_went INTEGER NOT NULL DEFAULT 1, FOREIGN KEY (media_title_id) REFERENCES media_titles(id))');
        $this->exec('CREATE TABLE connection_owed_title_merges (id INTEGER PRIMARY KEY AUTOINCREMENT, connection_id INTEGER NOT NULL UNIQUE)');
        $this->exec('CREATE TABLE connection_owed_file_dates (connection_id INTEGER PRIMARY KEY, after_file_id INTEGER NOT NULL DEFAULT 0)');
        $this->exec("CREATE TRIGGER connections_file_added_in_use AFTER UPDATE OF enabled, deleted_at ON connections
            BEGIN INSERT INTO connection_owed_file_dates (connection_id, after_file_id) VALUES (NEW.id, 0) ON CONFLICT(connection_id) DO UPDATE SET after_file_id = 0; END");
        $this->exec(CurrentSchema::mediaManagerOwedPathsDdl());
        $this->exec(CurrentSchema::mediaOwedTrashRecordsDdl());

        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (3, 'plex', 'Plex', 'plex'), (4, 'sonarr', 'Sonarr', 'sonarr')");
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES
            (1, 'One', '/tv/One', 'series', '" . self::THEN . "', '" . self::THEN . "'), (2, 'Two', '/tv/Two', 'series', '" . self::THEN . "', '" . self::THEN . "')");
        $this->exec("INSERT INTO media_title_owed_merges (media_title_id, owed_at, generation, data_went) VALUES (1, '" . self::THEN . "', 4, 1), (2, '2026-12-02 00:00:00', 1, 0)");
        $this->exec('INSERT INTO connection_owed_title_merges (connection_id) VALUES (4), (3)');
        $this->exec('INSERT INTO connection_owed_file_dates (connection_id, after_file_id) VALUES (3, 120000)');
        $this->exec("INSERT INTO mediamanager_owed_paths (media_title_id, connection_id, remote_id, from_path, owed_at, attempted_at, last_error)
            VALUES (1, 4, '77', '/tv/Old One', '" . self::THEN . "', '2026-12-03 00:00:00', 'Sonarr did not answer'), (2, 4, '78', '/tv/Old Two', '" . self::THEN . "', NULL, NULL)");
        $this->exec("INSERT INTO media_owed_trash_records (id, trash_path, source_path, anchor_path, role, media_file_id, original_path, held_title_path, job_id, task_key, owner_pid, owner_start, created_at)
            VALUES (5, '/trash/b.srt', '/tv/One/b.srt', '/tv/One/b.mkv', 'trashed-with', 9, NULL, '/tv/One', 12, 'delete-title', 4242, 'start', '" . self::THEN . "'),
                   (6, '/trash/a.mkv', '/tv/One/a.mkv', '/tv/One/a.mkv', '', 0, '/tv/One/a.orig.mkv', NULL, 0, '', 4242, 'start', '" . self::THEN . "')");
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testEveryOwedRowMovesIntoTheLedgerAndTheTablesGo(): void
    {
        $sequence = $this->value("SELECT value FROM scan_owed_sequences WHERE name = 'scan_owed_work_items'");

        self::assertTrue($this->apply());

        $seq = RowCast::int($sequence) + 1;
        self::assertSame(
            [
                [OwedWorkLedger::CONNECTION_TITLE_MERGES, '', 4, '', null, 0, $seq],
                [OwedWorkLedger::CONNECTION_TITLE_MERGES, '', 3, '', null, 0, $seq],
                [OwedWorkLedger::FILE_ADDED_DATES, '', 3, '', '120000', 0, $seq],
                [OwedWorkLedger::MEDIA_MANAGER_PATH, '4', 1, '', '{"remote_id":"77","from_path":"/tv/Old One","attempted_at":"2026-12-03 00:00:00","last_error":"Sonarr did not answer"}', 1, $seq],
                [OwedWorkLedger::MEDIA_MANAGER_PATH, '4', 2, '', '{"remote_id":"78","from_path":"/tv/Old Two","attempted_at":null,"last_error":null}', 0, $seq],
                [OwedWorkLedger::TITLE_MERGE, '', 1, '', '1', 0, $seq],
                [OwedWorkLedger::TITLE_MERGE, '', 2, '', '0', 0, $seq],
                [OwedWorkLedger::TRASH_RECORD, '12', 9, '/trash/b.srt', '{"source_path":"/tv/One/b.srt","anchor_path":"/tv/One/b.mkv","role":"trashed-with","original_path":null,"held_title_path":"/tv/One","task_key":"delete-title","owner_pid":4242,"owner_start":"start"}', 0, $seq],
                [OwedWorkLedger::TRASH_RECORD, '0', 0, '/trash/a.mkv', '{"source_path":"/tv/One/a.mkv","anchor_path":"/tv/One/a.mkv","role":"","original_path":"/tv/One/a.orig.mkv","held_title_path":null,"task_key":"","owner_pid":4242,"owner_start":"start"}', 0, $seq],
            ],
            $this->rows('SELECT reason, source, subject_id, subject_path, detail, attempts, written_seq FROM scan_owed_work_items ORDER BY reason, id'),
        );
        self::assertSame([['2026-12-02 00:00:00']], $this->rows("SELECT written_at FROM scan_owed_work_items WHERE reason = 'title-merge' AND subject_id = 2"));
        self::assertSame([['/trash/b.srt'], ['/trash/a.mkv']], $this->rows("SELECT subject_path FROM scan_owed_work_items WHERE reason = 'trash-record' ORDER BY id"), 'the trash records keep the order they were written in');
        self::assertSame(
            [],
            $this->rows("SELECT name FROM sqlite_master WHERE name IN ('media_title_owed_merges', 'connection_owed_title_merges', 'connection_owed_file_dates', 'mediamanager_owed_paths',
                'media_owed_trash_records', 'idx_mediamanager_owed_paths_remote', 'idx_media_owed_trash_records_path', 'idx_media_owed_trash_records_job')
                OR name LIKE 'media_owed_trash_records_%'"),
        );
        self::assertSame(
            [['connections_file_added_in_use'], ['idx_scan_owed_work_items_path'], ['idx_scan_owed_work_items_remote'], ['scan_owed_work_items_settle_trash_copy'],
                ['scan_owed_work_items_settle_trash_entry'], ['scan_owed_work_items_settle_trash_entry_path']],
            $this->rows("SELECT name FROM sqlite_master WHERE name IN ('connections_file_added_in_use', 'idx_scan_owed_work_items_path', 'idx_scan_owed_work_items_remote')
                OR name LIKE 'scan_owed_work_items_settle_%' ORDER BY name"),
        );

        $before = $this->rows('SELECT * FROM scan_owed_work_items ORDER BY id');
        self::assertTrue($this->apply());
        self::assertSame($before, $this->rows('SELECT * FROM scan_owed_work_items ORDER BY id'), 'a second run changes nothing');
    }

    public function testTheTriggersWriteTheLedger(): void
    {
        self::assertTrue($this->apply());
        $this->exec("INSERT INTO media_files (id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES (9, '/tv/One/a.mkv', 'a.mkv', 'mkv', 1, 1, '" . self::THEN . "')");
        $this->exec("INSERT INTO mediaserver_files (media_file_id, connection_id, service, remote_file_id, created_at, updated_at) VALUES (9, 3, 'plex', 'f9', '" . self::THEN . "', '" . self::THEN . "')");
        $sequence = RowCast::int($this->value("SELECT value FROM scan_owed_sequences WHERE name = 'scan_owed_work_items'"));

        $this->exec('UPDATE connections SET enabled = 0 WHERE id = 3');
        $this->exec("INSERT INTO media_file_trash_entries (media_file_id, trashed_path) VALUES (9, '/trash/a.mkv')");

        self::assertSame([['0', $sequence + 1]], $this->rows("SELECT detail, written_seq FROM scan_owed_work_items WHERE reason = 'file-added-dates' AND subject_id = 3"), 'the place starts again');
        self::assertSame([['/trash/b.srt']], $this->rows("SELECT subject_path FROM scan_owed_work_items WHERE reason = 'trash-record'"), 'the recorded copy settles its record');
        $plan = $this->rows("EXPLAIN QUERY PLAN SELECT id FROM scan_owed_work_items WHERE reason = 'media-manager-path' AND source = '4' AND json_extract(detail, '$.remote_id') = '77'");
        self::assertStringContainsString('idx_scan_owed_work_items_remote', implode("\n", array_map(static fn(array $row): string => RowCast::string($row[3]), $plan)));
    }

    private function apply(): bool
    {
        $step = new V363OwedTablesIntoTheLedger();
        self::assertSame(363, $step->targetVersion());

        return $step->apply($this->db, new SchemaDdlOperations($this->main, self::createStub(LoggerInterface::class)), self::createStub(LoggerInterface::class))->isSuccess();
    }

    private function value(string $sql): mixed
    {
        return $this->db->querySingle($sql);
    }

    /** @return list<list<int|string|null>> */
    private function rows(string $sql): array
    {
        $result = $this->db->query($sql);
        self::assertNotFalse($result, $this->db->lastErrorMsg());
        $rows = [];
        while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            $rows[] = array_map(static fn(mixed $value): int|string|null => is_int($value) || $value === null ? $value : RowCast::string($value), $row);
        }

        return $rows;
    }

    private function exec(string $sql): void
    {
        self::assertTrue($this->db->exec($sql), $sql . ' ' . $this->db->lastErrorMsg());
    }
}
