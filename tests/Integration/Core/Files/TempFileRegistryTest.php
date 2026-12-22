<?php

declare(strict_types=1);

namespace Tests\Integration\Core\Files;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteConnectionFactory;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Files\DeviceIdentity;
use App\Core\Files\FileTransfer;
use App\Core\Files\HeldOutputTemps;
use App\Core\Files\TempFileRegistry;
use App\Core\Files\TransferOptions;
use App\Core\Files\WritePolicy;
use App\Core\Files\WriteVerdict;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Models\ResultSubtype;
use App\Core\Process\RuntimeProcessContext;
use App\Core\Utils\DbClock;
use App\Core\Utils\DirectoryTools;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\Tasks\Housekeeping\TempDirectorySweeper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Files\FixedWritePolicy;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Pins the ledger and its cleanup callers against disposable files and SQLite. */
final class TempFileRegistryTest extends TestCase
{
    use AssertsResults;
    use CreatesTemporaryDirectories;

    private string $root;
    private SqliteConnection $db;
    private TempFileRegistry $registry;
    private RuntimeProcessContext $context;
    private LoggerInterface $logger;

    protected function setUp(): void
    {
        $this->root = $this->createTemporaryDirectory('temp-registry');
        $this->logger = self::createStub(LoggerInterface::class);
        $this->db = (new SqliteConnectionFactory())->open($this->root . '/main.db', $this->logger);
        self::assertSucceeded((new RuntimeDatabase($this->logger, $this->root))->ensureAttached($this->db));
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $this->context = new RuntimeProcessContext();
        $this->context->setProcessToken('worker-one');
        $this->registry = new TempFileRegistry($main, new SqliteRunnerFactory(), $this->context, $this->logger);
    }

    protected function tearDown(): void
    {
        $this->db->close();
        parent::tearDown();
    }

    /** Registration records ownership before a processor creates its output. */
    public function testRegistrationStoresTheSourceAndCurrentOwner(): void
    {
        $path = $this->root . '/not-produced.mkv';
        $source = $this->root . "/source's.mkv";
        $before = DbClock::now();
        $result = $this->registry->remember($path, $source);
        /** @var array{path: string, source_path: string, process_token: string, pid: int, created_at: string} $row */
        $row = $this->db->querySingle('SELECT * FROM runtime.temp_files', true);

        self::assertSame(
            [true, $path, $source, 'worker-one', getmypid(), true],
            [$result->isSuccess(), $row['path'], $row['source_path'], $row['process_token'], $row['pid'],
                $row['created_at'] >= $before && $row['created_at'] <= DbClock::now()],
        );
    }

    /** Reusing a path refreshes its ownership and age without creating a second row. */
    public function testRegistrationRefreshesAnExistingPath(): void
    {
        $path = $this->root . '/output.mkv';
        $this->seed($path, '2000-01-01 00:00:00', 0);
        $this->context->setProcessToken('worker-two');
        $source = $this->root . '/new-source.mkv';
        $before = DbClock::now();
        $result = $this->registry->remember($path, $source);
        /** @var array{path: string, source_path: string, process_token: string, pid: int, created_at: string} $row */
        $row = $this->db->querySingle('SELECT * FROM runtime.temp_files', true);

        self::assertSame(
            [true, 1, $source, 'worker-two', getmypid(), true],
            [$result->isSuccess(), $this->db->querySingle('SELECT COUNT(*) FROM runtime.temp_files'),
                $row['source_path'], $row['process_token'], $row['pid'],
                $row['created_at'] >= $before && $row['created_at'] <= DbClock::now()],
        );
    }

    /** Forgetting removes one record and never deletes the registered or foreign file. */
    public function testForgettingIsIdempotentAndLeavesFilesAndOtherRecordsAlone(): void
    {
        $path = $this->root . '/registered.mkv';
        $other = $this->root . '/other.mkv';
        $foreign = $this->root . '/foreign.mkv';
        file_put_contents($path, 'registered');
        file_put_contents($foreign, 'foreign');
        $this->seed($path, '2000-01-01 00:00:00', 0);
        $this->seed($other, '2000-01-01 00:00:00', 0);
        $results = [];
        foreach ([$path, $path, $foreign] as $entry) {
            $results[] = $this->registry->forget($entry)->isSuccess();
        }

        self::assertSame(
            [[true, true, true], [$other => 0], 'registered', 'foreign', false, true],
            [$results, self::assertSucceeded($this->registry->abandonedBefore('2100-01-01 00:00:00')),
                file_get_contents($path), file_get_contents($foreign),
                self::assertSucceeded($this->registry->isRecorded($path)),
                self::assertSucceeded($this->registry->isRecorded($other))],
        );
    }

