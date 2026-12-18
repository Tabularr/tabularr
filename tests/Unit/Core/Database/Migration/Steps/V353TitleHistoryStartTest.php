<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V353TitleHistoryStart;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/**
 * Mirrors: src/Core/Database/Migration/Steps/V353TitleHistoryStart.php
 *
 * A database that held titles before the Title History existed records when the history began: the
 * first row of the history, and the time of this update when it has none. A new database records nothing, because it keeps every title's
 * whole history.
 */
final class V353TitleHistoryStartTest extends TestCase
{
    private SqliteConnection $db;
    private SchemaDdlOperations $ddl;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $this->ddl = new SchemaDdlOperations($main, self::createStub(LoggerInterface::class));
        (new CurrentSchema($main, $this->ddl))->create();
        // The database as version 351 left it.
        self::assertTrue($this->db->exec('DROP TABLE media_title_history_starts'));
        self::assertTrue($this->db->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (1, 'A', '/m/A', 'movie', '2026-11-01 10:00:00', '2026-11-01 10:00:00')"));
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testANewDatabaseHasNoStart(): void
    {
        $db = new SqliteConnection(':memory:');
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);
        (new CurrentSchema($main, new SchemaDdlOperations($main, self::createStub(LoggerInterface::class))))->create();

        self::assertSame(0, $db->querySingle('SELECT COUNT(*) FROM media_title_history_starts'));
    }

    /** The history's first row is the earliest moment known to come after its start. */
    public function testTheStartIsTheFirstRowOfTheHistory(): void
    {
        $this->event(1_765_800_000);
        $this->event(1_765_900_000);

        $this->apply();

        self::assertSame(1_765_800_000, $this->began());
    }

    /**
     * A pre-update backup dates nothing, because the row of this update's backup is written after the
     * steps, and a database restored from before step 331 keeps the rows of backups made after it. On
     * a private copy of the shared database, at schema 330 with a 2026-12-17 backup row of an update
     * from 330, a start taken from that row read a day before the history existed.
     */
    public function testABackupOfAnEarlierUpdateDoesNotDateTheHistory(): void
    {
        $this->backup('pre_update_v0.2.0.23807-beta_from_v329_20261214_211026', '2026-12-14 21:10:26');
        $this->backup('pre_update_v0.2.0.24616-beta_from_v330_20261217_145053', '2026-12-17 14:51:35');
        $before = time();

        $this->apply();

        self::assertGreaterThanOrEqual($before, $this->began());
    }

    public function testWithNothingToDateItTheHistoryBeginsWithThisUpdate(): void
    {
        $before = time();
        $this->apply();

        self::assertGreaterThanOrEqual($before, $this->began());
        self::assertLessThanOrEqual(time(), $this->began());
    }

    public function testADatabaseWithNoTitleRecordsNoStart(): void
    {
        self::assertTrue($this->db->exec('DELETE FROM media_titles'));

        $this->apply();

        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM media_title_history_starts'));
    }

    public function testASecondRunChangesNothing(): void
    {
        $this->event(1_765_800_000);
        $this->apply();
        $this->event(1_765_000_000);
        $this->apply();

        self::assertSame(1_765_800_000, $this->began());
    }

    private function apply(): void
    {
        self::assertTrue((new V353TitleHistoryStart())->apply($this->db, $this->ddl, self::createStub(LoggerInterface::class))->isSuccess());
    }

    private function began(): int
    {
        $began = $this->db->querySingle('SELECT began_at FROM media_title_history_starts WHERE id = 1');
        self::assertIsInt($began);

        return $began;
    }

    private function event(int $at): void
    {
        self::assertTrue($this->db->exec("INSERT INTO media_title_events (media_title_id, at, action, actor, value) VALUES (1, $at, 1, 0, '/m/Old')"));
    }

    private function backup(string $name, string $createdAt): void
    {
        self::assertTrue($this->db->exec("INSERT INTO system_backups (backup_name, backup_path, created_at) VALUES ('$name', '/b/$name.db', '$createdAt')"));
    }
}
