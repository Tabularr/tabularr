<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\Migration\Steps\V119TrashUnmonitoredItems;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationV81Fixture;

/**
 * V119 adds `media_file_unmonitored_items`, whose rows go with their file or connection. The
 * v118 shape comes from the v81 fixture walked through the real steps.
 */
final class V119TrashUnmonitoredItemsTest extends TestCase
{
    private const string NOW = '2026-10-04 00:00:00';

    private SqliteConnection $db;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        MigrationV81Fixture::load($this->db);
        foreach (SchemaMigrator::migrationSteps() as $step) {
            if ($step->targetVersion() < 119) {
                self::assertTrue($this->applyStep($step)->isSuccess(), $step::class);
            }
        }

        $now = self::NOW;
        $this->exec("INSERT INTO connections (id, type, name, config_key) VALUES (1, 'sonarr', 'Sonarr', 'sonarr_main'), (2, 'lidarr', 'Lidarr', 'lidarr_main')");
        $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES
            (10, 1, '/tv/Show/a.mkv', 'a.mkv', 'mkv', 1, 1, '{$now}'),
            (11, 1, '/music/Album/01.flac', '01.flac', 'flac', 1, 1, '{$now}')");
        self::assertTrue($this->db->exec('PRAGMA foreign_keys = ON'));
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testItTargetsOneHundredAndNineteen(): void
    {
        self::assertSame(119, (new V119TrashUnmonitoredItems())->targetVersion());
    }

    public function testRowsNameAKnownTargetAndGoWithTheirFileAndConnection(): void
    {
        self::assertTrue($this->apply()->isSuccess());
        $now = self::NOW;

        $this->exec("INSERT INTO media_file_unmonitored_items (media_file_id, connection_id, target, remote_id, unmonitored_at) VALUES
            (10, 1, 'episode', 58, '{$now}'), (10, 1, 'episode', 59, '{$now}'), (11, 2, 'album', 153, '{$now}')");
        self::assertFalse(@$this->db->exec("INSERT INTO media_file_unmonitored_items (media_file_id, connection_id, target, remote_id, unmonitored_at)
            VALUES (10, 1, 'series', 1, '{$now}')"), 'A series is not something a trash unmonitors.');
        self::assertFalse(@$this->db->exec("INSERT INTO media_file_unmonitored_items (media_file_id, connection_id, target, remote_id, unmonitored_at)
            VALUES (99, 1, 'episode', 1, '{$now}')"), 'A row names a file that exists.');

        $this->exec('DELETE FROM media_files WHERE id = 10');
        self::assertSame(1, $this->db->querySingle('SELECT COUNT(*) FROM media_file_unmonitored_items'));

        $this->exec('DELETE FROM connections WHERE id = 2');
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM media_file_unmonitored_items'));
    }

    public function testApplyingTwiceChangesNothing(): void
    {
        self::assertTrue($this->apply()->isSuccess());
        $this->exec("INSERT INTO media_file_unmonitored_items (media_file_id, connection_id, target, remote_id, unmonitored_at) VALUES (10, 1, 'episode', 58, '" . self::NOW . "')");

        self::assertTrue($this->apply()->isSuccess());

        self::assertSame(1, $this->db->querySingle('SELECT COUNT(*) FROM media_file_unmonitored_items'));
    }

    /** @return Result<null> */
    private function apply(): Result
    {
        return $this->applyStep(new V119TrashUnmonitoredItems());
    }

    /** @return Result<null> */
    private function applyStep(MigrationStep $step): Result
    {
        $logger = self::createStub(LoggerInterface::class);
        $library = self::createStub(MainDatabase::class);
        $library->method('getDb')->willReturn($this->db);

        return $step->apply($this->db, new SchemaDdlOperations($library, $logger), $logger);
    }

    private function exec(string $sql): void
    {
        self::assertTrue($this->db->exec($sql), $this->db->lastErrorMsg());
    }
}
