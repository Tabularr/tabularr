<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteFileSwap;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Pins database maintenance results and pending restore application before connection opening. */
final class MainDatabasePlumbingTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** @var array<string, string|false> */
    private array $environment = [];
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = $this->createTemporaryDirectory('main-plumbing');
        foreach (['TABULARR_DB_PATH', 'SCRIPTS_LIBRARY_CACHE_MB'] as $key) {
            $this->environment[$key] = getenv($key);
            putenv($key);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->environment as $key => $value) {
            putenv($value === false ? $key : $key . '=' . $value);
        }
    }

    public function testPageCacheReportsPageCountsAndZeroAsNoCeiling(): void
    {
        $main = $this->database();
        try {
            $main->getDb()->exec('PRAGMA cache_size = 7');
            $pageSize = $main->getDb()->querySingle('PRAGMA page_size');
            if (!is_int($pageSize)) {
                self::fail('The temporary database has no page size.');
            }
            self::assertSame(7 * $pageSize, $main->pageCacheCeilingBytes());
            $main->getDb()->exec('PRAGMA cache_size = 0');
            self::assertNull($main->pageCacheCeilingBytes());
            self::assertSame('tabularr.db', $main->pageCacheLabel());
        } finally {
            $main->close();
        }
    }

    public function testVacuumRefusesAnOpenTransactionAndSucceedsAfterRollback(): void
    {
        $main = $this->database();
        $main->getDb()->exec('CREATE TABLE marker (value TEXT)');
        $main->getDb()->exec("INSERT INTO marker VALUES ('original')");
        $main->getDb()->exec('BEGIN');
        try {
            $result = $main->vacuum();
            self::assertTrue($result->isDatabaseFailure());
            self::assertStringContainsString('VACUUM failed:', $result->getMessage());
            $main->getDb()->exec('ROLLBACK');
            self::assertSame([true, 'original'], [
                $main->vacuum()->isSuccess(), $main->getDb()->querySingle('SELECT value FROM marker'),
            ]);
        } finally {
            $main->close();
        }
    }

    public function testThePendingDatabaseIsAppliedBeforeTheConstructorOpensItsConnection(): void
    {
        $path = $this->dir . '/tabularr.db';
        $db = new SqliteConnection(SqliteFileSwap::pendingPath($path));
        $db->exec('CREATE TABLE marker (value TEXT)');
        $db->exec("INSERT INTO marker VALUES ('restored')");
        $db->close();
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('log')->with(LogLevel::Notice, self::stringContains('Applied the database restore'));
        $logger->expects(self::never())->method('warning');
        $main = $this->database($logger);
        try {
            self::assertSame(['restored', false], [
                $main->getDb()->querySingle('SELECT value FROM marker'), is_file(SqliteFileSwap::pendingPath($path)),
            ]);
        } finally {
            $main->close();
        }
    }

    /** Opens a temporary database through the same configuration path as a normal boot. */
    private function database(?LoggerInterface $logger = null): MainDatabase
    {
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->dir);
        $config->method('getLibraryCacheSizeMb')->willReturn(1);
        return new MainDatabase(new \App\Core\Utils\SystemMonotonicClock(), $config, $logger ?? self::createStub(LoggerInterface::class));
    }
    public function testAConnectionWithoutAnEpochHasNoRestoreToApply(): void
    {
        $main = $this->database();
        try {
            self::assertFalse($main->reopenIfReplaced());
            self::assertSame(1, $main->getDb()->querySingle('SELECT 1'));
        } finally {
            $main->close();
        }
    }

}
