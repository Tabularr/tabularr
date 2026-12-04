<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V131LibraryPathMediaServersFlag;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationDatabaseSnapshot;
use Tests\Support\MigrationFailureConnection;

/**
 * V131 drops `library_paths.media_servers_disabled` and keeps every row and every binding.
 *
 * Applying the step twice changes nothing, and a failing drop leaves the v130 database as
 * it was.
 */
final class V131LibraryPathMediaServersFlagTest extends TestCase
{
    private MigrationFailureConnection $db;

    protected function setUp(): void
    {
        $this->db = new MigrationFailureConnection(':memory:');
        $this->db->exec(<<<'SQL'
            CREATE TABLE library_paths (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                library_id INTEGER NOT NULL,
                path TEXT NOT NULL,
                media_type TEXT NOT NULL DEFAULT 'unknown',
                title_depth INTEGER NOT NULL DEFAULT 1,
                media_manager_connection_id INTEGER,
                media_servers_disabled INTEGER NOT NULL DEFAULT 0,
                deleted_at TEXT,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            );
            CREATE TABLE library_path_media_servers (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                library_path_id INTEGER NOT NULL,
                connection_id INTEGER NOT NULL,
                FOREIGN KEY(library_path_id) REFERENCES library_paths(id) ON DELETE CASCADE
            );
            INSERT INTO library_paths (id, library_id, path, media_type, title_depth, media_servers_disabled, created_at, updated_at) VALUES
                (1, 1, '/media/Series/TV', 'series', 2, 0, '2026-01-01 00:00:00', '2026-01-01 00:00:00'),
                (2, 1, '/media/Downloads', 'unknown', 1, 1, '2026-01-01 00:00:00', '2026-01-01 00:00:00');
            INSERT INTO library_path_media_servers (library_path_id, connection_id) VALUES (1, 4), (1, 7);
            SQL);
    }

    public function testItTargetsOneHundredThirtyOne(): void
    {
        self::assertSame(131, (new V131LibraryPathMediaServersFlag())->targetVersion());
    }

    public function testTheColumnGoesAndEveryRowStays(): void
    {
        $this->apply();
        $this->apply();

        self::assertNotContains('media_servers_disabled', $this->column('SELECT name FROM pragma_table_info(\'library_paths\')'));
        self::assertSame(
            [[1, '/media/Series/TV', 'series', 2], [2, '/media/Downloads', 'unknown', 1]],
            $this->rows('SELECT id, path, media_type, title_depth FROM library_paths ORDER BY id'),
        );
        self::assertSame([[1, 4], [1, 7]], $this->rows('SELECT library_path_id, connection_id FROM library_path_media_servers ORDER BY id'));
    }

    public function testFailurePreservesThePreviousDatabase(): void
    {
        $this->db->failNext('exec', 'ALTER TABLE library_paths DROP COLUMN');
        $before = MigrationDatabaseSnapshot::read($this->db);

        $result = $this->run131();

        self::assertTrue($result->isFailure(), $result->getMessage());
        self::assertStringContainsString('migration_failure_probe', $result->getMessage());
        self::assertSame($before, MigrationDatabaseSnapshot::read($this->db));
    }

    private function apply(): void
    {
        $result = $this->run131();

        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /** @return Result<null> */
    private function run131(): Result
    {
        $logger = self::createStub(LoggerInterface::class);
        $library = self::createStub(MainDatabase::class);
        $library->method('getDb')->willReturn($this->db);

        return (new V131LibraryPathMediaServersFlag())->apply($this->db, new SchemaDdlOperations($library, $logger), $logger);
    }

    /** @return list<mixed> */
    private function column(string $sql): array
    {
        return array_map(static fn(array $row): mixed => $row[0], $this->rows($sql));
    }

    /** @return list<list<mixed>> */
    private function rows(string $sql): array
    {
        $rows = [];
        $result = $this->db->query($sql);
        self::assertNotFalse($result);
        while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            $rows[] = $row;
        }

        return $rows;
    }
}
