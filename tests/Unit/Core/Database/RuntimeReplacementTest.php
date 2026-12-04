<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Models\LogLevel;
use App\Core\Utils\SystemMonotonicClock;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\MigrationStates;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Runtime file replacement heals the existing connection at its next boundary. */
final class RuntimeReplacementTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private MainDatabase $main;
    private RuntimeDatabase $runtime;
    private SpyLogger $logger;
    private SqliteRunnerFactory $runners;
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = $this->createTemporaryDirectory('runtime-replacement');
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->dir);
        $this->logger = new SpyLogger();
        $this->runners = new SqliteRunnerFactory();
        $this->main = new MainDatabase(new SystemMonotonicClock(), $config, $this->logger, sqliteRunnerFactory: $this->runners);
        $this->runtime = new RuntimeDatabase($this->logger, $this->dir);
        $migrator = new SchemaMigrator(
            new SystemMonotonicClock(),
            $this->main,
            $this->logger,
            $this->runtime,
            new CacheSchema($this->logger),
            MigrationStates::temporary(),
            MigrationStates::temporaryLock(),
        );
        $migrator->migrate();
    }

    protected function tearDown(): void
    {
        $this->main->close();
        parent::tearDown();
    }

    public function testReplacementIsReadThroughTheExistingConnectionAtTheBoundary(): void
    {
        $db = $this->main->getDb();
        $runner = $this->runners->createStatementRunner($db, $this->logger);
        $before = $runner->fetchOne('SELECT COUNT(*) AS n FROM runtime.events', [], 'runtime events');
        self::assertTrue($before->isSuccess());
        $this->removeOpenRuntime();
        $incoming = new SqliteConnection(':memory:');
        $replacement = (new RuntimeDatabase($this->logger, $this->dir))->ensureAttached($incoming);
        self::assertTrue($replacement->isSuccess(), $replacement->getMessage());
        $incoming->exec('CREATE TABLE runtime.replacement_marker (value INTEGER)');
        $incoming->exec('INSERT INTO runtime.replacement_marker VALUES (287)');
        $incoming->close();

        self::assertTrue($this->main->reopenIfReplaced());
        self::assertSame(287, $db->querySingle('SELECT value FROM runtime.replacement_marker'));
        self::assertSame($db, $this->main->getDb());
        $after = $runner->fetchOne('SELECT COUNT(*) AS n FROM runtime.events', [], 'runtime events');
        self::assertTrue($after->isSuccess(), $after->getMessage());
        self::assertFalse($this->main->reopenIfReplaced());
        self::assertCount(1, array_filter($this->logger->entries, static fn(array $e): bool => $e['level'] === LogLevel::Warning));
    }

    public function testDeletedRuntimeIsRebuiltWithItsTables(): void
    {
        $this->removeOpenRuntime();

        self::assertTrue($this->main->reopenIfReplaced());
        self::assertSame(0, $this->main->getDb()->querySingle('SELECT COUNT(*) FROM runtime.events'));
        self::assertFalse($this->main->runtimeAttachmentFailed());
        self::assertFalse($this->main->reopenIfReplaced());
    }

    public function testUnchangedRuntimeKeepsItsConnectionAndTempTables(): void
    {
        $db = $this->main->getDb();
        $db->exec('CREATE TEMP TABLE kept_filter (id INTEGER)');
        $db->exec('INSERT INTO kept_filter VALUES (287)');

        self::assertFalse($this->main->reopenIfReplaced());
        self::assertSame(287, $db->querySingle('SELECT id FROM kept_filter'));
        self::assertSame([], array_filter($this->logger->entries, static fn(array $e): bool => $e['level'] === LogLevel::Warning));
    }

    public function testUnknownInodeNeverProvesThatTheAttachmentIsCurrent(): void
    {
        $unknown = new class ($this->logger, $this->dir) extends RuntimeDatabase {
            protected function fileIdentity(): ?array
            {
                return null;
            }
        };
        $attached = $unknown->ensureAttached($this->main->getDb());
        self::assertTrue($attached->isSuccess());
        $migrator = new SchemaMigrator(
            new SystemMonotonicClock(),
            $this->main,
            $this->logger,
            $unknown,
            new CacheSchema($this->logger),
            MigrationStates::temporary(),
            MigrationStates::temporaryLock(),
        );
        $migrator->migrate();

        self::assertTrue($this->main->reopenIfReplaced());
        self::assertFalse($this->main->runtimeAttachmentFailed());
    }

    public function testFailedFreshBuildRemainsUnreadyAndRetriesAtTheNextBoundary(): void
    {
        $dir = $this->createTemporaryDirectory('runtime-failed-build');
        $db = new class (':memory:') extends SqliteConnection {
            public bool $refuseBuild = true;

            public function exec(string $query): bool
            {
                return $this->refuseBuild && $query === 'BEGIN IMMEDIATE' ? false : parent::exec($query);
            }
        };
        $runtime = new RuntimeDatabase($this->logger, $dir);
        $first = $runtime->ensureAttached($db);
        self::assertTrue($first->isFailure(), $first->getMessage());
        self::assertTrue($runtime->attachmentFailed($db));
        $db->refuseBuild = false;

        $retry = $runtime->reopenIfReplaced($db);
        self::assertTrue($retry->isSuccess(), $retry->getMessage());
        self::assertTrue($retry->getValue());
        self::assertSame(0, $db->querySingle('SELECT COUNT(*) FROM runtime.events'));
        self::assertFalse($runtime->attachmentFailed($db));
        $db->close();
    }

    /** Windows releases SQLite's handle before the same boundary recovery is exercised. */
    private function removeOpenRuntime(): void
    {
        $path = $this->runtime->getDatabasePath();
        if (!@unlink($path)) {
            self::assertTrue($this->main->getDb()->exec('DETACH DATABASE runtime'));
            self::assertTrue(unlink($path));
        }
        foreach (['-wal', '-shm'] as $suffix) {
            if (is_file($path . $suffix)) {
                self::assertTrue(unlink($path . $suffix));
            }
        }
    }
}
