<?php

declare(strict_types=1);

namespace Tests\Integration\Library\Files;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Library\Files\MediaFileScopeRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationStates;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The three reads the bulk-deletion guard is built on, executed against a real database.
 *
 * These exist because the unit tests cannot cover them and did not. Every caller of
 * {@see MediaFileScopeRepository::hasLiveFilesUnderPath()} stubs this repository, so the
 * method shipped with `LIMIT 1` written into SQL that {@see \App\Core\Database\SqliteStatementRunner::fetchOne()}
 * appends its own `LIMIT 1` to. SQLite reports `near "LIMIT": syntax error` at prepare
 * time; the method answers a read failure by declining to fire, which is the correct
 * fail-open behavior and also exactly what makes a dead query invisible. PHPStan passed,
 * 18,000 unit tests passed, and the empty-root rule was inert until a lab guest ran it.
 *
 * A guard whose measurement silently returns "nothing to see" is worse than no guard,
 * because it reports safety it is not providing. So each query runs here for real.
 */
final class BulkDeletionGuardCountsTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tempDir = '';
    private ?MainDatabase $mainDatabase = null;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('bulk-guard');
        $this->runMigration();
    }

    protected function tearDown(): void
    {
        $this->mainDatabase = null;
    }

    public function testHasLiveFilesUnderPathAnswersTrueForAPathHoldingLiveRows(): void
    {
        $this->insertFile('/media/tv/Show/ep1.mkv');

        $result = $this->scopeRepository()->hasLiveFilesUnderPath('/media/tv');

        self::assertTrue($result->isSuccess(), 'the query must run: ' . $result->getMessage());
        self::assertTrue($result->getValue());
    }

    public function testHasLiveFilesUnderPathAnswersFalseForAPathHoldingNone(): void
    {
        $this->insertFile('/media/tv/Show/ep1.mkv');

        $result = $this->scopeRepository()->hasLiveFilesUnderPath('/media/movies');

        self::assertTrue($result->isSuccess(), 'the query must run: ' . $result->getMessage());
        self::assertFalse($result->getValue());
    }

    /**
     * The rule's whole purpose is an empty directory whose rows are soft-deleted already,
     * versus one whose rows are live. A predicate that ignored `deleted_at` would keep
     * reporting a library that was correctly reconciled away months ago.
     */
    public function testHasLiveFilesUnderPathIgnoresSoftDeletedRows(): void
    {
        $this->insertFile('/media/tv/Show/ep1.mkv', deleted: true);

        $result = $this->scopeRepository()->hasLiveFilesUnderPath('/media/tv');

        self::assertTrue($result->isSuccess(), 'the query must run: ' . $result->getMessage());
        self::assertFalse($result->getValue());
    }

    /**
     * A prefix that is one byte too wide takes the neighbor with it. `/media/tv2` is the
     * canonical case: it starts with `/media/tv` as a string and is a different library.
     */
    public function testAPathPrefixDoesNotReachASiblingWithTheSameStart(): void
    {
        $this->insertFile('/media/tv2/Other/ep1.mkv');

        $result = $this->scopeRepository()->hasLiveFilesUnderPath('/media/tv');

        self::assertTrue($result->isSuccess(), 'the query must run: ' . $result->getMessage());
        self::assertFalse($result->getValue(), '/media/tv2 is not under /media/tv');
    }

    public function testCountLiveFilesUnderPathsSumsEveryPathAndIgnoresSoftDeletedRows(): void
    {
        $this->insertFile('/media/tv/a.mkv');
        $this->insertFile('/media/tv/b.mkv');
        $this->insertFile('/media/tv/c.mkv', deleted: true);
        $this->insertFile('/media/movies/d.mkv');
        $this->insertFile('/media/music/e.mkv');

        $result = $this->scopeRepository()->countLiveFilesUnderPaths(['/media/tv', '/media/movies']);

        self::assertTrue($result->isSuccess(), 'the query must run: ' . $result->getMessage());
        self::assertSame(3, $result->getValue(), 'two under tv, one under movies, and the soft-deleted one is not a removal');
    }

    public function testCountLiveFilesUnderPathsIsZeroForNoPaths(): void
    {
        $this->insertFile('/media/tv/a.mkv');

        $result = $this->scopeRepository()->countLiveFilesUnderPaths([]);

        self::assertTrue($result->isSuccess());
        self::assertSame(0, $result->getValue());
    }

    public function testCountLiveFilesIsTheDenominatorAndCountsOnlyLiveRows(): void
    {
        $this->insertFile('/media/tv/a.mkv');
        $this->insertFile('/media/movies/b.mkv');
        $this->insertFile('/media/music/c.mkv', deleted: true);

        $result = $this->scopeRepository()->countLiveFiles();

        self::assertTrue($result->isSuccess(), 'the query must run: ' . $result->getMessage());
        self::assertSame(2, $result->getValue());
    }

    // -- Fixtures

    private function insertFile(string $path, bool $deleted = false): void
    {
        $db = $this->mainDatabase()->getDb();
        $stmt = $db->prepare(
            'INSERT INTO media_files
                (file_path, filename, file_extension, file_size, file_mtime, created_at, deleted_at, deleted_reason)
             VALUES (:path, :name, :ext, 1024, 1700000000, CURRENT_TIMESTAMP, :deleted_at, :reason)',
        );
        self::assertNotFalse($stmt, 'fixture insert must prepare: ' . $db->lastErrorMsg());
        $stmt->bindValue(':path', $path, SQLITE3_TEXT);
        $stmt->bindValue(':name', basename($path), SQLITE3_TEXT);
        $stmt->bindValue(':ext', pathinfo($path, PATHINFO_EXTENSION), SQLITE3_TEXT);
        if ($deleted) {
            $stmt->bindValue(':deleted_at', DbClock::now(), SQLITE3_TEXT);
            $stmt->bindValue(':reason', 'library_deleted', SQLITE3_TEXT);
        } else {
            $stmt->bindValue(':deleted_at', null, SQLITE3_NULL);
            $stmt->bindValue(':reason', null, SQLITE3_NULL);
        }
        self::assertNotFalse($stmt->execute(), 'fixture insert must run: ' . $db->lastErrorMsg());
    }

    private function scopeRepository(): MediaFileScopeRepository
    {
        $db = $this->mainDatabase();
        $logger = self::createStub(LoggerInterface::class);
        $factory = new SqliteRunnerFactory();

        return new MediaFileScopeRepository($db, $logger, $factory);
    }

    private function mainDatabase(): MainDatabase
    {
        if ($this->mainDatabase !== null) {
            return $this->mainDatabase;
        }

        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn(self::createStub(RunOptions::class));
        $config->method('getDbDir')->willReturn($this->tempDir);


        $this->mainDatabase = new MainDatabase(new \App\Core\Utils\SystemMonotonicClock(), $config, self::createStub(LoggerInterface::class));

        return $this->mainDatabase;
    }

    private function runMigration(): void
    {
        $taskDb = self::createStub(RuntimeDatabase::class);
        $taskDb->method('ensureAttached')
            ->willReturn(Result::success('attached.', LogLevel::Debug)->withCategory('RuntimeDatabase'));

        $cacheDb = self::createStub(CacheSchema::class);
        $cacheDb->method('ensure')
            ->willReturn(Result::success('ensured.', LogLevel::Debug)->withCategory('CacheSchema'));

        (new SchemaMigrator(
            new \App\Core\Utils\SystemMonotonicClock(),
            $this->mainDatabase(),
            self::createStub(LoggerInterface::class),
            $taskDb,
            $cacheDb,
            MigrationStates::temporary(),
            MigrationStates::temporaryLock(),
        ))->migrate();
    }
}
