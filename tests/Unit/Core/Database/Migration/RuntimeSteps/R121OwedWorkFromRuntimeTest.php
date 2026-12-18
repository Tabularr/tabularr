<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\RuntimeSteps\R121OwedWorkFromRuntime;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/**
 * Mirrors: src/Core/Database/Migration/RuntimeSteps/R121OwedWorkFromRuntime.php
 *
 * An update loses no owed work: each owed row runtime.db kept becomes a row of the main database's
 * ledger with what it said, each waiting scan keeps the count of the launches of each source that
 * joined it, and the runtime tables go.
 */
final class R121OwedWorkFromRuntimeTest extends TestCase
{
    private SqliteConnection $db;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        (new CurrentSchema($main, new SchemaDdlOperations($main, self::createStub(LoggerInterface::class))))->create();
        self::assertTrue($this->db->exec("ATTACH DATABASE ':memory:' AS runtime"));
        foreach ([...RuntimeSchema::scanOwedTitleReadStatements(), ...RuntimeSchema::owedTrackListingStatements(), ...RuntimeSchema::metadataProviderOwedFetchStatements(), ...RuntimeSchema::scanJoinStatements(), ...RuntimeSchema::scanWatchIntakeStatements()] as $statement) {
            self::assertTrue($this->db->exec($statement));
        }
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testEveryOwedRowMovesIntoTheLedgerAndTheTablesGo(): void
    {
        self::assertTrue($this->db->exec("INSERT INTO runtime.scan_owed_title_reads VALUES ('/m/Music/Album', 'audio', '2026-12-01 10:00:00'), ('/m/TV/Show', NULL, '2026-12-01 10:00:01')"));
        self::assertTrue($this->db->exec("INSERT INTO runtime.media_file_owed_track_listings VALUES (70, '2026-12-02 10:00:00')"));
        self::assertTrue($this->db->exec("INSERT INTO runtime.metadataprovider_owed_fetches VALUES (3, 11, '2026-12-03 10:00:00', 2, '2026-12-04 10:00:00', 1), (4, 12, '2026-12-03 11:00:00', 0, NULL, 0)"));
        self::assertTrue($this->db->exec("INSERT INTO runtime.scan_watch_intake_reads VALUES (5, '2026-12-03 12:00:00')"));

        self::assertTrue((new R121OwedWorkFromRuntime())->apply($this->db, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess());

        self::assertSame([
            ['provider-fetch', '3', 11, '', 'credits', 2, '2026-12-04 10:00:00', '2026-12-03 10:00:00'],
            ['provider-fetch', '4', 12, '', null, 0, null, '2026-12-03 11:00:00'],
            ['scan-title-read', '', 0, '/m/Music/Album', 'audio', 0, null, '2026-12-01 10:00:00'],
            ['scan-title-read', '', 0, '/m/TV/Show', null, 0, null, '2026-12-01 10:00:01'],
            ['subtitle-track-listing', '', 70, '', null, 0, null, '2026-12-02 10:00:00'],
        ], $this->rows('SELECT reason, source, subject_id, subject_path, detail, attempts, due_at, written_at FROM scan_owed_work_items ORDER BY reason, source, subject_path'));
        self::assertSame(1, $this->db->querySingle('SELECT COUNT(DISTINCT written_seq) FROM scan_owed_work_items'));
        self::assertSame(1, $this->db->querySingle("SELECT value FROM scan_owed_sequences WHERE name = 'scan_owed_work_items'"));
        self::assertSame(0, $this->db->querySingle("SELECT COUNT(*) FROM runtime.sqlite_master WHERE name IN ('scan_owed_title_reads', 'media_file_owed_track_listings', 'metadataprovider_owed_fetches', 'scan_joins', 'scan_watch_intake_reads')"));
    }

    /** A waiting scan keeps the count of the launches of each source that joined it, and a finished run's counts go with the table. */
    public function testAWaitingScanKeepsTheLaunchesOfEachSource(): void
    {
        self::assertTrue($this->db->exec("INSERT INTO jobs (id, task_key, status, options_json, finished_at) VALUES
            (7, 'library-scan', 'queued', '{\"scan_gates\":\"scan\",\"owed_folders\":true}', NULL),
            (8, 'library-scan', 'completed', '{\"scan_gates\":\"scan\"}', '2026-12-01 10:00:00')"));
        self::assertTrue($this->db->exec("INSERT INTO runtime.scan_joins VALUES (7, 'watch', 3), (7, 'sonarr', 1), (8, 'watch', 2)"));

        self::assertTrue((new R121OwedWorkFromRuntime())->apply($this->db, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess());

        self::assertSame('{"sonarr":1,"watch":3}', $this->db->querySingle("SELECT json_extract(options_json, '$.scan_requests') FROM jobs WHERE id = 7"));
        self::assertSame(1, $this->db->querySingle("SELECT json_extract(options_json, '$.owed_folders') FROM jobs WHERE id = 7"));
        self::assertNull($this->db->querySingle("SELECT json_extract(options_json, '$.scan_requests') FROM jobs WHERE id = 8"));
    }

    /** A runtime.db that a fresh install built has none of the tables, and the step changes nothing. */
    public function testARuntimeDatabaseWithoutTheTablesChangesNothing(): void
    {
        foreach (['scan_owed_title_reads', 'media_file_owed_track_listings', 'metadataprovider_owed_fetches', 'scan_joins', 'scan_watch_intake_reads'] as $table) {
            self::assertTrue($this->db->exec('DROP TABLE runtime.' . $table));
        }

        self::assertTrue((new R121OwedWorkFromRuntime())->apply($this->db, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess());

        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM scan_owed_work_items'));
        self::assertSame(0, $this->db->querySingle("SELECT value FROM scan_owed_sequences WHERE name = 'scan_owed_work_items'"));
    }

    /** @return list<list<mixed>> */
    private function rows(string $sql): array
    {
        $result = $this->db->query($sql);
        self::assertNotFalse($result);
        $rows = [];
        while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            $rows[] = $row;
        }
        $result->finalize();

        return $rows;
    }
}
