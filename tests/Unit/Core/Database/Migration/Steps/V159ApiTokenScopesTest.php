<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V159ApiTokenScopes;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationDatabaseSnapshot;
use Tests\Support\MigrationFailureConnection;

/**
 * V159 merges `tasks:launch`, `tasks:cancel` and `tasks:retry` into `tasks:run`, keeping every
 * other scope in its stored order and each scope once.
 *
 * Applying twice changes nothing, and a failing statement leaves the v158 database as it was.
 */
final class V159ApiTokenScopesTest extends TestCase
{
    private MigrationFailureConnection $db;

    protected function setUp(): void
    {
        $this->db = new MigrationFailureConnection(':memory:');
        $this->db->exec(<<<'SQL'
            CREATE TABLE api_tokens (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                label TEXT NOT NULL,
                token TEXT NOT NULL,
                scopes TEXT NOT NULL DEFAULT '',
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            );
            SQL);
    }

    public function testItTargetsOneHundredFiftyNine(): void
    {
        self::assertSame(159, (new V159ApiTokenScopes())->targetVersion());
    }

    /** @return iterable<string, array{string, string}> */
    public static function storedScopes(): iterable
    {
        yield 'every old task scope' => ['tasks:launch,tasks:read,tasks:cancel,tasks:retry,triggers:fire', 'tasks:run,tasks:read,triggers:fire'];
        yield 'launch alone' => ['tasks:launch', 'tasks:run'];
        yield 'retry before read' => ['tasks:retry,tasks:read', 'tasks:run,tasks:read'];
        yield 'read alone stays' => ['tasks:read', 'tasks:read'];
        yield 'triggers alone stays' => ['triggers:fire', 'triggers:fire'];
        yield 'internal scope stays' => ['system:memory', 'system:memory'];
        yield 'spaces and blanks drop' => [' tasks:cancel , ,tasks:read', 'tasks:run,tasks:read'];
        yield 'already merged stays' => ['tasks:run,tasks:read', 'tasks:run,tasks:read'];
    }

    #[DataProvider('storedScopes')]
    public function testTheTaskScopesMergeIntoRun(string $stored, string $expected): void
    {
        $this->insert($stored);

        $this->apply();
        $this->apply();

        self::assertSame([$expected], $this->scopes());
    }

    public function testAnUnchangedTokenKeepsItsUpdatedAt(): void
    {
        $this->insert('tasks:read');
        $this->db->exec("UPDATE api_tokens SET updated_at = '2026-01-01 00:00:00'");

        $this->apply();

        self::assertSame('2026-01-01 00:00:00', Cast::toString($this->db->querySingle('SELECT updated_at FROM api_tokens')));
    }

    public function testFailurePreservesThePreviousDatabase(): void
    {
        $this->insert('tasks:launch,tasks:read');
        $this->db->failNext('prepare', 'UPDATE api_tokens');
        $before = MigrationDatabaseSnapshot::read($this->db);

        $result = $this->run159();

        self::assertTrue($result->isFailure(), $result->getMessage());
        self::assertSame($before, MigrationDatabaseSnapshot::read($this->db));
    }

    private function insert(string $scopes): void
    {
        $statement = $this->db->prepare("INSERT INTO api_tokens (label, token, scopes) VALUES ('Fixture', 'tbr_fixture', :scopes)");
        self::assertNotFalse($statement);
        $statement->bindValue(':scopes', $scopes, SQLITE3_TEXT);
        $statement->execute();
        $statement->close();
    }

    private function apply(): void
    {
        $result = $this->run159();
        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /** @return Result<null> */
    private function run159(): Result
    {
        $logger = self::createStub(LoggerInterface::class);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);

        return (new V159ApiTokenScopes())->apply($this->db, new SchemaDdlOperations($main, $logger), $logger);
    }

    /** @return list<string> */
    private function scopes(): array
    {
        $result = $this->db->query('SELECT scopes FROM api_tokens ORDER BY id');
        self::assertNotFalse($result);
        $scopes = [];
        while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            $scopes[] = Cast::toString($row[0]);
        }

        return $scopes;
    }
}
