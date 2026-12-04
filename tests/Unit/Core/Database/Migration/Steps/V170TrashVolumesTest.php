<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V170TrashVolumes;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/**
 * V170 adds `trash_volume` to both trash ledgers. Rows already there keep every value and start
 * with no volume, and applying the step twice changes nothing.
 */
final class V170TrashVolumesTest extends TestCase
{
    private SqliteConnection $db;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $this->db->exec('CREATE TABLE media_file_trash_entries (media_file_id INTEGER PRIMARY KEY, trashed_path TEXT NOT NULL, task_key TEXT)');
        $this->db->exec('CREATE TABLE task_trash_copies (id INTEGER PRIMARY KEY, trash_path TEXT NOT NULL, created_at TEXT NOT NULL)');
        $this->db->exec("INSERT INTO media_file_trash_entries VALUES (5, '/trash/a.mkv', 'x')");
        $this->db->exec("INSERT INTO task_trash_copies VALUES (7, '/trash/b.srt', '2026-11-01 00:00:00')");
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testItTargetsOneHundredSeventy(): void
    {
        self::assertSame(170, (new V170TrashVolumes())->targetVersion());
    }

    public function testBothLedgersGainAnEmptyVolumeColumnOnce(): void
    {
        $this->apply();
        $this->apply();

        self::assertSame([5, '/trash/a.mkv', 'x', null], $this->row('SELECT media_file_id, trashed_path, task_key, trash_volume FROM media_file_trash_entries'));
        self::assertSame([7, '/trash/b.srt', '2026-11-01 00:00:00', null], $this->row('SELECT id, trash_path, created_at, trash_volume FROM task_trash_copies'));
    }

    private function apply(): void
    {
        $logger = self::createStub(LoggerInterface::class);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);

        $result = (new V170TrashVolumes())->apply($this->db, new SchemaDdlOperations($main, $logger), $logger);

        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /** @return list<mixed> */
    private function row(string $sql): array
    {
        $result = $this->db->query($sql);
        self::assertNotFalse($result);
        $row = $result->fetchArray(SQLITE3_NUM);
        $result->finalize();
        self::assertIsArray($row);

        return array_values($row);
    }
}