    /** A folder is awaited while a process that is alive holds a name in it, and not for a dead one's or another folder's. */
    public function testAFolderIsAwaitedWhileALivingProcessHoldsANameInIt(): void
    {
        $folder = $this->root . '/Season 01/.tmp';
        $this->seed($folder . '/dead.mkv', '2000-01-01 00:00:00', 0);
        self::assertSucceeded($this->registry->remember($this->root . '/Season 02/.tmp/other.mkv', $this->root . '/other.mkv'));
        self::assertFalse(self::assertSucceeded($this->registry->isAwaitedIn($folder)));

        self::assertSucceeded($this->registry->remember($folder . DIRECTORY_SEPARATOR . 'part.mkv', $this->root . '/source.mkv'));
        self::assertTrue(self::assertSucceeded($this->registry->isAwaitedIn($folder)));

        self::assertSucceeded($this->registry->forget($folder . DIRECTORY_SEPARATOR . 'part.mkv'));
        self::assertFalse(self::assertSucceeded($this->registry->isAwaitedIn($folder)));
    }

    /** The cutoff excludes its boundary and orders older paths by their recorded age. */
    public function testAbandonedEntriesUseAStrictCutoffAndSkipEmptyPaths(): void
    {
        $first = $this->root . '/first.mkv';
        $second = $this->root . '/second.mkv';
        $this->seed($second, '2000-01-02 00:00:00', 23);
        $this->seed($first, '2000-01-01 00:00:00', 17);
        $this->seed('', '2000-01-01 12:00:00', 99);
        $this->seed($this->root . '/boundary.mkv', '2000-01-03 00:00:00', 31);
        $this->seed($this->root . '/later.mkv', '2000-01-04 00:00:00', 41);

        self::assertSame(
            [$first => 17, $second => 23],
            self::assertSucceeded($this->registry->abandonedBefore('2000-01-03 00:00:00')),
        );
    }

    /** One source's issued paths come back oldest first with their owners, and no other source's. */
    public function testIssuedPathsAreListedForTheirSourceOnly(): void
    {
        $first = $this->root . '/.tmp/Movie.0badc0de.mkv';
        $second = $this->root . '/.tmp/Movie.1badc0de.mkv';
        $this->seed($second, '2000-01-02 00:00:00', 23);
        $this->seed($first, '2000-01-01 00:00:00', 17);
        self::assertTrue($this->registry->remember($this->root . '/.tmp/Other.2badc0de.mkv', $this->root . '/Other.mkv')->isSuccess());

        self::assertSame(
            [$first => 17, $second => 23],
            self::assertSucceeded($this->registry->issuedFor($this->root . '/old-source.mkv')),
        );
        self::assertSame([], self::assertSucceeded($this->registry->issuedFor($this->root . '/never-issued.mkv')));
    }

    /** Missing files add no bytes and unregistered files never enter the total. */
    public function testTheFileAPathWasRecordedForIsReadBack(): void
    {
        $aside = $this->root . '/a.mkv.1a2b3c4d.move-finishing';
        self::assertTrue($this->registry->remember($aside, $this->root . '/elsewhere/a.mkv')->isSuccess());

        self::assertSame($this->root . '/elsewhere/a.mkv', $this->registry->sourceOf($aside)->getValue());
        self::assertSame('', $this->registry->sourceOf($this->root . '/never-recorded')->getValue());
    }

    public function testOutstandingBytesSumOnlyRecordedFilesThatExist(): void
    {
        foreach (['one' => '12345', 'two' => '1234567', 'foreign' => '123456789'] as $name => $contents) {
            file_put_contents($this->root . '/' . $name, $contents);
        }
        foreach (['one', 'two', 'missing'] as $name) {
            $this->seed($this->root . '/' . $name, '2000-01-01 00:00:00', 0);
        }

        self::assertSame(12, self::assertSucceeded($this->registry->outstandingBytes()));
    }

    /** Database failures remain typed results rather than successful bookkeeping. */
    #[DataProvider('failureCases')]
    public function testDatabaseFailuresAreReported(string $method, bool $writeFailure, string $message): void
    {
        $path = $this->root . '/output.mkv';
        $this->seed($path, '2000-01-01 00:00:00', 0);
        if ($writeFailure) {
            $operation = $method === 'remember' ? 'INSERT' : 'DELETE';
            $this->db->exec('CREATE TRIGGER runtime.refuse_write BEFORE ' . $operation
                . " ON temp_files BEGIN SELECT RAISE(ABORT, 'refused'); END");
        } else {
            $this->db->exec('DROP TABLE runtime.temp_files');
        }
        $result = match ($method) {
            'remember' => $this->registry->remember($path, $this->root . '/source.mkv'),
            'forget' => $this->registry->forget($path),
            'abandonedBefore' => $this->registry->abandonedBefore('2100-01-01 00:00:00'),
            'issuedFor' => $this->registry->issuedFor($this->root . '/old-source.mkv'),
            'isRecorded' => $this->registry->isRecorded($path),
            default => $this->registry->outstandingBytes(),
        };

        self::assertSame(
            [true, ResultSubtype::DatabaseFailure, 'TempFileRegistry', true],
            [$result->isFailure(), $result->getSubtype(), $result->getCategory(),
                str_contains($result->getMessage(), $message)],
        );
    }

