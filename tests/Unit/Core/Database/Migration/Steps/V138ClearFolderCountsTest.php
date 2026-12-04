<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V138ClearFolderCounts;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\MigrationDatabaseSnapshot;
use Tests\Support\MigrationFailureConnection;

/** V138 clears every cached count atomically and leaves other tables intact. */
final class V138ClearFolderCountsTest extends TestCase
{
    use AssertsResults;

    private MigrationFailureConnection $db;

    protected function setUp(): void
    {
        $this->db = new MigrationFailureConnection(':memory:');
        self::assertTrue($this->db->exec('CREATE TABLE cache_versions (namespace TEXT PRIMARY KEY, version INTEGER NOT NULL DEFAULT 0)'));
        // The table as v137 left it, which is the shape this step ran against.
        self::assertTrue($this->db->exec("CREATE TABLE cache_folder_counts (cache_key TEXT PRIMARY KEY, total_files INTEGER NOT NULL, total_dirs INTEGER NOT NULL, library_ids TEXT NOT NULL DEFAULT '', path TEXT NOT NULL DEFAULT '', computed_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)"));
        self::assertTrue($this->db->exec("INSERT INTO cache_folder_counts (cache_key, total_files, total_dirs, library_ids, path) VALUES
            ('show', 20, 1, '', '/tv/Show'), ('season', 20, 0, ',1,', '/tv/Show/Season 02'), ('other', 8, 2, ',2,', '/other')"));
        self::assertTrue($this->db->exec("INSERT INTO cache_versions (namespace, version) VALUES ('keep', 7)"));
        self::assertTrue($this->db->exec('PRAGMA user_version = 137'));
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testItClearsAllScopesAndIsSafeToRepeat(): void
    {
        self::assertSame(138, (new V138ClearFolderCounts())->targetVersion());
        self::assertNotSame('', (new V138ClearFolderCounts())->describe());
        self::assertSucceeded($this->apply());
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM cache_folder_counts'));
        self::assertSame(7, $this->db->querySingle('SELECT version FROM cache_versions'));
        $snapshot = MigrationDatabaseSnapshot::read($this->db);

        self::assertSucceeded($this->apply());

        self::assertSame($snapshot, MigrationDatabaseSnapshot::read($this->db));
    }

    public function testAnAbsentCacheNeedsNoDeletion(): void
    {
        self::assertTrue($this->db->exec('DROP TABLE cache_folder_counts'));
        $snapshot = MigrationDatabaseSnapshot::read($this->db);

        self::assertSucceeded($this->apply());

        self::assertSame($snapshot, MigrationDatabaseSnapshot::read($this->db));
    }

    /** @return iterable<string, array{string, string}> */
    public static function failureStatements(): iterable
    {
        yield 'begin' => ['exec', 'BEGIN IMMEDIATE'];
        yield 'prepare deletion' => ['prepare', 'DELETE FROM cache_folder_counts'];
        yield 'commit' => ['exec', 'COMMIT'];
    }

    #[DataProvider('failureStatements')]
    public function testAStatementFailurePreservesEveryRow(string $operation, string $needle): void
    {
        $snapshot = MigrationDatabaseSnapshot::read($this->db);
        $this->db->failNext($operation, $needle);

        $result = $this->apply();

        self::assertTrue($result->isDatabaseFailure());
        self::assertStringContainsString('migration_failure_probe', $result->getMessage());
        self::assertSame($snapshot, MigrationDatabaseSnapshot::read($this->db));
    }

    public function testADeletionFailureRollsBackEarlierDeletes(): void
    {
        self::assertTrue($this->db->exec("CREATE TRIGGER reject_delete BEFORE DELETE ON cache_folder_counts WHEN OLD.cache_key = 'season' BEGIN SELECT RAISE(FAIL, 'deletion refused'); END"));
        $snapshot = MigrationDatabaseSnapshot::read($this->db);

        $result = $this->apply();

        self::assertTrue($result->isDatabaseFailure());
        self::assertStringContainsString('deletion refused', $result->getMessage());
        self::assertSame($snapshot, MigrationDatabaseSnapshot::read($this->db));
    }

    /** @return Result<null> */
    private function apply(): Result
    {
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $logger = self::createStub(LoggerInterface::class);

        return (new V138ClearFolderCounts())->apply($this->db, new SchemaDdlOperations($main, $logger), $logger);
    }
}
