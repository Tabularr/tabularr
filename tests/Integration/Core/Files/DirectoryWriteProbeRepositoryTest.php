<?php

declare(strict_types=1);

namespace Tests\Integration\Core\Files;

use App\Config\Config;
use App\Core\Cache\CacheVersionRepository;
use App\Core\Cache\VersionedCache;
use App\Core\Database\DatabaseEpoch;
use App\Core\Database\MainDatabase;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Files\DirectoryWriteProbeRepository;
use App\Core\Files\WriteProbeKind;
use App\Core\Files\WriteProbeResult;
use App\Core\Files\WriteProbeStatus;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The record behind the app-directory writability row and every by-name refusal.
 *
 * Integration rather than unit, for the reason
 * {@see \Tests\Integration\Library\Scanner\UnreadableScanPathRepositoryTest} gives: this
 * class is a table that has to exist in the ATTACHed `runtime` schema, and a repository
 * asserted against a mock proves nothing about the `CREATE TABLE` in
 * {@see RuntimeDatabase} having run. That DDL is the half a fresh install depends on.
 */
final class DirectoryWriteProbeRepositoryTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tempDir = '';
    private ?MainDatabase $mainDatabase = null;
    private ?RuntimeDatabase $runtimeDatabase = null;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('write-probes') . '/write-probes';
        if (!mkdir($this->tempDir, 0777, true) && !is_dir($this->tempDir)) {
            self::fail('Could not create the temporary database folder.');
        }

        $this->runtimeDatabase = new RuntimeDatabase(self::createStub(LoggerInterface::class), $this->tempDir);
        $attached = $this->runtimeDatabase->ensureAttached($this->mainDatabase()->getDb());
        self::assertTrue($attached->isSuccess(), 'runtime.db must attach: ' . $attached->getMessage());

        // The read is cached, and a bump into a missing `cache_versions` fails and purges
        // nothing, so without this table a second read would answer from the first one and
        // every assertion below about a replaced row would pass on stale data.
        $cacheTables = (new CacheSchema(self::createStub(LoggerInterface::class)))
            ->ensure($this->mainDatabase()->getDb());
        self::assertTrue($cacheTables->isSuccess(), 'the cache tables must exist: ' . $cacheTables->getMessage());
    }

    protected function tearDown(): void
    {
        $this->mainDatabase = null;
        $this->runtimeDatabase = null;
    }

    public function testTheTableIsCreatedByTheRuntimeSchema(): void
    {
        $result = $this->repository()->all();

        self::assertTrue($result->isSuccess(), 'reading the record must not fail on a fresh install');
        self::assertSame([], $result->getValue());
    }

    public function testAProbeIsStoredWithItsStatusDetailAndAuthor(): void
    {
        $repository = $this->repository();
        $this->record($repository, '/srv/tabularr/transcode', WriteProbeResult::notWritable('Permission denied', 4));

        $record = $repository->all()->getValue()['/srv/tabularr/transcode'] ?? null;

        self::assertNotNull($record);
        self::assertSame(WriteProbeStatus::NotWritable, $record->status);
        self::assertSame('Permission denied', $record->detail);
        self::assertSame(WriteProbeKind::App, $record->kind);
        self::assertSame('background-runner', $record->probedBy, 'The row says which process wrote it.');
        self::assertNotSame('', $record->probedAt);
    }

    /**
     * A web worker's start leaves its record out after a short wait while another process holds
     * runtime.db, rather than wait out the whole busy timeout for each folder it probed, and the
     * next start stores it. A record that must be written still waits.
     */
    public function testAStartLeavesItsRecordOutAfterAShortWaitWhileRuntimeDatabaseIsHeld(): void
    {
        $repository = $this->repository();
        $holder = new \App\Core\Database\SqliteConnection($this->tempDir . '/' . RuntimeDatabase::DB_FILE_NAME);
        self::assertTrue($holder->exec('BEGIN IMMEDIATE'), 'The test could not hold runtime.db.');
        try {
            $startedAt = hrtime(true);
            $left = $repository->record('/srv/tabularr/logs', WriteProbeKind::App, WriteProbeResult::writable(1), unlessBusy: true);
            $seconds = (hrtime(true) - $startedAt) / 1e9;
        } finally {
            $holder->exec('ROLLBACK');
            $holder->close();
        }

        self::assertTrue($left->isNoOp(), $left->getMessage());
        self::assertLessThan(2.0, $seconds, sprintf('The record waited %.2f s for runtime.db.', $seconds));
        self::assertSame([], $repository->all()->getValue());
        $this->record($repository, '/srv/tabularr/logs', WriteProbeResult::writable(1));
        self::assertArrayHasKey('/srv/tabularr/logs', $repository->all()->getValue());
    }

    /**
     * The next boot answers for this directory, and the last boot stops answering.
     *
     * There is no history, so fixing the permissions and restarting clears the row rather
     * than adding a second one beside it that nothing would ever read.
     */
    public function testTheNextProbeReplacesTheLastOne(): void
    {
        $repository = $this->repository();
        $this->record($repository, '/srv/transcode', WriteProbeResult::notWritable('Permission denied', 4));
        $this->record($repository, '/srv/transcode', WriteProbeResult::writable(2));

        $records = $repository->all()->getValue();

        self::assertCount(1, $records);
        self::assertTrue($records['/srv/transcode']->isWritable());
        self::assertSame('', $records['/srv/transcode']->detail, 'The old reason does not survive the fix.');
    }

    /** Windows spellings are stored in the one convention everything else compares in. */
    public function testPathsAreStoredNormalized(): void
    {
        $repository = $this->repository();
        $this->record($repository, 'C:\\ProgramData\\Tabularr\\temp\\', WriteProbeResult::writable(1));

        self::assertSame(['C:/ProgramData/Tabularr/temp'], array_keys($repository->all()->getValue()));
    }

    public function testAnEmptyPathIsRefusedRatherThanStored(): void
    {
        $result = $this->repository()->record('', WriteProbeKind::App, WriteProbeResult::writable(1));

        self::assertTrue($result->isFailure());
        self::assertSame([], $this->repository()->all()->getValue());
    }

    /** A library removed from the configuration, or marked read only, stops being reported. */
    public function testForgetDropsTheRow(): void
    {
        $repository = $this->repository();
        $this->record($repository, '/mnt/archive', WriteProbeResult::notWritable('Read-only file system', 3), WriteProbeKind::Library);

        self::assertTrue($repository->forget('/mnt/archive')->isSuccess());
        self::assertSame([], $repository->all()->getValue());
    }

    /** Forgetting a path nothing recorded is not a failure, because the end state is what was asked for. */
    public function testForgettingAnUnknownPathSucceeds(): void
    {
        self::assertTrue($this->repository()->forget('/mnt/never-seen')->isSuccess());
    }

    public function testForgettingAnEmptyPathSucceedsAndTouchesNothing(): void
    {
        $repository = $this->repository();
        $this->record($repository, '/mnt/archive', WriteProbeResult::writable(1));

        self::assertTrue($repository->forget('')->isSuccess());
        self::assertCount(1, $repository->all()->getValue());
    }

    /**
     * The question the by-name refusals ask, in each of its four answers.
     *
     * Failing open on everything but a measured refusal is the load-bearing half. A feature
     * stopped because nothing had probed its directory yet would be a fault invented by the
     * bookkeeping, on every fresh install.
     */
    public function testOnlyAMeasuredRefusalAnswersNotWritable(): void
    {
        $repository = $this->repository();
        $this->record($repository, '/srv/refused', WriteProbeResult::notWritable('Permission denied', 4));
        $this->record($repository, '/srv/fine', WriteProbeResult::writable(1));
        $this->record($repository, '/srv/gone', WriteProbeResult::missing('The folder does not exist.', 0));
        $this->record($repository, '/srv/skipped', WriteProbeResult::unknown('The root is not responding.'));

        self::assertSame('Permission denied', $repository->notWritableDetail('/srv/refused'));
        self::assertNull($repository->notWritableDetail('/srv/fine'));
        self::assertNull($repository->notWritableDetail('/srv/gone'));
        self::assertNull($repository->notWritableDetail('/srv/skipped'));
        self::assertNull($repository->notWritableDetail('/srv/never-probed'));
    }

    /** A refusal the probe recorded no reason for is still a refusal, and an empty detail is not null. */
    public function testARefusalWithNoDetailIsStillARefusal(): void
    {
        $repository = $this->repository();
        $this->record($repository, '/srv/refused', WriteProbeResult::notWritable('', 4));

        self::assertSame('', $repository->notWritableDetail('/srv/refused'));
    }

    /** The question is asked in any spelling and answered from the stored one. */
    public function testTheRefusalQuestionNormalizesItsArgument(): void
    {
        $repository = $this->repository();
        $this->record($repository, 'C:/ProgramData/Tabularr/temp', WriteProbeResult::notWritable('Access is denied', 2));

        self::assertSame('Access is denied', $repository->notWritableDetail('C:\\ProgramData\\Tabularr\\temp\\'));
    }

    public function testMalformedRecordsAreSkippedWithoutDiscardingValidRefusals(): void
    {
        $repository = $this->repository();
        $this->record($repository, '/valid', WriteProbeResult::notWritable('Read-only file system', 1));
        $db = $this->mainDatabase()->getDb();
        $db->exec("INSERT INTO runtime.directory_write_probes (path, kind, status, detail, probed_at, probed_by) VALUES
            ('', 'app', 'not_writable', 'empty path', '', ''),
            ('/future-kind', 'future', 'not_writable', 'future kind', '', ''),
            ('/future-status', 'app', 'future', 'future status', '', '')");

        $result = $repository->all();
        self::assertTrue($result->isSuccess());
        self::assertSame(['/valid'], array_keys($result->getValue()));
    }

    /**
     * A root that stays missing is asked about every minute, and the answer it already has
     * writes no row and bumps no cache version. Either would be a commit that drops every
     * TEMP set a web worker keeps on its connection.
     */
    public function testAProbeThatSawWhatTheRowSaysWritesNothing(): void
    {
        $repository = $this->repository();
        $this->record($repository, '/mnt/gone', WriteProbeResult::missing('The folder does not exist.', 0), WriteProbeKind::Library);
        $before = $this->totalChanges();

        $this->record($repository, '/mnt/gone', WriteProbeResult::missing('The folder does not exist.', 0), WriteProbeKind::Library);

        self::assertSame($before, $this->totalChanges());
        self::assertSame(WriteProbeStatus::Missing, $repository->all()->getValue()['/mnt/gone']->status);
    }

    /** A new reason for the same status is a new answer, and readers see it at once. */
    public function testAChangedDetailIsStoredAndReadBack(): void
    {
        $repository = $this->repository();
        $this->record($repository, '/srv/refused', WriteProbeResult::notWritable('Permission denied', 4));
        self::assertSame('Permission denied', $repository->notWritableDetail('/srv/refused'));

        $this->record($repository, '/srv/refused', WriteProbeResult::notWritable('Read-only file system', 4));

        self::assertSame('Read-only file system', $repository->notWritableDetail('/srv/refused'));
    }

    /** The same status under another kind is a different row, so it is stored. */
    public function testAChangedKindIsStored(): void
    {
        $repository = $this->repository();
        $this->record($repository, '/srv/shared', WriteProbeResult::writable(1));

        $this->record($repository, '/srv/shared', WriteProbeResult::writable(1), WriteProbeKind::Library);

        self::assertSame(WriteProbeKind::Library, $repository->all()->getValue()['/srv/shared']->kind);
    }

    /** Forgetting a path with no row deletes nothing, so it bumps no cache version either. */
    public function testForgettingAnUnknownPathWritesNothing(): void
    {
        $repository = $this->repository();
        self::assertSame([], $repository->all()->getValue());
        $before = $this->totalChanges();

        self::assertTrue($repository->forget('/mnt/never-seen')->isSuccess());

        self::assertSame($before, $this->totalChanges());
    }

    public function testForgetInvalidatesARefusalAlreadyReadByTheRepository(): void
    {
        $writer = $this->repository();
        $reader = $writer;
        $this->record($writer, '/archive', WriteProbeResult::notWritable('Read-only file system', 1));
        self::assertSame('Read-only file system', $reader->notWritableDetail('/archive'));
        $forgotten = $writer->forget('/archive');
        self::assertTrue($forgotten->isSuccess());
        self::assertNull($reader->notWritableDetail('/archive'));
    }

    public function testAMissingProbeTableReturnsDatabaseFailuresAndDoesNotInventARefusal(): void
    {
        $repository = $this->repository();
        $this->mainDatabase()->getDb()->exec('DROP TABLE runtime.directory_write_probes');
        $record = $repository->record('/archive', WriteProbeKind::Library, WriteProbeResult::writable(1));
        $forget = $repository->forget('/archive');
        $read = $repository->all();

        self::assertTrue($record->isDatabaseFailure());
        self::assertTrue($forget->isDatabaseFailure());
        self::assertTrue($read->isDatabaseFailure());
        self::assertNull($repository->notWritableDetail('/archive'));
    }

    public function testFailedRecordExecutionKeepsThePreviousProbe(): void
    {
        $repository = $this->repository();
        $this->record($repository, '/archive', WriteProbeResult::notWritable('Read-only file system', 1));
        $this->mainDatabase()->getDb()->exec("CREATE TRIGGER runtime.refuse_probe BEFORE INSERT ON directory_write_probes
            BEGIN SELECT RAISE(ABORT, 'record refused'); END");
        $result = $repository->record('/archive', WriteProbeKind::Library, WriteProbeResult::writable(1));

        self::assertTrue($result->isDatabaseFailure());
        self::assertSame('Read-only file system', $repository->notWritableDetail('/archive'));
    }

    public function testFailedDeleteExecutionKeepsTheRefusal(): void
    {
        $repository = $this->repository();
        $this->record($repository, '/archive', WriteProbeResult::notWritable('Read-only file system', 1));
        $this->mainDatabase()->getDb()->exec("CREATE TRIGGER runtime.refuse_probe BEFORE DELETE ON directory_write_probes
            BEGIN SELECT RAISE(ABORT, 'delete refused'); END");
        $result = $repository->forget('/archive');

        self::assertTrue($result->isDatabaseFailure());
        self::assertSame('Read-only file system', $repository->notWritableDetail('/archive'));
    }

    private function record(
        DirectoryWriteProbeRepository $repository,
        string                        $path,
        WriteProbeResult              $result,
        WriteProbeKind                $kind = WriteProbeKind::App,
    ): void {
        $stored = $repository->record($path, $kind, $result);
        self::assertTrue($stored->isSuccess(), 'recording the probe failed: ' . $stored->getMessage());
    }

    private function repository(): DirectoryWriteProbeRepository
    {
        $config = self::createStub(Config::class);
        $config->method('getScriptName')->willReturn('background-runner');

        return new DirectoryWriteProbeRepository(
            $this->mainDatabase(),
            new SqliteRunnerFactory(),
            $config,
            self::createStub(LoggerInterface::class),
            new ResultHandler(self::createStub(LoggerInterface::class)),
            // A real cache over the same connection, because the read is cached and a stub
            // would let a stale entry pass every assertion here.
            new VersionedCache(
                new CacheVersionRepository(
                    $this->mainDatabase(),
                    self::createStub(LoggerInterface::class),
                    new SqliteRunnerFactory(),
                ),
                self::createStub(LoggerInterface::class),
                new DatabaseEpoch($this->tempDir . '/epoch-never-written'),
            ),
        );
    }

    /** Rows this connection has written, cache versions included. */
    private function totalChanges(): int
    {
        return (int) $this->mainDatabase()->getDb()->querySingle('SELECT total_changes()');
    }

    private function mainDatabase(): MainDatabase
    {
        if ($this->mainDatabase !== null) {
            return $this->mainDatabase;
        }

        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->tempDir);


        $this->mainDatabase = new MainDatabase(
            new \App\Core\Utils\SystemMonotonicClock(),
            $config,
            self::createStub(LoggerInterface::class),
        );

        return $this->mainDatabase;
    }
}
