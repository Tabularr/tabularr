<?php

declare(strict_types=1);

namespace Tests\Support\Library;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Files\VolumeIdentity;
use App\Core\Process\RuntimeProcessContext;
use App\Library\Owed\OwedWorkLedger;
use App\Library\Rename\OwedRenameRows;
use App\Library\Rename\OwedSidecarMoveRepository;
use PHPUnit\Framework\Assert;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\RuntimeOwedWorkViews;

/** The sidecars tasks wrote down before they moved a video, kept in the owed work ledger of an in-memory database. */
final class OwedSidecarMovesFactory
{
    public readonly SqliteConnection $db;
    public readonly OwedSidecarMoveRepository $repository;

    /** The run a row written here is of. */
    public readonly RuntimeProcessContext $process;

    /** @param SqliteConnection|null $shared The database of another of these factories, which holds the ledger, or null for one of its own. */
    public function __construct(?SqliteConnection $shared = null)
    {
        $this->db = $shared ?? new SqliteConnection(':memory:');
        $this->process = new RuntimeProcessContext();
        if ($shared === null) {
            Assert::assertTrue($this->db->exec("ATTACH DATABASE ':memory:' AS runtime"));
            RuntimeOwedWorkViews::createWithLedger($this->db);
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
        $this->repository = new OwedSidecarMoveRepository($database, new SpyLogger(), new SqliteRunnerFactory(), new OwedWorkLedger($database, new SpyLogger(), new SqliteRunnerFactory()), new OwedRenameRows($database, new SpyLogger(), new SqliteRunnerFactory(), $this->process, new VolumeIdentity()));
    }

    /** A repository of its own, for a test that does not read what was written down. */
    public static function repository(): OwedSidecarMoveRepository
    {
        return (new self())->repository;
    }

    /** How many videos have sidecar moves written down. */
    public function count(): int
    {
        return (int) $this->db->querySingle('SELECT COUNT(*) FROM owed_sidecar_moves');
    }
}
