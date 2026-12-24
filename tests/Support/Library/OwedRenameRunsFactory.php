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
use App\Library\Rename\OwedRenameRunRepository;
use App\Library\Rename\OwedTitleFolderMoveRepository;
use PHPUnit\Framework\Assert;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\RuntimeOwedWorkViews;

/** The runs of tasks that write an Undo list, kept in the owed work ledger of an in-memory database. */
final class OwedRenameRunsFactory
{
    public readonly SqliteConnection $db;
    public readonly OwedRenameRunRepository $repository;

    /** The moves of title folders in the same ledger. */
    public readonly OwedTitleFolderMoveRepository $titleFolderMoves;

    /** What a person reorders, in the same ledger. */
    public readonly \App\MetadataProvider\EpisodeRename\OwedReorderRepository $reorders;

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
        $this->repository = self::over($database, $this->process);
        $this->reorders = self::reordersOver($database);
        $this->titleFolderMoves = self::titleFolderMovesOver($database, $this->process);
    }

    /** A repository over `$database`, whose rows name the run of `$process` and the volumes `$volumes` reads. */
    public static function over(MainDatabase $database, RuntimeProcessContext $process = new RuntimeProcessContext(), VolumeIdentity $volumes = new VolumeIdentity()): OwedRenameRunRepository
    {
        return new OwedRenameRunRepository($database, new SpyLogger(), new SqliteRunnerFactory(), new OwedWorkLedger($database, new SpyLogger(), new SqliteRunnerFactory()), new OwedRenameRows($database, new SpyLogger(), new SqliteRunnerFactory(), $process, $volumes));
    }

    /** The moves of title folders over `$database`, whose rows name the run of `$process` and the volumes `$volumes` reads. */
    public static function titleFolderMovesOver(MainDatabase $database, RuntimeProcessContext $process = new RuntimeProcessContext(), VolumeIdentity $volumes = new VolumeIdentity()): OwedTitleFolderMoveRepository
    {
        return new OwedTitleFolderMoveRepository($database, new SpyLogger(), new SqliteRunnerFactory(), new OwedWorkLedger($database, new SpyLogger(), new SqliteRunnerFactory()), new OwedRenameRows($database, new SpyLogger(), new SqliteRunnerFactory(), $process, $volumes));
    }

    /** What a person reorders, over `$database`. */
    public static function reordersOver(MainDatabase $database): \App\MetadataProvider\EpisodeRename\OwedReorderRepository
    {
        return new \App\MetadataProvider\EpisodeRename\OwedReorderRepository($database, new SpyLogger(), new SqliteRunnerFactory(), new OwedWorkLedger($database, new SpyLogger(), new SqliteRunnerFactory()));
    }

    /** A repository of its own, for a test that does not read what was written down. */
    public static function repository(): OwedRenameRunRepository
    {
        return (new self())->repository;
    }
}
