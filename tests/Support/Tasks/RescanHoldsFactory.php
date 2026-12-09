<?php

declare(strict_types=1);

namespace Tests\Support\Tasks;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Tasks\System\MediaManagerRescanHoldRepository;
use App\Tasks\System\RescanAsks;
use PHPUnit\Framework\Assert;
use Tests\Support\Logging\SpyLogger;

/** Builds the rescan holds over an in-memory database, with the columns of `jobs` they read. */
final class RescanHoldsFactory
{
    public readonly SqliteConnection $db;
    public readonly MediaManagerRescanHoldRepository $repository;

    public function __construct()
    {
        $this->db = new SqliteConnection(':memory:');
        $this->exec("ATTACH DATABASE ':memory:' AS runtime");
        $this->exec('CREATE TABLE jobs (id INTEGER PRIMARY KEY AUTOINCREMENT, status TEXT NOT NULL, cancel_requested_at TEXT, created_at TEXT NOT NULL, not_before TEXT)');
        foreach (RuntimeSchema::mediaManagerRescanHoldStatements() as $statement) {
            $this->exec($statement);
        }
        $database = new class ($this->db) extends MainDatabase {
            /** @noinspection PhpMissingParentConstructorInspection */
            public function __construct(private readonly SqliteConnection $connection) {}

            #[\Override]
            public function getDb(): SqliteConnection
            {
                return $this->connection;
            }
        };
        $this->repository = new MediaManagerRescanHoldRepository($database, new SpyLogger(), new SqliteRunnerFactory());
    }

    /**
     * Adds a run, or gives one another status. `$notBefore` is the canonical time a queued run
     * starts, or null for a run that holds no set time.
     */
    public function job(int $id, string $status, bool $canceledByAPerson = false, string $createdAt = '2026-01-01 00:00:00', ?string $notBefore = null): void
    {
        $this->exec(sprintf(
            "INSERT OR REPLACE INTO jobs (id, status, cancel_requested_at, created_at, not_before) VALUES (%d, '%s', %s, '%s', %s)",
            $id,
            $status,
            $canceledByAPerson ? "'2026-11-23 10:00:00'" : 'NULL',
            $createdAt,
            $notBefore === null ? 'NULL' : "'" . $notBefore . "'",
        ));
    }

    /** Records that the run `$jobId` holds the title, and returns when it was first held. */
    public function hold(string $titlePath, int $now, int $jobId = 0, RescanAsks $asks = RescanAsks::MediaManagers): int
    {
        $held = $this->repository->hold($titlePath, $asks, $jobId, $now);
        Assert::assertTrue($held->isSuccess(), $held->getMessage());

        return $held->getValue();
    }

    /** @return array<string, int> The held titles, each with the newest run that holds it or is queued to look again. */
    public function jobs(): array
    {
        $rows = $this->db->query('SELECT h.title_path, MAX(r.job_id) AS job_id
            FROM runtime.mediamanager_rescan_holds h LEFT JOIN runtime.mediamanager_rescan_hold_runs r ON r.title_path = h.title_path AND r.asks = h.asks AND r.answer <> 2
            WHERE h.held_since IS NOT NULL GROUP BY h.title_path ORDER BY h.title_path');
        Assert::assertNotFalse($rows);
        $jobs = [];
        while (($row = $rows->fetchArray(SQLITE3_ASSOC)) !== false) {
            Assert::assertIsString($row['title_path']);
            Assert::assertIsInt($row['job_id']);
            $jobs[$row['title_path']] = $row['job_id'];
        }

        return $jobs;
    }

    private function exec(string $sql): void
    {
        Assert::assertTrue($this->db->exec($sql));
    }
}
