<?php

declare(strict_types=1);

namespace Tests\Integration\Core\Database\Migration;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\FreshBuildFailure;
use App\Core\Database\Migration\MigrationLock;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationStates;
use Tests\Support\ObservingSqliteConnection;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A from-scratch install must never report "schema v0 is too old to migrate".
 *
 * The fresh-database build has two observable facts. Tables exist, and the header is
 * stamped, and {@see SchemaMigrator::migrate()} routes on BOTH: a populated database at
 * v0 is a pre-versioning one, which it refuses (correctly) and records as a failed
 * migration. Between the first `CREATE TABLE` and the `PRAGMA user_version` write, a
 * brand-new database briefly wears that exact signature, so a second process booting at
 * the same moment (two FrankenPHP workers, the scheduler, a task worker spawned by a
 * webhook) read a healthy install as an unmigratable one and gated the web tier behind a
 * failure page.
 *
 * Two guards, tested here: the build commits atomically, so the window does not exist at
 * all; and it runs under {@see MigrationLock}, so well-behaved processes do not even
 * queue up at it.
 */
final class FreshDatabaseCreateAtomicityTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tempDir = '';

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('fresh-atomicity');
    }

    public function testAConcurrentReaderNeverSeesTablesWithoutTheStamp(): void
    {
        $path = $this->tempDir . '/fresh-atomicity.db';
        $db = $this->openObservedConnection($path);
        // Look at the file from a second connection the instant the first table lands.
        // the earliest point at which the poison state could exist.
        $db->observeAfterFirst('create table', $path);

        $this->createSchemaMigrator($db, MigrationStates::temporaryLock())->migrate();

        self::assertNotNull($db->snapshot, 'The fresh build must have executed a CREATE TABLE to observe.');
        $seen = $db->snapshot;

        self::assertFalse(
            $seen['tables'] > 0 && $seen['userVersion'] < SchemaMigrator::SCHEMA_VERSION,
            sprintf(
                'A concurrent reader saw %d table(s) at user_version %d — the "populated but '
                . 'unstamped" state SchemaMigrator rejects as too old to migrate.',
                $seen['tables'],
                $seen['userVersion'],
            ),
        );

        // And the build itself still finished, so the guard is not just hiding the work.
        self::assertSame(SchemaMigrator::SCHEMA_VERSION, (int) $db->querySingle('PRAGMA user_version'));
        self::assertGreaterThan(
            0,
            (int) $db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'media_titles'"),
            'The fresh database must carry the current schema.',
        );

        $db->close();
    }

    public function testTheFreshBuildRunsUnderTheMigrationLock(): void
    {
        $path = $this->tempDir . '/fresh-lock.db';
        $db = $this->openObservedConnection($path);
        $lock = MigrationStates::temporaryLock();

        self::assertFileDoesNotExist($lock->path(), 'precondition: the lock file has not been opened yet');

        $this->createSchemaMigrator($db, $lock)->migrate();

        self::assertFileExists(
            $lock->path(),
            'The fresh-database build must take the migration lock — it is the path a '
            . 'from-scratch install runs, and the one that used to race.',
        );

        $db->close();
    }

    /** @return iterable<string, array{int}> */
    public static function fullDisks(): iterable
    {
        yield 'full at once' => [1];
        yield 'full after a few tables' => [40];
        yield 'full near the end' => [250];
    }

    /**
     * A build on a full disk leaves an empty database and names the reason, and the next call
     * builds it once there is room. A part of the schema would read as a database that is too old.
     */
    #[DataProvider('fullDisks')]
    public function testABuildOnAFullDiskLeavesAnEmptyDatabaseAndSaysSo(int $pages): void
    {
        $db = $this->openObservedConnection($this->tempDir . '/full.db');
        $attached = 0;
        $db->exec('PRAGMA max_page_count = ' . $pages);
        $migrator = $this->createSchemaMigrator($db, MigrationStates::temporaryLock(), $attached);

        $migrator->migrate();

        $failure = $migrator->buildFailure();
        self::assertNotNull($failure);
        self::assertSame('database or disk is full', $failure->message);
        self::assertTrue($failure->isFullDisk($this->tempDir));
        self::assertNull($migrator->refusal(), 'it is not a database that is too old');
        self::assertSame([0, 0, 0], [
            (int) $db->querySingle("SELECT COUNT(*) FROM sqlite_master"),
            (int) $db->querySingle('PRAGMA user_version'),
            $attached,
        ], 'nothing of the schema stays, and no runtime.db says that a database was here');

        $db->exec('PRAGMA max_page_count = 1000000');
        $migrator->migrate();

        self::assertNull($migrator->buildFailure());
        self::assertTrue($migrator->isCurrent());
        self::assertSame(1, $attached);
        $db->close();
    }

    /** Another failure of SQLite is not called a full disk. */
    public function testAnIoErrorIsAFullDiskOnlyWhereThereIsNoRoom(): void
    {
        self::assertTrue((new FreshBuildFailure(13, 'full'))->isFullDisk($this->tempDir));
        self::assertFalse((new FreshBuildFailure(10, 'disk I/O error'))->isFullDisk($this->tempDir));
        self::assertFalse((new FreshBuildFailure(5, 'database is locked'))->isFullDisk($this->tempDir));
    }

    private function openObservedConnection(string $path): ObservingSqliteConnection
    {
        $db = new ObservingSqliteConnection($path, SQLITE3_OPEN_READWRITE | SQLITE3_OPEN_CREATE);
        $db->busyTimeout(2000);
        // WAL, as production runs: a reader must see the last committed state rather than
        // block, which is what makes the mid-build observation meaningful.
        $db->exec('PRAGMA journal_mode=WAL;');
        $db->exec('PRAGMA foreign_keys=ON;');

        return $db;
    }

    private function createSchemaMigrator(ObservingSqliteConnection $db, MigrationLock $lock, int &$attached = 0): SchemaMigrator
    {
        $library = self::createStub(MainDatabase::class);
        $library->method('getDb')->willReturn($db);

        $taskDb = self::createStub(RuntimeDatabase::class);
        $taskDb->method('ensureAttached')->willReturnCallback(static function () use (&$attached): Result {
            $attached++;

            return Result::success('attached.', LogLevel::Debug)->withCategory('RuntimeDatabase');
        });
        $cacheDb = self::createStub(CacheSchema::class);
        $cacheDb->method('ensure')->willReturn(Result::success('ensured.', LogLevel::Debug)->withCategory('CacheSchema'));

        return new SchemaMigrator(
            new \App\Core\Utils\SystemMonotonicClock(),
            $library,
            self::createStub(LoggerInterface::class),
            $taskDb,
            $cacheDb,
            MigrationStates::temporary(),
            $lock,
        );
    }
}
