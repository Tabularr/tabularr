<?php

declare(strict_types=1);

namespace Tests\Unit\MediaManager\Repositories;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\MediaManager\Models\MonitorTarget;
use App\MediaManager\Repositories\TrashUnmonitorRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;

/** Trash releases only remote items no remaining trashed file holds. */
final class TrashUnmonitorRepositoryTest extends TestCase
{
    use AssertsResults;

    private SqliteConnection $db;
    private TrashUnmonitorRepository $repository;

    /** Each test receives an isolated trash-unmonitor table. */
    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $this->db->exec('CREATE TABLE media_file_unmonitored_items (media_file_id INTEGER NOT NULL,
            connection_id INTEGER NOT NULL, target TEXT NOT NULL, remote_id INTEGER NOT NULL,
            unmonitored_at TEXT NOT NULL, UNIQUE(media_file_id, connection_id, target, remote_id))');
        $database = self::createStub(MainDatabase::class);
        $database->method('getDb')->willReturn($this->db);
        $this->repository = new TrashUnmonitorRepository($database, self::createStub(LoggerInterface::class), new SqliteRunnerFactory());
    }

    protected function tearDown(): void
    {
        $this->db->setAuthorizer(null);
        $this->db->close();
    }

    /** Repeated records retain the original timestamp and one row per remote item. */
    public function testRepeatedRecordsKeepOneRowAndItsFirstTimestamp(): void
    {
        self::assertSucceeded($this->repository->record(1, 2, MonitorTarget::Album, [7, 7, 8]));
        $this->db->exec("UPDATE media_file_unmonitored_items SET unmonitored_at = '2026-10-10 10:00:00'");
        self::assertSucceeded($this->repository->record(1, 2, MonitorTarget::Album, [7, 8]));
        self::assertSame(2, $this->db->querySingle('SELECT COUNT(*) FROM media_file_unmonitored_items'));
        self::assertSame('2026-10-10 10:00:00', $this->db->querySingle('SELECT unmonitored_at FROM media_file_unmonitored_items WHERE remote_id = 7'));
        self::assertSame([
            ['connection_id' => 2, 'target' => MonitorTarget::Album, 'remote_id' => 7],
            ['connection_id' => 2, 'target' => MonitorTarget::Album, 'remote_id' => 8],
        ], self::assertSucceeded($this->repository->release(1)));
        self::assertSame([], self::assertSucceeded($this->repository->release(1)));
    }

    /** Shared albums remain held while independent connections and target kinds release separately. */
    public function testSharedAlbumsStayHeldUntilTheLastFileAndOtherOwnersStayIndependent(): void
    {
        self::assertSucceeded($this->repository->record(1, 1, MonitorTarget::Album, [7]));
        self::assertSucceeded($this->repository->record(2, 1, MonitorTarget::Album, [7]));
        self::assertSucceeded($this->repository->record(1, 2, MonitorTarget::Album, [7]));
        self::assertSucceeded($this->repository->record(1, 1, MonitorTarget::Movie, [7]));
        self::assertSame([
            ['connection_id' => 1, 'target' => MonitorTarget::Movie, 'remote_id' => 7],
            ['connection_id' => 2, 'target' => MonitorTarget::Album, 'remote_id' => 7],
        ], self::assertSucceeded($this->repository->release(1)));
        self::assertSame(1, $this->db->querySingle('SELECT COUNT(*) FROM media_file_unmonitored_items'));
        self::assertSame([
            ['connection_id' => 1, 'target' => MonitorTarget::Album, 'remote_id' => 7],
        ], self::assertSucceeded($this->repository->release(2)));
    }

    /** Unknown stored target kinds produce no remote action. */
    public function testUnknownStoredTargetsAreRemovedWithoutARemoteAction(): void
    {
        $this->db->exec("INSERT INTO media_file_unmonitored_items VALUES (1, 1, 'unknown', 7, '2026-10-10')");
        self::assertSucceeded($this->repository->record(1, 1, MonitorTarget::Episode, [8]));
        self::assertSame([
            ['connection_id' => 1, 'target' => MonitorTarget::Episode, 'remote_id' => 8],
        ], self::assertSucceeded($this->repository->release(1)));
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM media_file_unmonitored_items'));
    }

    /** A refused record preserves the database failure subtype. */
    public function testRecordFailureIsADatabaseFailure(): void
    {
        $this->db->exec("CREATE TRIGGER refuse_insert BEFORE INSERT ON media_file_unmonitored_items BEGIN SELECT RAISE(ABORT, 'refused'); END");
        $result = $this->repository->record(1, 1, MonitorTarget::Movie, [7]);
        self::assertTrue($result->isFailure());
        self::assertSame('database_failure', $result->getSubtype()?->value);
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM media_file_unmonitored_items'));
    }

    /** @return iterable<string, array{string}> */
    public static function releaseFailures(): iterable
    {
        yield 'read' => ['read'];
        yield 'delete' => ['delete'];
        yield 'held lookup' => ['held'];
    }

    /** Read, deletion and held-item failures roll back the release transaction. */
    #[DataProvider('releaseFailures')]
    public function testReleaseFailuresRollBackTheDeletedRows(string $phase): void
    {
        self::assertSucceeded($this->repository->record(1, 1, MonitorTarget::Movie, [7]));
        $selects = 0;
        $this->db->setAuthorizer(static function (int $code) use ($phase, &$selects): int {
            if ($code === \SQLite3::SELECT) {
                $selects++;
            }
            if (($phase === 'read' && $code === \SQLite3::READ)
                || ($phase === 'delete' && $code === \SQLite3::DELETE)
                || ($phase === 'held' && $code === \SQLite3::SELECT && $selects === 2)) {
                return \SQLite3::DENY;
            }
            return \SQLite3::OK;
        });
        $result = $this->repository->release(1);
        $this->db->setAuthorizer(null);
        self::assertTrue($result->isFailure());
        self::assertSame('database_failure', $result->getSubtype()?->value);
        self::assertSame(1, $this->db->querySingle('SELECT COUNT(*) FROM media_file_unmonitored_items'));
    }
}
