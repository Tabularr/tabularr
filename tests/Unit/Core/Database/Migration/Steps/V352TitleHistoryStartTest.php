<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V352TitleHistoryStart;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/**
 * Mirrors: src/Core/Database/Migration/Steps/V352TitleHistoryStart.php
 *
 * A database that held titles before the Title History existed records when the history began: the
 * first row of the history or the update that created it, whichever came first, and the time of
 * this update when it has neither. A new database records nothing, because it keeps every title's
 * whole history.
 */
final class V352TitleHistoryStartTest extends TestCase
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
        self::assertTrue($this->db->exec('DROP TABLE media_title_history_start'));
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

        self::assertSame(0, $db->querySingle('SELECT COUNT(*) FROM media_title_history_start'));
    }

    /** The history's first row is the earliest moment known, before the update's backup. */
    public function testTheStartIsTheFirstRowOfTheHistory(): void
    {
        $this->backup('pre_update_v0.2.0.24616-beta_from_v330_20261214_201017', '2026-12-14 20:10:17');
        $this->event(1_765_800_000);
        $this->event(1_765_900_000);

        $this->apply();

        self::assertSame(1_765_800_000, $this->began());
    }

    /**
     * With no row in the history, the update that came from below version 331 dates it, the newest
     * of them, and a backup of a later update or of another kind does not.
     */
    public function testWithNoRowTheUpdateThatCreatedTheHistoryDatesIt(): void
    {
        $this->backup('pre_update_v0.2.0-beta_from_v288_20261204_101010', '2026-12-04 10:10:10');
        $this->backup('pre_update_v0.2.0.23807-beta_from_v329_20261214_211026', '2026-12-14 21:10:26');
        $this->backup('pre_update_v0.2.0.24616-beta_from_v340_20261217_145053', '2026-12-17 14:51:35');
        $this->backup('scheduled_20261218_030000', '2026-12-18 03:00:00');

        $this->apply();

        self::assertSame((int) strtotime('2026-12-14 21:10:26 UTC'), $this->began());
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

        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM media_title_history_start'));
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
        self::assertTrue((new V352TitleHistoryStart())->apply($this->db, $this->ddl, self::createStub(LoggerInterface::class))->isSuccess());
    }

    private function began(): int
    {
        $began = $this->db->querySingle('SELECT began_at FROM media_title_history_start WHERE id = 1');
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
