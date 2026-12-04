<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V129Notices;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationDatabaseSnapshot;
use Tests\Support\MigrationFailureConnection;

/**
 * V129 moves every `health_dismissals` row into `notices` under the health prefix and drops
 * the old table.
 *
 * Each row keeps its fingerprint and stamp, applying the step twice changes nothing, and a
 * failing statement leaves the v128 database as it was.
 */
final class V129NoticesTest extends TestCase
{
    private MigrationFailureConnection $db;

    protected function setUp(): void
    {
        $this->db = new MigrationFailureConnection(':memory:');
        $this->db->exec('CREATE TABLE health_dismissals (
            issue_key    TEXT NOT NULL PRIMARY KEY,
            fingerprint  TEXT NOT NULL,
            dismissed_at TEXT NOT NULL
        )');
    }

    public function testItTargetsOneHundredTwentyNine(): void
    {
        self::assertSame(129, (new V129Notices())->targetVersion());
    }

    public function testEveryDismissalArrivesPrefixedWithItsFingerprintAndStamp(): void
    {
        $this->db->exec(<<<'SQL'
            INSERT INTO health_dismissals (issue_key, fingerprint, dismissed_at) VALUES
                ('task.failures', '4211', '2026-10-01 08:15:00'),
                ('task.internet_failures', '17', '2026-10-02 09:00:00'),
                ('security.authentication_off', '2026-10-03 10:30:00', '2026-10-03 10:30:00'),
                ('trash.size', '', '2026-10-04 11:45:00');
            SQL);

        $this->apply();
        $this->apply();

        self::assertSame(
            [
                ['health.security.authentication_off', '2026-10-03 10:30:00', null, null, '2026-10-03 10:30:00'],
                ['health.task.failures', '4211', null, null, '2026-10-01 08:15:00'],
                ['health.task.internet_failures', '17', null, null, '2026-10-02 09:00:00'],
                ['health.trash.size', '', null, null, '2026-10-04 11:45:00'],
            ],
            $this->rows('SELECT notice_key, fingerprint, payload_json, raised_at, dismissed_at FROM notices ORDER BY notice_key'),
        );
        self::assertSame(0, $this->db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE name = 'health_dismissals'"));
    }

    public function testAnEmptyLedgerLeavesAnEmptyNoticesTable(): void
    {
        $this->apply();

        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM notices'));
        self::assertSame(0, $this->db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE name = 'health_dismissals'"));
    }

    /** A notices table already there, as a fresh build or a retried step leaves it, keeps its rows. */
    public function testAnExistingNoticesTableKeepsItsRows(): void
    {
        $this->db->exec("CREATE TABLE notices (notice_key TEXT NOT NULL PRIMARY KEY, fingerprint TEXT NOT NULL DEFAULT '', payload_json TEXT, raised_at TEXT, dismissed_at TEXT)");
        $this->db->exec("INSERT INTO notices (notice_key, raised_at) VALUES ('refresh.tvmaze_ids', '2026-10-05 12:00:00')");
        $this->db->exec("INSERT INTO health_dismissals VALUES ('task.failures', '9', '2026-10-06 13:00:00')");

        $this->apply();

        self::assertSame(
            [
                ['health.task.failures', '9', null, '2026-10-06 13:00:00'],
                ['refresh.tvmaze_ids', '', '2026-10-05 12:00:00', null],
            ],
            $this->rows('SELECT notice_key, fingerprint, raised_at, dismissed_at FROM notices ORDER BY notice_key'),
        );
    }

    /** Failed statements leave the old table and its rows as they were. */
    #[DataProvider('failureStatements')]
    public function testFailurePreservesThePreviousDatabase(string $operation, string $statement): void
    {
        $this->db->exec("INSERT INTO health_dismissals VALUES ('task.failures', '42', '2026-10-01 08:15:00')");
        $this->db->failNext($operation, $statement);
        $before = MigrationDatabaseSnapshot::read($this->db);

        $result = $this->run129();

        self::assertTrue($result->isFailure(), $result->getMessage());
        self::assertStringContainsString('migration_failure_probe', $result->getMessage());
        self::assertSame($before, MigrationDatabaseSnapshot::read($this->db));
    }

    /** @return iterable<string, array{string, string}> */
    public static function failureStatements(): iterable
    {
        yield 'begin' => ['exec', 'BEGIN IMMEDIATE'];
        yield 'create' => ['exec', 'CREATE TABLE IF NOT EXISTS notices'];
        yield 'copy' => ['prepare', 'INSERT OR IGNORE INTO notices'];
        yield 'drop' => ['exec', 'DROP TABLE health_dismissals'];
        yield 'commit' => ['exec', 'COMMIT'];
    }

    private function apply(): void
    {
        $result = $this->run129();

        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /** @return Result<null> */
    private function run129(): Result
    {
        $logger = self::createStub(LoggerInterface::class);
        $library = self::createStub(MainDatabase::class);
        $library->method('getDb')->willReturn($this->db);

        return (new V129Notices())->apply($this->db, new SchemaDdlOperations($library, $logger), $logger);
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
