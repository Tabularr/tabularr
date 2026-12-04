<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Cache;

use App\Core\Cache\CacheVersionRepository;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatement;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;
use Tests\Support\PrepareRecordingSqliteConnection;

final class CacheVersionRepositoryTest extends TestCase
{
    private function createRepository(SqliteConnection $db): CacheVersionRepository
    {
        $libraryDb = self::createStub(MainDatabase::class);
        $libraryDb->method('getDb')->willReturn($db);

        $logger = self::createStub(LoggerInterface::class);

        return new CacheVersionRepository($libraryDb, $logger, new SqliteRunnerFactory());
    }

    private function createDbWithCacheVersions(?SqliteConnection $db = null): SqliteConnection
    {
        $db ??= new SqliteConnection(':memory:');
        $db->exec('PRAGMA journal_mode=WAL');
        // Mirrors CacheSchema::ensure()'s cache_versions DDL.
        $db->exec('CREATE TABLE IF NOT EXISTS cache_versions (
            namespace  TEXT PRIMARY KEY,
            version    INTEGER NOT NULL DEFAULT 0,
            updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )');
        return $db;
    }

    //  getAllVersions()

    public function testGetAllVersionsReturnsEmptyMapWhenNoRow(): void
    {
        $db = $this->createDbWithCacheVersions();
        $repo = $this->createRepository($db);

        $result = $repo->getAllVersions();

        self::assertTrue($result->isSuccess());
        self::assertSame([], $result->getValue());
    }

    public function testGetAllVersionsReturnsMapAfterBumps(): void
    {
        $db = $this->createDbWithCacheVersions();
        $repo = $this->createRepository($db);

        self::assertTrue($repo->bump('file_icons')->isSuccess());
        self::assertTrue($repo->bump('file_icons')->isSuccess());
        self::assertTrue($repo->bump('extension_groups')->isSuccess());

        $result = $repo->getAllVersions();

        self::assertTrue($result->isSuccess());
        self::assertSame(
            ['file_icons' => 2, 'extension_groups' => 1],
            $result->getValue(),
        );
    }

    //  bump()

    public function testBumpReturnsOneOnFirstCall(): void
    {
        $db = $this->createDbWithCacheVersions();
        $repo = $this->createRepository($db);

        $result = $repo->bump('file_icons');

        self::assertTrue($result->isSuccess());
        self::assertSame(1, $result->getValue());
    }

    public function testBumpIsMonotonicAcrossManyCalls(): void
    {
        $db = $this->createDbWithCacheVersions();
        $repo = $this->createRepository($db);

        $r1 = $repo->bump('file_icons');
        $r2 = $repo->bump('file_icons');
        $r3 = $repo->bump('file_icons');

        self::assertTrue($r1->isSuccess());
        self::assertTrue($r2->isSuccess());
        self::assertTrue($r3->isSuccess());
        self::assertSame(1, $r1->getValue());
        self::assertSame(2, $r2->getValue());
        self::assertSame(3, $r3->getValue());
    }

    public function testNamespacesAreIndependent(): void
    {
        $db = $this->createDbWithCacheVersions();
        $repo = $this->createRepository($db);

        self::assertTrue($repo->bump('file_icons')->isSuccess());
        self::assertTrue($repo->bump('file_icons')->isSuccess());
        $r3 = $repo->bump('extension_groups');

        self::assertTrue($r3->isSuccess());
        self::assertSame(1, $r3->getValue());

        $map = $repo->getAllVersions()->getValue();
        self::assertSame(2, $map['file_icons'] ?? 0);
        self::assertSame(1, $map['extension_groups'] ?? 0);
    }

    /**
     * Each bump is one prepared statement that writes once. A trigger logs every write, so an
     * upsert run twice would log twice, and a read-back would be a second prepared statement.
     */
    public function testBumpRunsOneStatementThatWritesOnce(): void
    {
        $db = new PrepareRecordingSqliteConnection(':memory:');
        $this->createDbWithCacheVersions($db);
        $db->exec('CREATE TABLE bump_writes (namespace TEXT NOT NULL)');
        $db->exec('CREATE TRIGGER log_insert AFTER INSERT ON cache_versions BEGIN INSERT INTO bump_writes VALUES (NEW.namespace); END');
        $db->exec('CREATE TRIGGER log_update AFTER UPDATE ON cache_versions BEGIN INSERT INTO bump_writes VALUES (NEW.namespace); END');
        $repo = $this->createRepository($db);

        $versions = [];
        for ($i = 0; $i < 3; $i++) {
            $bump = $repo->bump('file_icons');
            self::assertTrue($bump->isSuccess());
            $versions[] = $bump->getValue();
        }

        self::assertSame([1, 2, 3], $versions);
        self::assertSame(3, $db->querySingle("SELECT version FROM cache_versions WHERE namespace = 'file_icons'"));
        self::assertSame(3, $db->querySingle('SELECT COUNT(*) FROM bump_writes'));
        self::assertCount(1, $db->prepared);
        self::assertStringContainsString('RETURNING version', $db->prepared[0]);
    }

    /** The returned value is the stored one when another worker moved the counter first. */
    public function testBumpReturnsTheVersionItsWriteStored(): void
    {
        $db = $this->createDbWithCacheVersions();
        $repo = $this->createRepository($db);
        self::assertTrue($repo->bump('file_icons')->isSuccess());
        $db->exec("UPDATE cache_versions SET version = 41 WHERE namespace = 'file_icons'");

        $result = $repo->bump('file_icons');

        self::assertSame(42, $result->getValue());
        self::assertSame(42, $db->querySingle("SELECT version FROM cache_versions WHERE namespace = 'file_icons'"));
    }

    /** A trigger that drops the write leaves the upsert with no row to return. */
    public function testBumpFailsWhenTheUpsertReturnsNoRow(): void
    {
        $db = $this->createDbWithCacheVersions();
        $db->exec('CREATE TRIGGER drop_insert BEFORE INSERT ON cache_versions BEGIN SELECT RAISE(IGNORE); END');
        $repo = $this->createRepository($db);

        $result = $repo->bump('file_icons');

        self::assertTrue($result->isDatabaseFailure());
        self::assertSame("Bumping 'file_icons' returned no row.", $result->getMessage());
        self::assertSame(0, $db->querySingle('SELECT COUNT(*) FROM cache_versions'));
    }

    public function testBumpRejectsInvalidNamespace(): void
    {
        $db = $this->createDbWithCacheVersions();
        $repo = $this->createRepository($db);

        $result = $repo->bump('../malicious');

        self::assertTrue($result->isFailure());
    }

    public function testBumpReturnsDatabaseFailureWhenPrepareFails(): void
    {
        $db = $this->createDbWithCacheVersions();

        $brokenDb = new class extends SqliteConnection {
            public function __construct()
            {
                parent::__construct(':memory:');
            }

            public function prepare(string $query): SqliteStatement|false
            {
                return false;
            }

            public function lastErrorCode(): int
            {
                return 1;
            }

            public function lastErrorMsg(): string
            {
                return 'deliberate test failure';
            }
        };

        $libraryDb = self::createStub(MainDatabase::class);
        $libraryDb->method('getDb')->willReturn($brokenDb);

        $repo = new CacheVersionRepository($libraryDb, self::createStub(LoggerInterface::class), new SqliteRunnerFactory());
        $result = $repo->bump('test_ns');

        self::assertTrue($result->isFailure());
    }
}
