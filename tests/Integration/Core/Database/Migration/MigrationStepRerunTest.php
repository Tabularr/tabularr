<?php

declare(strict_types=1);

namespace Tests\Integration\Core\Database\Migration;

use App\Core\Database\MainConnection;
use App\Core\Database\Migration\OwedRefreshRecorder;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteConnectionFactory;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationV81Fixture;

/**
 * Every migration step can run a second time on the database its first run left.
 *
 * {@see SchemaMigrator} stamps the version after a step returns, so a process that ends between
 * the step's last statement and the stamp runs the whole step again at the next start. A step
 * that fails there fails at every start after it, and Tabularr stays at the migration page.
 */
final class MigrationStepRerunTest extends TestCase
{
    public function testEveryStepRunsASecondTimeAndLeavesTheSchemaAsItWas(): void
    {
        $logger = self::createStub(LoggerInterface::class);
        $db = new SqliteConnection(':memory:');
        (new SqliteConnectionFactory())->configure($db, $logger, 0, true);
        MigrationV81Fixture::load($db);
        $main = new class ($db) implements MainConnection {
            public function __construct(private readonly SqliteConnection $db) {}

            public function getDb(): SqliteConnection
            {
                return $this->db;
            }
        };
        $ddl = new SchemaDdlOperations($main, $logger);
        self::assertTrue((new OwedRefreshRecorder($db, $ddl))->ensureTable()->isSuccess());
        $ddl->takeFailures();

        $problems = [];
        foreach (SchemaMigrator::migrationSteps() as $step) {
            $label = 'v' . $step->targetVersion() . ' (' . $step->describe() . ')';
            $first = $step->apply($db, $ddl, $logger);
            $refused = $ddl->takeFailures();
            self::assertTrue($first->isSuccess() && $refused === [], $label . ' failed its first run: ' . $first->getMessage() . ' ' . implode(' ', $refused));
            $schema = self::schemaOf($db);

            $second = $step->apply($db, $ddl, $logger);
            $refused = $ddl->takeFailures();
            if ($second->isFailure() || $refused !== []) {
                $problems[] = $label . ' failed its second run: ' . ($second->isFailure() ? $second->getMessage() : implode(' ', $refused));

                continue;
            }
            if (self::schemaOf($db) !== $schema) {
                $problems[] = $label . ' changed the schema on its second run.';
            }
        }

        self::assertSame([], $problems);
    }

    /** @return list<string> */
    private static function schemaOf(SqliteConnection $db): array
    {
        $rows = $db->query("SELECT type || ' ' || name || ' ' || COALESCE(sql, '') AS line FROM sqlite_master ORDER BY type, name");
        self::assertNotFalse($rows);
        $lines = [];
        while ($row = $rows->fetchArray(SQLITE3_ASSOC)) {
            $lines[] = is_string($row['line'] ?? null) ? $row['line'] : '';
        }
        $rows->finalize();

        return $lines;
    }
}
