<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database;

use App\Core\Database\Migration\RuntimeSchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\WalTransitionRefusingConnection;

/**
 * The first-boot WAL race, as it reaches the ATTACHed runtime.db.
 *
 * Same mechanism as the group in
 * {@see \Tests\Unit\Core\Database\SqliteConnectionFactoryTest}: switching a brand-new
 * database into WAL needs a brief exclusive lock, SQLite does not run the busy handler
 * while taking it, so `busyTimeout()` cannot cover it and two processes opening the same
 * new file at once means one loses. On a fresh data volume the FrankenPHP workers ATTACH
 * runtime.db in the same instant.
 *
 * What is specific here is that `main` and `runtime` can disagree. The SET is
 * unqualified and reaches every attached database; the READ back is per-schema and
 * answers for `main` alone. With main already in WAL, an unqualified verification
 * would call every one of these cases a success.
 */
final class RuntimeDatabaseWalRaceTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tempDir;
    private string $mainDbPath;
    private string $taskDbPath;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('taskdb-wal');
        $this->mainDbPath = $this->tempDir . '/main.db';
        $this->taskDbPath = $this->tempDir . '/runtime.db';
    }

    protected function tearDown(): void
    {
        foreach (glob($this->tempDir . '/*') ?: [] as $file) {
            @chmod($file, 0777);
        }
    }

    /** A main connection in WAL, exactly as SqliteConnectionFactory leaves one. */
    private function openMain(int $busyTimeoutMs = 30000): SqliteConnection
    {
        $main = new SqliteConnection($this->mainDbPath);
        $main->busyTimeout($busyTimeoutMs);
        $main->exec('PRAGMA journal_mode=WAL;');
        $main->exec('CREATE TABLE IF NOT EXISTS anchor (x)');

        return $main;
    }

    private function mode(SqliteConnection $db, string $pragma): string
    {
        $value = $db->querySingle($pragma);
        self::assertTrue(is_scalar($value) || $value === null);

        return strtolower((string) (is_scalar($value) ? $value : ''));
    }

    /**
     * Hold runtime.db in the state that makes the transition fail: a rollback-mode write
     * transaction from another connection. Returned so the caller can release it.
     *
     * The schema version is stamped ABOVE anything RuntimeDatabase will ask for, before the
     * lock is taken, so `ensureAttached()` skips its DDL. Without that the version gate
     * would drive CREATE TABLE statements into a locked database and the test would be
     * measuring blocked DDL rather than the PRAGMA under examination.
     */
    private function holdTasksDbInRollbackMode(): SqliteConnection
    {
        $seed = new SqliteConnection($this->taskDbPath);
        $seed->exec('PRAGMA user_version = 999');
        $seed->close();

        $rival = new SqliteConnection($this->taskDbPath);
        $rival->busyTimeout(1000);
        $rival->exec('BEGIN IMMEDIATE');
        $rival->exec('CREATE TABLE rival (x)');

        self::assertSame('delete', $this->mode($rival, 'PRAGMA journal_mode'));

        return $rival;
    }

    /**
     * Pins the behavior the old comment asserted without checking: the statement carries
     * no schema prefix, yet it does reach the ATTACHed database. If a future SQLite made
     * the unqualified form main-only, runtime.db would silently run in rollback mode.
     */
    public function testUnqualifiedWalPragmaReachesTheAttachedDatabase(): void
    {
        $main = $this->openMain();
        $taskDb = new RuntimeDatabase(self::createStub(LoggerInterface::class), $this->tempDir);

        self::assertTrue($taskDb->ensureAttached($main)->isSuccess());

        self::assertSame('wal', $this->mode($main, 'PRAGMA "runtime".journal_mode'));
        $main->close();
    }

    /**
     *  The regression this file exists for.
     *
     * runtime.db is genuinely stuck in rollback-journal mode, which is a real durability
     * and concurrency problem, so it must be reported. The trap is that `main` is in WAL
     * throughout: the assertion on the unqualified read below is not decoration, it is
     * the exact value a schema-blind verification would have believed.
     */
    public function testRuntimeDatabaseLeftInRollbackModeIsReported(): void
    {
        $rival = $this->holdTasksDbInRollbackMode();
        // Short, so the blocked statement fails fast instead of sitting out 30 seconds.
        $main = $this->openMain(200);

        $logged = [];
        $logger = self::createStub(LoggerInterface::class);
        $logger->method('error')->willReturnCallback(
            static function (string|array $message) use (&$logged): void {
                self::assertIsString($message);
                $logged[] = $message;
            },
        );

        // A lost WAL race must not fail the attach. The schema is usable either way.
        self::assertTrue((new RuntimeDatabase($logger, $this->tempDir))->ensureAttached($main)->isSuccess());

        self::assertSame('wal', $this->mode($main, 'PRAGMA journal_mode'), 'main is WAL — an unqualified read lies here.');
        self::assertSame('delete', $this->mode($main, 'PRAGMA "runtime".journal_mode'));

        $walErrors = array_values(array_filter(
            $logged,
            static fn(string $m): bool => str_contains($m, 'journal_mode=WAL'),
        ));
        self::assertCount(1, $walErrors, 'Everything logged: ' . implode(' | ', $logged));
        self::assertStringContainsString('runtime', $walErrors[0]);
        self::assertStringContainsString('is not in WAL', $walErrors[0]);

        $main->close();
        $rival->exec('ROLLBACK');
        $rival->close();
    }

    /**
     * The harmless case, and the one that used to log an ERROR on every fresh install:
     * the statement failed because another process was mid-transition, but that process
     * won and its header write left runtime.db in WAL. Nothing to report.
     */
    public function testLosingTheRaceOnAnAlreadyWalRuntimeDbIsNotAnError(): void
    {
        // Establish runtime.db in WAL the way the winning process would have.
        $winner = new SqliteConnection($this->taskDbPath);
        $winner->exec('PRAGMA journal_mode=WAL;');
        $winner->exec('CREATE TABLE IF NOT EXISTS seed (x)');
        $winner->exec('PRAGMA user_version = ' . RuntimeSchemaMigrator::SCHEMA_VERSION);
        $winner->close();

        $main = new WalTransitionRefusingConnection($this->mainDbPath);
        $main->busyTimeout(1000);
        $main->exec('CREATE TABLE IF NOT EXISTS anchor (x)');

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('error');

        self::assertTrue((new RuntimeDatabase($logger, $this->tempDir))->ensureAttached($main)->isSuccess());

        self::assertSame(
            'wal',
            $this->mode($main, 'PRAGMA "runtime".journal_mode'),
            'The winner put runtime.db in WAL; the loser reads that header.',
        );
        self::assertGreaterThan(1, $main->walAttempts, 'The transition is retried before being judged.');

        $main->close();
    }
}
