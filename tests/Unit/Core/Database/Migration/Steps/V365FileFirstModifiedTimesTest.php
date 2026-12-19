<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V365FileFirstModifiedTimes;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Mirrors: src/Core/Database/Migration/Steps/V365FileFirstModifiedTimes.php
 *
 * A database of v364 holds no kept first modified times. The step creates the table and its triggers,
 * counts its writes, and keeps a row for each file whose oldest version is older than itself, the date
 * the walk through its versions gives, and a second run keeps the same rows.
 */
final class V365FileFirstModifiedTimesTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string NOW = '2026-12-19 10:00:00';

    private MainDatabase $main;

    private SqliteConnection $db;

    protected function setUp(): void
    {
        $dir = $this->createTemporaryDirectory('first-mtimes');
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($dir);
        $logger = self::createStub(LoggerInterface::class);
        $this->main = new MainDatabase(new SystemMonotonicClock(), $config, $logger);
        $this->db = $this->main->getDb();
        (new CurrentSchema($this->main, new SchemaDdlOperations($this->main, $logger)))->create();
        // The shape of v364: no table, no triggers, and no count.
        foreach ([...CurrentSchema::FILE_FIRST_MODIFIED_TRIGGERS, ...array_map(static fn(string $event): string => 'app_table_changes_media_file_first_mtimes_' . $event, ['inserted', 'updated', 'deleted'])] as $trigger) {
            $this->exec('DROP TRIGGER ' . $trigger);
        }
        $this->exec('DROP TABLE media_file_first_mtimes');
        $this->exec("DELETE FROM app_table_changes WHERE name = 'media_file_first_mtimes'");

        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (1, 'Show', '/tv/Show', 'series', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at) VALUES
            (1, 1, 'media', '" . self::NOW . "', '" . self::NOW . "'), (2, 1, 'media', '" . self::NOW . "', '" . self::NOW . "'), (3, 1, 'media', '" . self::NOW . "', '" . self::NOW . "')");
        // Line 1: a file renamed twice, its first version the oldest. Line 2: a file deleted and found
        // again, and the one found again rewritten. Line 3: one file. And a file with no line.
        $this->file(1, 1, 1_600_000_000, 'renamed');
        $this->file(2, 1, 1_650_000_000, 'processed');
        $this->file(3, 1, 1_700_000_000, null);
        $this->file(4, 2, 1_500_000_000, 'trashed');
        $this->file(5, 2, 1_550_000_000, 'changed');
        $this->file(6, 2, 1_560_000_000, null);
        $this->file(7, 3, 1_600_000_000, null);
        $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
            VALUES (8, NULL, '/tv/Show/8.mkv', '8.mkv', 'mkv', 5, 1600000000, '" . self::NOW . "')");
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testEachFileWhoseOldestVersionIsOlderKeepsThatVersionsTime(): void
    {
        self::assertTrue($this->apply());

        self::assertSame([[2, 1_600_000_000], [3, 1_600_000_000], [6, 1_550_000_000]], $this->kept());
        self::assertSame(1, RowCast::int($this->db->querySingle("SELECT COUNT(*) FROM app_table_changes WHERE name = 'media_file_first_mtimes'")));
    }

    public function testTheTriggersKeepTheRowsAfterTheStep(): void
    {
        self::assertTrue($this->apply());
        $changes = RowCast::int($this->db->querySingle("SELECT changes FROM app_table_changes WHERE name = 'media_file_first_mtimes'"));

        // The file found again comes in place of the one deleted, so it follows the deleted one too.
        $this->exec("UPDATE media_files SET deleted_reason = 'renamed' WHERE id = 4");

        self::assertSame([[2, 1_600_000_000], [3, 1_600_000_000], [5, 1_500_000_000], [6, 1_500_000_000]], $this->kept());
        self::assertGreaterThan($changes, RowCast::int($this->db->querySingle("SELECT changes FROM app_table_changes WHERE name = 'media_file_first_mtimes'")));
    }

    public function testASecondRunKeepsTheSameRows(): void
    {
        self::assertTrue($this->apply());
        self::assertTrue($this->apply());

        self::assertSame([[2, 1_600_000_000], [3, 1_600_000_000], [6, 1_550_000_000]], $this->kept());
    }

    private function apply(): bool
    {
        return (new V365FileFirstModifiedTimes())->apply($this->db, new SchemaDdlOperations($this->main, self::createStub(LoggerInterface::class)), self::createStub(LoggerInterface::class))->isSuccess();
    }

    /** @return list<array{int, int}> */
    private function kept(): array
    {
        $result = $this->db->query('SELECT media_file_id, first_mtime FROM media_file_first_mtimes ORDER BY media_file_id');
        self::assertNotFalse($result);
        $rows = [];
        while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            $rows[] = [RowCast::int($row[0]), RowCast::int($row[1])];
        }

        return $rows;
    }

    private function file(int $id, int $item, int $mtime, ?string $deletedReason): void
    {
        $deleted = $deletedReason === null ? 'NULL, NULL' : "'" . self::NOW . "', '{$deletedReason}'";
        $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at, deleted_at, deleted_reason)
            VALUES ({$id}, {$item}, '/tv/Show/{$id}.mkv', '{$id}.mkv', 'mkv', 5, {$mtime}, '" . self::NOW . "', {$deleted})");
    }

    private function exec(string $sql): void
    {
        self::assertNotFalse($this->db->exec($sql), $this->db->lastErrorMsg());
    }
}
