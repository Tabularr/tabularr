<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\Migration\Steps\V101TagArchiveReason;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationV81Fixture;

/**
 * V101 adds the archive columns to `tags`, and a tag archived before it reads as archived by
 * the user at an unknown time. The v100 shape comes from the v81 fixture walked through the
 * real steps before V101.
 */
final class V101TagArchiveReasonTest extends TestCase
{
    private const string NOW = '2026-09-27 00:00:00';

    private SqliteConnection $db;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        MigrationV81Fixture::load($this->db);
        self::assertTrue($this->db->exec('PRAGMA foreign_keys = ON'));
        foreach (SchemaMigrator::migrationSteps() as $step) {
            if ($step->targetVersion() < 101) {
                self::assertTrue($this->applyStep($step)->isSuccess(), $step::class);
            }
        }

        $now = self::NOW;
        $this->exec("INSERT INTO connections (id, type, name, config_key) VALUES (1, 'radarr', 'Radarr', 'radarr_main')");
        $this->exec("INSERT INTO tags (id, tag_key, label, label_normalized, is_archived, created_at, updated_at) VALUES
            (1, 'kids', 'Kids', 'kids', 0, '{$now}', '{$now}'),
            (2, 'old', 'Old', 'old', 1, '{$now}', '{$now}')");
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testItTargetsOneHundredAndOne(): void
    {
        self::assertSame(101, (new V101TagArchiveReason())->targetVersion());
    }

    public function testAnArchivedTagReadsAsArchivedByTheUserAtAnUnknownTime(): void
    {
        self::assertTrue($this->apply()->isSuccess());

        self::assertSame(
            '1:-:-:-,2:user:-:-',
            $this->rows(),
        );
    }

    public function testTheKindRefusesAValueOutsideItsTwo(): void
    {
        self::assertTrue($this->apply()->isSuccess());

        self::assertFalse(@$this->db->exec("UPDATE tags SET archive_kind = 'other' WHERE id = 1"));
        self::assertTrue($this->db->exec("UPDATE tags SET archive_kind = 'remote_deleted', archive_connection_id = 1 WHERE id = 1"));
        self::assertFalse(@$this->db->exec('UPDATE tags SET archive_connection_id = 99 WHERE id = 1'));
    }

    public function testApplyingTwiceChangesNothing(): void
    {
        self::assertTrue($this->apply()->isSuccess());
        $this->exec("UPDATE tags SET archive_kind = 'remote_deleted', archive_connection_id = 1 WHERE id = 2");
        self::assertTrue($this->apply()->isSuccess());

        self::assertSame('1:-:-:-,2:remote_deleted:1:-', $this->rows());
    }

    /** @return Result<null> */
    private function apply(): Result
    {
        return $this->applyStep(new V101TagArchiveReason());
    }

    /** @return Result<null> */
    private function applyStep(MigrationStep $step): Result
    {
        $logger = self::createStub(LoggerInterface::class);
        $library = self::createStub(MainDatabase::class);
        $library->method('getDb')->willReturn($this->db);

        return $step->apply($this->db, new SchemaDdlOperations($library, $logger), $logger);
    }

    private function rows(): string
    {
        $result = $this->db->query('SELECT id, archive_kind, archive_connection_id, archived_at FROM tags ORDER BY id');
        self::assertNotFalse($result);
        $out = [];
        while (is_array($row = $result->fetchArray(SQLITE3_ASSOC))) {
            $out[] = implode(':', array_map(
                static fn(mixed $value): string => $value === null ? '-' : (is_scalar($value) ? (string) $value : '?'),
                array_values($row),
            ));
        }
        $result->finalize();

        return implode(',', $out);
    }

    private function exec(string $sql): void
    {
        self::assertTrue($this->db->exec($sql), $this->db->lastErrorMsg());
    }
}
