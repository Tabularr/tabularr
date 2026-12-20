<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V139LibraryFileGenerations;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\MigrationDatabaseSnapshot;
use Tests\Support\MigrationFailureConnection;

/** V139 adds the generation triggers and drops the unstamped counts in one transaction. */
final class V139LibraryFileGenerationsTest extends TestCase
{
    use AssertsResults;

    private const array TRIGGERS = [
        'media_files_generation_updated', 'media_files_generation_deleted',
        'media_entry_items_generation_inserted', 'media_entry_items_generation_updated',
        'media_entry_items_generation_deleted', 'media_items_generation_deleted',
    ];

    private MigrationFailureConnection $db;

    protected function setUp(): void
    {
        $this->db = new MigrationFailureConnection(':memory:');
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $logger = self::createStub(LoggerInterface::class);
        (new CurrentSchema($main, new SchemaDdlOperations($main, $logger)))->create();
        // The database as v138 left it: no generations, and counts with no stamp. V368 adds the trigger
        // of a line that changes its title.
        self::assertTrue($this->db->exec('DROP TRIGGER media_items_generation_title'));
        foreach (self::TRIGGERS as $trigger) {
            self::assertTrue($this->db->exec('DROP TRIGGER ' . $trigger));
        }
        self::assertTrue($this->db->exec('DROP TABLE library_file_generations'));
        self::assertTrue($this->db->exec("CREATE TABLE cache_folder_counts (cache_key TEXT PRIMARY KEY, total_files INTEGER NOT NULL, total_dirs INTEGER NOT NULL, library_ids TEXT NOT NULL DEFAULT '', path TEXT NOT NULL DEFAULT '', computed_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)"));
        self::assertTrue($this->db->exec("INSERT INTO cache_folder_counts (cache_key, total_files, total_dirs, path) VALUES ('show', 20, 1, '/tv/Show')"));
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testItCreatesTheTriggersDropsTheCountsAndIsSafeToRepeat(): void
    {
        self::assertSame(139, (new V139LibraryFileGenerations())->targetVersion());
        self::assertNotSame('', (new V139LibraryFileGenerations())->describe());

        self::assertSucceeded($this->apply());

        self::assertSame(self::TRIGGERS, $this->triggers());
        self::assertSame(0, $this->db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE name = 'cache_folder_counts'"));
        self::assertTrue($this->db->exec("INSERT INTO media_files (file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES ('/x/a.mkv', 'a.mkv', 'mkv', 1, 1, 'now')"));
        self::assertTrue($this->db->exec('DELETE FROM media_files'));
        self::assertSame(1, $this->db->querySingle('SELECT generation FROM library_file_generations WHERE library_id = 0'));
        $snapshot = MigrationDatabaseSnapshot::read($this->db);

        self::assertSucceeded($this->apply());

        self::assertSame($snapshot, MigrationDatabaseSnapshot::read($this->db));
    }

    /** @return iterable<string, array{string, string}> */
    public static function failureStatements(): iterable
    {
        yield 'begin' => ['exec', 'BEGIN IMMEDIATE'];
        yield 'generations table' => ['exec', 'CREATE TABLE IF NOT EXISTS library_file_generations'];
        yield 'last trigger' => ['exec', 'media_items_generation_deleted'];
        yield 'drop' => ['exec', 'DROP TABLE IF EXISTS cache_folder_counts'];
        yield 'commit' => ['exec', 'COMMIT'];
    }

    #[DataProvider('failureStatements')]
    public function testAStatementFailureChangesNothing(string $operation, string $needle): void
    {
        $snapshot = MigrationDatabaseSnapshot::read($this->db);
        $this->db->failNext($operation, $needle);

        $result = $this->apply();

        self::assertTrue($result->isDatabaseFailure());
        self::assertStringContainsString('migration_failure_probe', $result->getMessage());
        self::assertSame($snapshot, MigrationDatabaseSnapshot::read($this->db));
        self::assertSame([], $this->triggers());
    }

    /** @return list<string> */
    private function triggers(): array
    {
        $names = [];
        $result = $this->db->query("SELECT name FROM sqlite_master WHERE type = 'trigger' AND name LIKE '%_generation_%' ORDER BY rowid");
        self::assertNotFalse($result);
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $names[] = RowCast::string($row['name'] ?? null);
        }
        $result->finalize();

        return $names;
    }

    /** @return Result<null> */
    private function apply(): Result
    {
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $logger = self::createStub(LoggerInterface::class);

        return (new V139LibraryFileGenerations())->apply($this->db, new SchemaDdlOperations($main, $logger), $logger);
    }
}
