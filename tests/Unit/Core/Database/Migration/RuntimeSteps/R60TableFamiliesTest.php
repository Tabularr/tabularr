<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeSteps\R60TableFamilies;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;
use Tests\Support\NamesBeforeTableFamilies;
use Tests\Support\TableFamilyStepCheck;

/** R60 renames the runtime tables and columns outside their family, and every row and statistic stays. */
final class R60TableFamiliesTest extends TestCase
{
    /**
     * `mediaserver_owed_reads` and its indexes as a fresh runtime.db built them until
     * R125OwedWorkFromRuntimeIntoTheLedger moved its rows into the main database's ledger, because
     * a fresh runtime.db no longer has the table this step renames.
     */
    private const array OWED_READS = [
        'CREATE TABLE IF NOT EXISTS "runtime"."mediaserver_owed_reads" (
                connection_id       INTEGER NOT NULL,
                media_file_id       INTEGER NOT NULL,
                title_path          TEXT    NOT NULL,
                owed_at             TEXT    NOT NULL,
                reads               INTEGER NOT NULL DEFAULT 0,
                next_read_at        TEXT    NOT NULL,
                rescan_asked_at TEXT,
                app_change          INTEGER NOT NULL DEFAULT 0 CHECK (app_change IN (0, 1)),
                remote_library_id   TEXT,
                library_mark        TEXT,
                scan_mark           TEXT,
                first_fill          INTEGER NOT NULL DEFAULT 0,
                PRIMARY KEY (connection_id, media_file_id)
            ) WITHOUT ROWID',
        'CREATE INDEX IF NOT EXISTS runtime.idx_mediaserver_owed_reads_next
            ON mediaserver_owed_reads(next_read_at)',
        'CREATE INDEX IF NOT EXISTS runtime.idx_mediaserver_owed_reads_library
            ON mediaserver_owed_reads(connection_id, remote_library_id) WHERE remote_library_id IS NOT NULL',
    ];

    private SqliteConnection $db;

    protected function setUp(): void
    {
        $this->db = self::runtimeDatabase();
        NamesBeforeTableFamilies::runtime($this->db);
        foreach (array_keys(R60TableFamilies::TABLES) as $table) {
            TableFamilyStepCheck::seedOneRow($this->db, 'runtime', $table);
        }
        self::assertTrue($this->db->exec('ANALYZE runtime'));
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testItTargetsSixty(): void
    {
        self::assertSame(60, (new R60TableFamilies())->targetVersion());
        self::assertNotSame('', (new R60TableFamilies())->describe());
    }

    public function testEveryRowAndStatisticGoesWithItsTable(): void
    {
        $old = array_keys(R60TableFamilies::TABLES);
        $new = array_values(R60TableFamilies::TABLES);
        $statistics = TableFamilyStepCheck::statistics($this->db, 'runtime', $old);
        self::assertNotSame([], $statistics);

        $this->apply();

        foreach (R60TableFamilies::TABLES as $was => $is) {
            self::assertSame(1, $this->db->querySingle("SELECT COUNT(*) FROM runtime.{$is}"), $is);
            self::assertSame(0, $this->db->querySingle("SELECT COUNT(*) FROM runtime.sqlite_master WHERE name = '{$was}'"));
        }
        self::assertSame('recorded_at', $this->db->querySingle('SELECT owed_at FROM runtime.mediaserver_owed_reads'));
        self::assertSame('rescan_requested_at', $this->db->querySingle('SELECT rescan_asked_at FROM runtime.mediaserver_owed_reads'));
        self::assertSame(1, $this->db->querySingle('SELECT remote_artist_id FROM runtime.mediamanager_artist_folders'));
        self::assertSame('connection_key', $this->db->querySingle('SELECT connection_config_key FROM runtime.connection_change_cursors'));
        self::assertSame('root_folders', $this->db->querySingle('SELECT root_folders_json FROM runtime.mediamanager_root_reads'));
        $renamed = [];
        foreach ($statistics as $key => $stat) {
            [$table, $index] = explode('/', $key, 2);
            $index = str_replace(['job_file_list', 'lidarr_artist_folders', 'mediaserver_pending_reads', ...$old], ['job_listed_files', 'mediamanager_artist_folders', 'mediaserver_owed_reads', ...$new], $index);
            $renamed[R60TableFamilies::TABLES[$table] . '/' . $index] = $stat;
        }
        ksort($renamed);
        self::assertSame($renamed, TableFamilyStepCheck::statistics($this->db, 'runtime', $new));
    }

    public function testTheTablesAndIndexesReadAsAFreshBuildsDo(): void
    {
        $this->apply();
        $fresh = self::runtimeDatabase();
        $tables = array_values(R60TableFamilies::TABLES);

        self::assertSame(TableFamilyStepCheck::definitions($fresh, 'runtime', $tables), TableFamilyStepCheck::definitions($this->db, 'runtime', $tables));
        $fresh->close();
    }

    /** An earlier step that swept today's schema left empty tables under the new names, and they give way. */
    public function testAnEmptyTableUnderTheNewNameGivesWay(): void
    {
        (new RuntimeSchema())->ensure($this->db);
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM runtime.job_listed_files'));

        $this->apply();

        self::assertSame(1, $this->db->querySingle('SELECT COUNT(*) FROM runtime.job_listed_files'));
        self::assertSame(0, $this->db->querySingle("SELECT COUNT(*) FROM runtime.sqlite_master WHERE name = 'job_file_list'"));
    }

    public function testASecondRunChangesNothing(): void
    {
        $this->apply();
        $before = TableFamilyStepCheck::definitions($this->db, 'runtime', array_values(R60TableFamilies::TABLES));

        $this->apply();

        self::assertSame($before, TableFamilyStepCheck::definitions($this->db, 'runtime', array_values(R60TableFamilies::TABLES)));
    }

    private function apply(): void
    {
        $logger = self::createStub(LoggerInterface::class);
        $result = (new R60TableFamilies())->apply($this->db, new RuntimeDdlOperations(), $logger);
        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    private static function runtimeDatabase(): SqliteConnection
    {
        $db = new SqliteConnection(':memory:');
        self::assertTrue($db->exec("ATTACH DATABASE ':memory:' AS runtime"));
        self::assertTrue($db->exec('CREATE TABLE main.media_files (id INTEGER PRIMARY KEY)'));
        (new RuntimeSchema())->ensure($db);
        foreach (self::OWED_READS as $sql) {
            self::assertTrue($db->exec($sql), $db->lastErrorMsg());
        }

        return $db;
    }
}
