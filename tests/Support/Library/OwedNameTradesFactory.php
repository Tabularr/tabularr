<?php

declare(strict_types=1);

namespace Tests\Support\Library;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Files\FileTransfer;
use App\Core\Files\VolumeIdentity;
use App\Core\Process\ProcessIdentity;
use App\Core\Process\ProcessPresence;
use App\Core\Process\RuntimeProcessContext;
use App\Core\Utils\ResultHandler;
use App\Library\Owed\OwedWorkLedger;
use App\Library\Rename\NameTrades;
use App\Library\Rename\OwedNameTradeRepository;
use App\Library\Rename\OwedRenameRows;
use App\Library\Rename\ShortenedFileNameRepository;
use App\Library\Rename\UnfinishedTradeFiles;
use App\MediaManager\FileRecords\KeptFileRecords;
use App\MediaManager\UnfinishedManagerRenames;
use App\Tasks\Batch\Processors\StoppedMoveLibraryRows;
use App\Tasks\Batch\Processors\StoppedNameTrades;
use App\Tasks\Batch\Processors\StoppedRenameFolders;
use App\Tasks\Batch\Processors\StoppedRunRecord;
use App\Tasks\User\Rename\RecordedTrades;
use PHPUnit\Framework\Assert;
use Tests\Support\FileTransferFactory;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\MediaManager\RecordingFileRecords;
use Tests\Support\RuntimeOwedWorkViews;

/** The trades of names tasks wrote down, kept in the owed work ledger of an in-memory database. */
final class OwedNameTradesFactory
{
    public readonly SqliteConnection $db;
    public readonly OwedNameTradeRepository $repository;

    /** The run a row written here is of. */
    public readonly RuntimeProcessContext $process;

    public function __construct()
    {
        $this->db = new SqliteConnection(':memory:');
        $this->process = new RuntimeProcessContext();
        Assert::assertTrue($this->db->exec("ATTACH DATABASE ':memory:' AS runtime"));
        RuntimeOwedWorkViews::createWithLedger($this->db);
        $database = new class ($this->db) extends MainDatabase {
            /** @noinspection PhpMissingParentConstructorInspection */
            public function __construct(private readonly SqliteConnection $connection) {}

            #[\Override]
            public function getDb(): SqliteConnection
            {
                return $this->connection;
            }
        };
        $this->repository = new OwedNameTradeRepository($database, new SpyLogger(), new SqliteRunnerFactory(), new OwedWorkLedger($database, new SpyLogger(), new SqliteRunnerFactory()), new OwedRenameRows($database, new SpyLogger(), new SqliteRunnerFactory(), $this->process, new VolumeIdentity()));
    }

    /** The service over these trades, which moves files with `$fileTransfer`. */
    public function trades(?FileTransfer $fileTransfer = null, ?SpyLogger $logger = null): NameTrades
    {
        $logger ??= new SpyLogger();

        return new NameTrades($fileTransfer ?? FileTransferFactory::sameDevice(), FileTransferFactory::sidecarFiles(), $this->repository, new ResultHandler($logger), $logger);
    }

    /** The service that writes the moves of these trades down for Undo. */
    public function recorded(?FileTransfer $fileTransfer = null): RecordedTrades
    {
        $fileTransfer ??= FileTransferFactory::sameDevice();

        return new RecordedTrades($this->trades($fileTransfer), $fileTransfer, FileTransferFactory::sidecarFiles(), new ResultHandler(new SpyLogger()));
    }

    /** What a library scan asks about the files of these trades. */
    public function files(): UnfinishedTradeFiles
    {
        return new UnfinishedTradeFiles($this->repository, new ResultHandler(new SpyLogger()));
    }

    /** A service of its own, for a test that does not read what was written down. */
    public static function service(?FileTransfer $fileTransfer = null): NameTrades
    {
        return (new self())->trades($fileTransfer);
    }

    /**
     * The step that finishes the trades of a stopped run, whose library rows `$libraryRows` has follow.
     *
     * @param \Closure(ProcessIdentity): ProcessPresence $presenceOf
     */
    public function stopped(
        StoppedMoveLibraryRows $libraryRows,
        SpyLogger $logger,
        \Closure $presenceOf,
        StoppedRunRecord $runRecord,
        UnfinishedManagerRenames $managerRenames,
        StoppedRenameFolders $folders,
        ShortenedFileNameRepository $shortenedNames,
        ?FileTransfer $fileTransfer = null,
        ?KeptFileRecords $fileRecords = null,
    ): StoppedNameTrades {
        return new StoppedNameTrades($this->repository, $this->trades($fileTransfer, $logger), $libraryRows, $folders, $managerRenames, $runRecord, $shortenedNames, $fileRecords ?? new RecordingFileRecords(), new ResultHandler($logger), $logger, $presenceOf);
    }

    public function count(): int
    {
        return (int) $this->db->querySingle("SELECT COUNT(*) FROM scan_owed_work_items WHERE reason = 'name-trade'");
    }
}