    /** @return array<string, array{string, bool, string}> */
    public static function failureCases(): array
    {
        return [
            'remember prepare' => ['remember', false, 'Failed to prepare the temp-file registry write.'],
            'remember write' => ['remember', true, 'Failed to record a temp file.'],
            'forget prepare' => ['forget', false, 'Failed to prepare the temp-file registry delete.'],
            'forget write' => ['forget', true, 'Failed to clear a temp file record.'],
            'abandoned read' => ['abandonedBefore', false, 'no such table'],
            'issued read' => ['issuedFor', false, 'no such table'],
            'recorded read' => ['isRecorded', false, 'no such table'],
            'bytes read' => ['outstandingBytes', false, 'no such table'],
        ];
    }

    /** The streamed transfer registers its staging path before writing and clears it afterward. */
    #[DataProvider('transferOutcomes')]
    public function testTransferCleanupOnSuccessAndFailure(bool $fail): void
    {
        $source = $this->root . '/source.mkv';
        $destination = $this->root . '/destination.mkv';
        file_put_contents($source, 'complete source');
        $device = self::createStub(DeviceIdentity::class);
        $device->method('sameDevice')->willReturn(false);
        $recordedWhileWriting = [];
        $transfer = new FileTransfer(
            $device,
            self::createStub(MonotonicClock::class),
            $this->logger,
            self::createStub(Config::class),
            $this->registry,
            FixedWritePolicy::readAndWrite(),
            \Tests\Support\FileTransferFactory::inheritedPermissions(),
            new \App\Core\Utils\DirectoryMaker(),
            function ($handle, string $chunk) use ($fail, &$recordedWhileWriting): int|false {
                /** @var int $count */
                $count = $this->db->querySingle('SELECT COUNT(*) FROM runtime.temp_files');
                $recordedWhileWriting[] = $count;
                return $fail ? false : fwrite($handle, $chunk);
            },
            static function (int $seconds): void {},
        );
        $result = $transfer->move($source, $destination, TransferOptions::labeled('install'));

        self::assertSame(
            [!$fail, [1], 0, [], $fail ? 'complete source' : false, $fail ? false : 'complete source'],
            [$result->isSuccess(), array_values(array_unique($recordedWhileWriting)),
                $this->db->querySingle('SELECT COUNT(*) FROM runtime.temp_files'),
                glob($this->root . '/.tmp/*'), is_file($source) ? file_get_contents($source) : false,
                is_file($destination) ? file_get_contents($destination) : false],
        );
    }

    /** @return array<string, array{bool}> */
    public static function transferOutcomes(): array
    {
        return ['success' => [false], 'failure' => [true]];
    }

    /** Sweeping clears missing entries and preserves an unregistered neighbor. */
    public function testSweepingClearsRegisteredFilesAndAlreadyMissingEntries(): void
    {
        $directory = $this->root . '/library/.tmp';
        mkdir($directory, 0777, true);
        $registered = $directory . '/registered.mkv';
        $missing = $directory . '/missing.mkv';
        $foreign = $directory . '/foreign.mkv';
        file_put_contents($registered, 'abandoned');
        file_put_contents($foreign, 'foreign');
        foreach ([$registered, $missing] as $path) {
            $this->seed($path, '2000-01-01 00:00:00', 0);
        }
        $config = self::createStub(Config::class);
        $config->method('getTempDir')->willReturn($this->root);
        $held = self::createStub(HeldOutputTemps::class);
        $held->method('heldPathKeys')->willReturn(Result::successWithArray([]));
        $policy = self::createStub(WritePolicy::class);
        $policy->method('verdictFor')->willReturn(WriteVerdict::allowed());
        $sweeper = new TempDirectorySweeper(
            $config,
            new DirectoryTools($this->logger),
            new \App\Core\Files\EndedOutputTemps($this->registry, $held, $policy, \Tests\Support\FileTransferFactory::crossDevice(), new ResultHandler($this->logger), $this->logger, \Tests\Support\Files\ProbeGuardFactory::probesEverything()),
            $this->logger,
        );
        $result = $sweeper->run();

        self::assertSame(
            [2, false, false, 'foreign', []],
            [self::assertSucceeded($result), is_file($registered),
                self::assertSucceeded($this->registry->isRecorded($missing)), file_get_contents($foreign),
                self::assertSucceeded($this->registry->abandonedBefore('2100-01-01 00:00:00'))],
        );
    }

    /** Seeds age and ownership independently of the registry under test. */
    private function seed(string $path, string $createdAt, int $pid): void
    {
        $statement = $this->db->prepare('INSERT INTO runtime.temp_files VALUES (:path, :source, :token, :pid, :created)');
        if ($statement === false) {
            $this->logger->error($this->db->lastErrorMsg(), 'TempFileRegistryTest');
            self::fail($this->db->lastErrorMsg());
        }
        $statement->bindValue(':path', $path, SQLITE3_TEXT);
        $statement->bindValue(':source', $this->root . '/old-source.mkv', SQLITE3_TEXT);
        $statement->bindValue(':token', 'old-worker', SQLITE3_TEXT);
        $statement->bindValue(':pid', $pid, SQLITE3_INTEGER);
        $statement->bindValue(':created', $createdAt, SQLITE3_TEXT);
        $result = $statement->execute();
        if ($result === false) {
            self::fail($this->db->lastErrorMsg());
        }
        $result->finalize();
        $statement->close();
    }
}
