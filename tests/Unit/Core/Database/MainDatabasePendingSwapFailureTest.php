<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteFileSwap;
use App\Core\Models\LogLevel;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Tests\Support\Database\ParkedCompanions;
use Tests\Support\Database\SqliteSwapFaults;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Pins the constructor's database preservation after a refused pending restore. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class MainDatabasePendingSwapFailureTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $path;
    private SpyLogger $logger;

    /** @var array<string, string|false> */
    private array $environment = [];

    protected function setUp(): void
    {
        require_once dirname(__DIR__, 3) . '/Support/Database/SqliteSwapFaults.php';
        $this->path = $this->createTemporaryDirectory('pending-swap-boot') . '/tabularr.db';
        $this->logger = new SpyLogger();
        foreach (['TABULARR_DB_PATH', 'SCRIPTS_LIBRARY_CACHE_MB'] as $key) {
            $this->environment[$key] = getenv($key);
            putenv($key);
        }
        foreach ([$this->path => 'outgoing', SqliteFileSwap::pendingPath($this->path) => 'incoming'] as $path => $value) {
            $db = new SqliteConnection($path);
            self::assertTrue($db->exec('CREATE TABLE marker (value TEXT)'));
            $statement = $db->prepare('INSERT INTO marker VALUES (:value)');
            self::assertNotFalse($statement);
            $statement->bindValue(':value', $value, SQLITE3_TEXT);
            self::assertNotFalse($statement->execute());
            $statement->close();
            $db->close();
        }
        self::assertTrue(ParkedCompanions::config($this->path, '{"libraries":[]}'));
        self::assertTrue(ParkedCompanions::report($this->path, '{"rows":7}'));
    }

    protected function tearDown(): void
    {
        SqliteSwapFaults::$renameFrom = '';
        SqliteSwapFaults::$refuseLink = false;
        SqliteSwapFaults::$refuseRename = null;
        SqliteFileSwap::resetForTests();
        foreach ($this->environment as $key => $value) {
            putenv($value === false ? $key : $key . '=' . $value);
        }
    }

    /** A refused fallback rollback stops boot before SQLite creates a replacement database. */
    public function testARefusedRollbackLeavesTheDatabaseMissingAndNamesTheRecoveryFiles(): void
    {
        SqliteSwapFaults::$refuseLink = true;
        SqliteSwapFaults::$refuseRename = fn(string $from, string $to): bool => $to === $this->path;
        $failure = null;
        try {
            $main = $this->database();
            $main->close();
        } catch (\Exception $exception) {
            $this->logger->error($exception->getMessage());
            $failure = $exception;
        }

        self::assertInstanceOf(\Exception::class, $failure);
        self::assertStringContainsString('Unable to open database:', $failure->getMessage());
        self::assertFileDoesNotExist($this->path);
        $recovery = array_values(array_diff(glob($this->path . '.swap-*') ?: [], [SqliteFileSwap::journalPath($this->path)]));
        self::assertCount(1, $recovery);
        self::assertFileExists(SqliteFileSwap::journalPath($this->path), 'the next start puts the database back');
        self::assertSame('outgoing', $this->value($recovery[0]));
        self::assertSame('incoming', $this->value(SqliteFileSwap::pendingPath($this->path)));
        $warnings = array_values(array_filter($this->logger->entries, static fn(array $entry): bool => $entry['level'] === LogLevel::Warning));
        self::assertCount(1, $warnings);
        self::assertIsString($warnings[0]['message']);
        self::assertStringContainsString('Recovery files remain at ' . $recovery[0], $warnings[0]['message']);
        self::assertStringContainsString(SqliteFileSwap::pendingPath($this->path), $warnings[0]['message']);
        $this->assertSnapshotsRemainPending();
    }

    /** A failed swap that restores the outgoing file still opens that database. */
    public function testARefusedIncomingRenameOpensTheRestoredOutgoingDatabase(): void
    {
        SqliteSwapFaults::$refuseLink = true;
        SqliteSwapFaults::$renameFrom = SqliteFileSwap::pendingPath($this->path);

        $main = $this->database();
        try {
            self::assertSame('outgoing', $main->getDb()->querySingle('SELECT value FROM marker'));
            self::assertSame('incoming', $this->value(SqliteFileSwap::pendingPath($this->path)));
            self::assertSame([], glob($this->path . '.swap-*'));
            $this->assertSnapshotsRemainPending();
        } finally {
            $main->close();
        }
    }

    /** A first boot without a pending restore still creates its database. */
    public function testAnOrdinaryFirstBootCreatesTheDatabase(): void
    {
        foreach ([$this->path, SqliteFileSwap::pendingPath($this->path)] as $path) {
            self::assertTrue(unlink($path));
        }

        $main = $this->database();
        try {
            self::assertFileExists($this->path);
            self::assertSame(0, $main->getDb()->querySingle('PRAGMA user_version'));
        } finally {
            $main->close();
        }
    }

    /** Opens the constructor against this test's isolated database directory. */
    private function database(): MainDatabase
    {
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn(dirname($this->path));
        $config->method('getLibraryCacheSizeMb')->willReturn(1);

        return new MainDatabase(new \App\Core\Utils\SystemMonotonicClock(), $config, $this->logger);
    }

    /** Reads a preserved marker without allowing SQLite to create a file. */
    private function value(string $path): mixed
    {
        $db = new SqliteConnection($path, SQLITE3_OPEN_READONLY);
        try {
            return $db->querySingle('SELECT value FROM marker');
        } finally {
            $db->close();
        }
    }

    /** A refused restore keeps its configuration and report in their pending names. */
    private function assertSnapshotsRemainPending(): void
    {
        self::assertSame('{"libraries":[]}', file_get_contents(SqliteFileSwap::pendingConfigPath($this->path)));
        self::assertSame('{"rows":7}', file_get_contents(SqliteFileSwap::pendingReportPath($this->path)));
        self::assertFileDoesNotExist(SqliteFileSwap::applicableConfigPath($this->path));
        self::assertFileDoesNotExist(SqliteFileSwap::applicableReportPath($this->path));
    }
}
