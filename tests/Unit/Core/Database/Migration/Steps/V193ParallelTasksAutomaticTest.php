<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V193ParallelTasksAutomatic;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationDatabaseSnapshot;
use Tests\Support\MigrationFailureConnection;

/**
 * V193 deletes the `tasks.max_parallel_workers` row, because config.json owns the key now,
 * and names a value somebody chose in a warning.
 *
 * Applying twice changes nothing, and a failing statement leaves the v192 database as it was.
 */
final class V193ParallelTasksAutomaticTest extends TestCase
{
    private MigrationFailureConnection $db;

    /** @var list<string> */
    private array $warnings = [];

    protected function setUp(): void
    {
        $this->db = new MigrationFailureConnection(':memory:');
        $this->db->exec(<<<'SQL'
            CREATE TABLE app_settings (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                setting_key TEXT NOT NULL,
                setting_value TEXT NOT NULL,
                deleted_at TEXT,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            );
            CREATE UNIQUE INDEX idx_app_settings_key ON app_settings(setting_key);
            INSERT INTO app_settings (setting_key, setting_value) VALUES ('tasks.file_lock_timeout_seconds', '900');
            SQL);
        $this->warnings = [];
    }

    public function testItTargetsOneHundredNinetyThree(): void
    {
        self::assertSame(193, (new V193ParallelTasksAutomatic())->targetVersion());
    }

    /** The old fixed value chose nothing, so the row goes without a word. */
    public function testTheOldFixedValueIsDeletedQuietly(): void
    {
        $this->insert('4');

        $this->apply();
        $this->apply();

        self::assertSame([['tasks.file_lock_timeout_seconds', '900']], $this->rows());
        self::assertSame([], $this->warnings);
    }

    /** Another value was somebody's choice, so the warning names it once. */
    public function testAChosenValueIsDeletedAndNamed(): void
    {
        $this->insert('8');

        $this->apply();
        $this->apply();

        self::assertSame([['tasks.file_lock_timeout_seconds', '900']], $this->rows());
        self::assertSame(
            ['Max Parallel Workers was set to 8 and is now Automatic. Set it again on the Tasks settings page to keep 8.'],
            $this->warnings,
        );
    }

    /** A soft-deleted row chose nothing either, and it goes too. */
    public function testASoftDeletedRowIsDeletedQuietly(): void
    {
        $this->insert('12');
        $this->db->exec("UPDATE app_settings SET deleted_at = CURRENT_TIMESTAMP WHERE setting_key = 'tasks.max_parallel_workers'");

        $this->apply();

        self::assertSame([['tasks.file_lock_timeout_seconds', '900']], $this->rows());
        self::assertSame([], $this->warnings);
    }

    public function testNoRowChangesNothing(): void
    {
        $this->apply();

        self::assertSame([['tasks.file_lock_timeout_seconds', '900']], $this->rows());
    }

    public function testFailurePreservesThePreviousDatabase(): void
    {
        $this->insert('8');
        $this->db->failNext('prepare', 'DELETE FROM app_settings');
        $before = MigrationDatabaseSnapshot::read($this->db);

        $result = $this->run193();

        self::assertTrue($result->isFailure(), $result->getMessage());
        self::assertSame($before, MigrationDatabaseSnapshot::read($this->db));
        self::assertSame([], $this->warnings);
    }

    private function insert(string $value): void
    {
        $statement = $this->db->prepare('INSERT INTO app_settings (setting_key, setting_value) VALUES (:key, :value)');
        self::assertNotFalse($statement);
        $statement->bindValue(':key', V193ParallelTasksAutomatic::KEY, SQLITE3_TEXT);
        $statement->bindValue(':value', $value, SQLITE3_TEXT);
        $statement->execute();
        $statement->close();
    }

    private function apply(): void
    {
        $result = $this->run193();
        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /** @return Result<null> */
    private function run193(): Result
    {
        $logger = self::createStub(LoggerInterface::class);
        $logger->method('warning')->willReturnCallback(function (string|array $message): void {
            $this->warnings[] = is_string($message) ? $message : implode(' ', array_map(Cast::toString(...), $message));
        });
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);

        return (new V193ParallelTasksAutomatic())->apply($this->db, new SchemaDdlOperations($main, $logger), $logger);
    }

    /** @return list<array{string, string}> */
    private function rows(): array
    {
        $result = $this->db->query('SELECT setting_key, setting_value FROM app_settings ORDER BY setting_key');
        self::assertNotFalse($result);
        $rows = [];
        while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            $rows[] = [Cast::toString($row[0]), Cast::toString($row[1])];
        }

        return $rows;
    }
}
