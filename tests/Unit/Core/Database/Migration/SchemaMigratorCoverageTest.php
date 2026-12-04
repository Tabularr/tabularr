<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\MigrationLock;
use App\Core\Database\Migration\MigrationState;
use App\Core\Database\Migration\MigrationStatus;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationDatabaseSnapshot;
use Tests\Support\MigrationFailureConnection;
use Tests\Support\MigrationV81Fixture;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Pins version stamps and migration state against failures in temporary databases. */
final class SchemaMigratorCoverageTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private MigrationFailureConnection $db;
    private MigrationState $state;
    private MigrationLock $lock;

    protected function setUp(): void
    {
        $root = $this->createTemporaryDirectory('schema-migrator-coverage');
        $this->db = new MigrationFailureConnection($root . '/library.db');
        $this->state = new MigrationState($root . '/state.json');
        $this->lock = new MigrationLock($root . '/migration.lock');
    }

    protected function tearDown(): void
    {
        $this->lock->release();
        $this->db->close();
    }

    public function testANewerHeaderBlocksRequestsWithoutChangingRows(): void
    {
        $this->db->exec('CREATE TABLE sentinel (id INTEGER PRIMARY KEY, value TEXT)');
        $this->db->exec("INSERT INTO sentinel VALUES (1, NULL), (2, 'Case')");
        $this->db->exec('PRAGMA user_version = ' . (SchemaMigrator::SCHEMA_VERSION + 1));
        $before = MigrationDatabaseSnapshot::read($this->db);
        $migrator = $this->migrator();

        self::assertFalse($migrator->isPending());
        $migrator->migrate();

        $state = $this->state->read();
        self::assertSame([MigrationStatus::TooNew, SchemaMigrator::SCHEMA_VERSION + 1, SchemaMigrator::SCHEMA_VERSION + 1, SchemaMigrator::SCHEMA_VERSION], [$state->status, $state->fromVersion, $state->currentVersion, $state->targetVersion]);
        self::assertSame($before, MigrationDatabaseSnapshot::read($this->db));
    }

    public function testFailureStampsOnlyTheStepsThatHaveCommitted(): void
    {
        MigrationV81Fixture::load($this->db);
        $this->db->exec("INSERT INTO app_settings (setting_key, setting_value) VALUES ('ui.servarr_update_on_file_ops', '1')");
        $this->db->failNext('exec', 'INSERT INTO mediamanager_entries');
        $migrator = $this->migrator();
        $migrator->announcePending();
        self::assertSame([MigrationStatus::Running, 81, 'Renaming the subcleaner task ID to clean-subtitles'], [
            $this->state->read()->status, $this->state->read()->fromVersion, $this->state->read()->stepLabel,
        ]);

        $migrator->migrate();

        $state = $this->state->read();
        self::assertSame([85, MigrationStatus::Failed, 81, 85, null, 0, 'ui.media_manager_update_on_file_ops'], [
            $this->db->querySingle('PRAGMA user_version'), $state->status, $state->fromVersion, $state->currentVersion,
            $migrator->upgradeAnnouncement(), $migrator->upgradeFreedBytes(),
            $this->db->querySingle('SELECT setting_key FROM app_settings'),
        ]);
        self::assertSame(0, $this->db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE name LIKE 'mediamanager_%' OR name = 'servarr_custom_formats_v85'"));
        self::assertStringContainsString('migration_failure_probe', $state->error);
    }

    public function testRetryCompletesTheFailedStepAndTheNextBootPreservesRows(): void
    {
        $this->walkTo(94);
        $this->db->exec("INSERT INTO media_titles (id, title, title_path, status, created_at, updated_at) VALUES (1, 'Case', '/case', 'Ended', 'c', 'u')");
        // The walk creates notices before its first step, so the failed walk leaves that one
        // empty table behind and nothing else.
        $this->db->exec(CurrentSchema::noticesDdl());
        $before = MigrationDatabaseSnapshot::read($this->db);
        $this->db->failNext('exec', 'DROP TABLE media_titles');
        $migrator = $this->migrator();

        $migrator->migrate();

        self::assertSame($before, MigrationDatabaseSnapshot::read($this->db));
        $migrator->migrate();
        self::assertSame([SchemaMigrator::SCHEMA_VERSION, MigrationStatus::Idle, 'Ended', 'Database upgraded to schema version ' . SchemaMigrator::SCHEMA_VERSION . '.'], [
            $this->db->querySingle('PRAGMA user_version'), $this->state->read()->status,
            $this->db->querySingle('SELECT status FROM media_title_details WHERE media_title_id = 1'),
            $migrator->upgradeAnnouncement(),
        ]);
        $completed = MigrationDatabaseSnapshot::read($this->db);
        $this->migrator()->migrate();
        self::assertSame($completed, MigrationDatabaseSnapshot::read($this->db));
    }

    /** @return iterable<string, array{string}> */
    public static function failedFreshStatements(): iterable
    {
        yield 'the transaction cannot begin' => ['BEGIN IMMEDIATE'];
        yield 'a table cannot be made' => ['CREATE TABLE IF NOT EXISTS media_titles'];
        yield 'the version cannot be stamped' => ['PRAGMA user_version = '];
        yield 'the commit fails' => ['COMMIT'];
    }

    /** A build that fails anywhere leaves no schema and no stamp, says why, and the next call builds it. */
    #[DataProvider('failedFreshStatements')]
    public function testAFailedFreshBuildLeavesNoSchemaOrVersionStamp(string $statement): void
    {
        $this->db->failNext('exec', $statement);
        $migrator = $this->migrator();

        $migrator->migrate();

        self::assertStringContainsString('migration_failure_probe', $migrator->buildFailure()->message ?? '');
        self::assertFalse($migrator->isCurrent());
        self::assertSame([0, 0], [
            $this->db->querySingle('PRAGMA user_version'),
            $this->db->querySingle('SELECT COUNT(*) FROM sqlite_master'),
        ]);

        $migrator->migrate();

        self::assertNull($migrator->buildFailure());
        self::assertSame([SchemaMigrator::SCHEMA_VERSION, null], [$this->db->querySingle('PRAGMA user_version'), $migrator->upgradeAnnouncement()]);
    }

    public function testSiblingFailuresReportBothDiagnosticsOnTheCurrentHeader(): void
    {
        $this->db->exec('PRAGMA user_version = ' . SchemaMigrator::SCHEMA_VERSION);
        $logger = $this->createStub(LoggerInterface::class);
        $messages = [];
        $logger->method('warning')->willReturnCallback(
            static function (string $message) use (&$messages): void {
                $messages[] = $message;
            },
        );

        $this->migrator($logger, true)->migrate();

        self::assertSame(['runtime.db schema failed: runtime probe', 'cache tables failed: cache probe'], $messages);
    }

    /** Builds only the historical shape needed by the test. */
    private function walkTo(int $version): void
    {
        MigrationV81Fixture::load($this->db);
        $logger = self::createStub(LoggerInterface::class);
        $library = self::createStub(MainDatabase::class);
        $library->method('getDb')->willReturn($this->db);
        $ddl = new SchemaDdlOperations($library, $logger);
        foreach (SchemaMigrator::migrationSteps() as $step) {
            if ($step->targetVersion() > $version) {
                break;
            }
            $result = $step->apply($this->db, $ddl, $logger);
            self::assertTrue($result->isSuccess(), $result->getMessage());
        }
        $this->db->exec('PRAGMA user_version = ' . $version);
    }

    /** Sibling stubs keep all database work on the test's temporary connection. */
    private function migrator(?LoggerInterface $logger = null, bool $siblingFailure = false): SchemaMigrator
    {
        $library = self::createStub(MainDatabase::class);
        $library->method('getDb')->willReturn($this->db);
        $runtime = self::createStub(RuntimeDatabase::class);
        $runtime->method('ensureAttached')->willReturn($siblingFailure ? Result::databaseFailure('runtime probe') : Result::success());
        $cache = self::createStub(CacheSchema::class);
        $cache->method('ensure')->willReturn($siblingFailure ? Result::databaseFailure('cache probe') : Result::success());

        return new SchemaMigrator(new \App\Core\Utils\SystemMonotonicClock(), $library, $logger ?? self::createStub(LoggerInterface::class), $runtime, $cache, $this->state, $this->lock);
    }
}
