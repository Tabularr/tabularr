<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V152EncoderQueueScope;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationDatabaseSnapshot;
use Tests\Support\MigrationFailureConnection;

/**
 * V152 turns the Tdarr toggle into the encoder queue choice, on to `queued` and off to `off`.
 *
 * An existing choice row wins, applying twice changes nothing, and a failing statement leaves
 * the v151 database as it was.
 */
final class V152EncoderQueueScopeTest extends TestCase
{
    private MigrationFailureConnection $db;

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
            INSERT INTO app_settings (setting_key, setting_value) VALUES ('tasks.file_use.mtime_enabled', '1');
            SQL);
    }

    public function testItTargetsOneHundredFiftyTwo(): void
    {
        self::assertSame(152, (new V152EncoderQueueScope())->targetVersion());
    }

    /** @return iterable<string, array{string, string}> */
    public static function storedToggles(): iterable
    {
        yield 'on' => ['1', 'queued'];
        yield 'true' => [' TRUE ', 'queued'];
        yield 'off' => ['0', 'off'];
        yield 'empty' => ['', 'off'];
    }

    #[DataProvider('storedToggles')]
    public function testTheToggleBecomesTheChoice(string $stored, string $expected): void
    {
        $this->insert('tasks.file_use.tdarr_enabled', $stored);

        $this->apply();
        $this->apply();

        self::assertSame(
            [['tasks.file_use.mtime_enabled', '1'], ['tasks.file_use.processing_scope', $expected]],
            $this->rows(),
        );
    }

    public function testAnExistingChoiceWinsAndTheToggleGoes(): void
    {
        $this->insert('tasks.file_use.processing_scope', 'in_progress');
        $this->insert('tasks.file_use.tdarr_enabled', '0');

        $this->apply();

        self::assertSame(
            [['tasks.file_use.mtime_enabled', '1'], ['tasks.file_use.processing_scope', 'in_progress']],
            $this->rows(),
        );
    }

    public function testNoToggleRowChangesNothing(): void
    {
        $this->apply();

        self::assertSame([['tasks.file_use.mtime_enabled', '1']], $this->rows());
    }

    public function testFailurePreservesThePreviousDatabase(): void
    {
        $this->insert('tasks.file_use.tdarr_enabled', '1');
        $this->db->failNext('prepare', 'DELETE FROM app_settings');
        $before = MigrationDatabaseSnapshot::read($this->db);

        $result = $this->run152();

        self::assertTrue($result->isFailure(), $result->getMessage());
        self::assertSame($before, MigrationDatabaseSnapshot::read($this->db));
    }

    private function insert(string $key, string $value): void
    {
        $statement = $this->db->prepare('INSERT INTO app_settings (setting_key, setting_value) VALUES (:key, :value)');
        self::assertNotFalse($statement);
        $statement->bindValue(':key', $key, SQLITE3_TEXT);
        $statement->bindValue(':value', $value, SQLITE3_TEXT);
        $statement->execute();
        $statement->close();
    }

    private function apply(): void
    {
        $result = $this->run152();
        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /** @return Result<null> */
    private function run152(): Result
    {
        $logger = self::createStub(LoggerInterface::class);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);

        return (new V152EncoderQueueScope())->apply($this->db, new SchemaDdlOperations($main, $logger), $logger);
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
