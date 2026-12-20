<?php

declare(strict_types=1);

namespace Tests\Support\MediaManager;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Files\VolumeIdentity;
use App\Core\Process\RuntimeProcessContext;
use App\Library\Owed\OwedWorkLedger;
use App\Library\Rename\OwedRenameRows;
use App\MediaManager\FileRecords\OwedFileRecordRepository;
use Tests\Support\Library\OwedNameTradesFactory;
use Tests\Support\Logging\SpyLogger;

/**
 * The records of renamed files that tasks wrote down, kept in the owed work ledger of an in-memory database
 * with the trades of names, as the app keeps them.
 */
final class OwedFileRecordsFactory
{
    public readonly SqliteConnection $db;
    public readonly OwedNameTradesFactory $trades;
    public readonly OwedFileRecordRepository $repository;

    /** The run a row written here is of. */
    public readonly RuntimeProcessContext $process;

    public function __construct()
    {
        $this->trades = new OwedNameTradesFactory();
        $this->db = $this->trades->db;
        $this->process = $this->trades->process;
        $database = new class ($this->db) extends MainDatabase {
            /** @noinspection PhpMissingParentConstructorInspection */
            public function __construct(private readonly SqliteConnection $connection) {}

            #[\Override]
            public function getDb(): SqliteConnection
            {
                return $this->connection;
            }
        };
        $runners = new SqliteRunnerFactory();
        $this->repository = new OwedFileRecordRepository($database, new SpyLogger(), $runners, new OwedWorkLedger($database, new SpyLogger(), $runners), new OwedRenameRows($database, new SpyLogger(), $runners, $this->process, new VolumeIdentity()));
    }

    public function count(): int
    {
        return (int) $this->db->querySingle("SELECT COUNT(*) FROM scan_owed_work_items WHERE reason = 'file-record'");
    }
}
