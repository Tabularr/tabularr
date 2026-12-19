<?php

declare(strict_types=1);

namespace Tests\Integration\Core\Database\Migration;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\MigrationState;
use App\Core\Database\Migration\MigrationStatus;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\Migration\Steps\V82CleanSubtitlesTaskId;
use App\Core\Database\Migration\Steps\V83StagedOutputs;
use App\Core\Database\Migration\Steps\V84StagedOutputReviewReason;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\ProcessEnvironment;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\MigrationStates;
use Tests\Support\MigrationV81Fixture;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * What `migrate()` records and who it talks to on each of its exits. The runner's
 * half of the schema gate, as opposed to the DDL each step performs.
 *
 * A step that fails leaves `user_version` where the last successful step put it, records
 * a `failed` state naming that step, and still attaches the sibling databases so the app
 * can read its own status. A database already at `SCHEMA_VERSION` still does the
 * per-connection work, because ATTACH is a property of the connection and not of the
 * schema. The forward walks start from {@see MigrationV81Fixture}, a real v81 schema.
 *
 * Every method call on those exits was a `MethodCallRemoval` mutant nobody held
 * (`:289`, `:290`, `:381`, `:395`, `:492`, `:499`, `:512`–`:515`).
 */
final class SchemaMigratorRunnerStateTest extends TestCase
{
    use AssertsResults;
    use CreatesTemporaryDirectories;

    private string $tempDir;
    private MainDatabase $library;
    private SqliteConnection $db;
    private MigrationState $state;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('migrator-state');
        $this->library = $this->createMainDatabase();
        $this->db = $this->library->getDb();
        $this->state = MigrationStates::temporary();
    }

    protected function tearDown(): void
    {
        $this->library->close();
    }

    /**
     * The already-current fast path still ATTACHes runtime.db and ensures the cache
     * tables, on every boot.
     *
     * The gate short-circuits the schema work by design (`testSecondMigrateSkipsDdlWhen
     * VersionIsCurrent` proves that), but ATTACH is per-CONNECTION, not per-database: a
     * long-lived FrankenPHP worker and every task-worker subprocess open their own
     * connection and reach here with the header already current. Skipping the attach
     * there leaves `runtime.job_logs` unresolvable for the whole process, and the memory
     * note for it is blunt: a lost ATTACH reads as "no such table", not as a gate.
     */
    public function testAnAlreadyCurrentDatabaseStillAttachesItsSiblingsOnEveryBoot(): void
    {
        $this->createMigrator()->migrate();
        self::assertSame(SchemaMigrator::SCHEMA_VERSION, $this->userVersion(), 'precondition: the first run stamps the header');

        $runtimeDatabase = $this->createMock(RuntimeDatabase::class);
        $runtimeDatabase->expects(self::once())
            ->method('ensureAttached')
            ->willReturn(Result::success('attached.', LogLevel::Debug)->withCategory('RuntimeDatabase'));
        $cacheSchema = $this->createMock(CacheSchema::class);
        $cacheSchema->expects(self::once())
            ->method('ensure')
            ->willReturn(Result::success('ensured.', LogLevel::Debug)->withCategory('CacheSchema'));

        $this->createMigrator($runtimeDatabase, $cacheSchema)->migrate();
    }

    /**
     * A `running` or `failed` record left over from a previous boot is retired once the
     * database is demonstrably current.
     *
     * The record is what the kernel gate reads to hold every request behind the
     * "Updating the database" page. A run interrupted between `markRunning()` and
     * `markComplete()`, a crash, a container restart, leaves that record behind, and
     * without this sweep the app serves the gate forever for a migration that already
     * finished. Both blocking statuses take the same exit.
     */
    public function testAnAlreadyCurrentDatabaseRetiresAStaleBlockingRecord(): void
    {
        $this->createMigrator()->migrate();

        foreach ([MigrationStatus::Running, MigrationStatus::Failed] as $stale) {
            self::assertSucceeded($stale === MigrationStatus::Running
                ? $this->state->markRunning(20, SchemaMigrator::SCHEMA_VERSION, 'interrupted')
                : $this->state->markFailed(20, 21, SchemaMigrator::SCHEMA_VERSION, 'some step', 'boom'));
            self::assertTrue($this->state->read()->status->blocksRequests(), 'precondition: ' . $stale->value . ' blocks');

            $this->createMigrator()->migrate();

            $snapshot = $this->state->read();
            self::assertSame(MigrationStatus::Idle, $snapshot->status, 'a current database must not stay gated');
            self::assertFalse($snapshot->status->blocksRequests());
            self::assertSame(SchemaMigrator::SCHEMA_VERSION, $snapshot->currentVersion);
        }
    }

    /** An older executable must leave a database created by a newer build untouched. */
    public function testANewerDatabaseSchemaIsRecordedAsIncompatibleAndLeftUnchanged(): void
    {
        $this->createMigrator()->migrate();
        $newerVersion = SchemaMigrator::SCHEMA_VERSION + 1;
        self::assertTrue($this->db->exec('PRAGMA user_version = ' . $newerVersion));

        $runtimeDatabase = $this->createMock(RuntimeDatabase::class);
        $runtimeDatabase->expects(self::never())->method('ensureAttached');
        $cacheSchema = $this->createMock(CacheSchema::class);
        $cacheSchema->expects(self::never())->method('ensure');

        $migrator = $this->createMigrator($runtimeDatabase, $cacheSchema);
        self::assertFalse($migrator->isPending(), 'No step runs, so the web tier refuses it inline.');

        $migrator->migrate();

        self::assertSame($newerVersion, $this->userVersion(), 'An unsupported newer database must never be stamped backwards.');

        $snapshot = $this->state->read();
        self::assertSame(MigrationStatus::TooNew, $snapshot->status);
        self::assertSame($newerVersion, $snapshot->currentVersion);
        self::assertSame(SchemaMigrator::SCHEMA_VERSION, $snapshot->targetVersion);
        self::assertSame(['', '', 0], [$snapshot->stepLabel, $snapshot->error, $snapshot->stepsTotal()], 'No step ran, so none failed.');
        self::assertStringContainsString('or install the newer version again', (string) $migrator->refusal());
    }

    public function testARealCliBootStopsBeforeTouchingANewerDatabase(): void
    {
        $this->createMigrator()->migrate();
        $dataRoot = $this->createTemporaryDirectory('newer-schema-cli');
        $databaseDirectory = $dataRoot . '/databases';
        mkdir($databaseDirectory);
        $databasePath = $databaseDirectory . '/tabularr.db';
        // SqliteConnection has no backup(), and VACUUM INTO writes the same schema and user_version.
        $into = $this->db->prepare('VACUUM INTO :path');
        self::assertNotFalse($into);
        $into->bindValue(':path', $databasePath, SQLITE3_TEXT);
        self::assertNotFalse($into->execute());
        $into->close();
        $copy = new SqliteConnection($databasePath);
        self::assertNotFalse($copy->exec('PRAGMA journal_mode = WAL'));
        self::assertTrue($copy->exec('CREATE TABLE cli_write_audit (table_name TEXT NOT NULL, operation TEXT NOT NULL)'));
        $virtualTables = $copy->query("SELECT name FROM sqlite_master WHERE type = 'table' AND sql LIKE 'CREATE VIRTUAL TABLE%'");
        self::assertNotFalse($virtualTables);
        $virtualPrefixes = [];
        while (($row = $virtualTables->fetchArray(SQLITE3_ASSOC)) !== false) {
            $name = $row['name'] ?? null;
            if (!is_string($name)) {
                self::fail('sqlite_master returned a virtual table without a string name.');
            }
            $virtualPrefixes[] = $name . '_';
        }
        $virtualTables->finalize();

        $tables = $copy->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' AND name <> 'cli_write_audit'");
        self::assertNotFalse($tables);
        $tableNames = [];
        while (($row = $tables->fetchArray(SQLITE3_ASSOC)) !== false) {
            $table = $row['name'] ?? null;
            if (!is_string($table)) {
                self::fail('sqlite_master returned a table without a string name.');
            }
            if (array_any(
                $virtualPrefixes,
                static fn(string $prefix): bool => $table . '_' === $prefix || str_starts_with($table, $prefix),
            )) {
                continue;
            }
            $tableNames[] = $table;
        }
        $tables->finalize();
        foreach ($tableNames as $table) {
            $identifier = '"' . str_replace('"', '""', $table) . '"';
            $triggerStem = preg_replace('/[^a-z0-9_]+/i', '_', $table);
            self::assertIsString($triggerStem);
            foreach (['INSERT', 'UPDATE', 'DELETE'] as $operation) {
                $trigger = 'cli_audit_' . strtolower($operation) . '_' . $triggerStem;
                $created = $copy->exec(sprintf(
                    "CREATE TRIGGER \"%s\" AFTER %s ON %s BEGIN INSERT INTO cli_write_audit VALUES ('%s', '%s'); END",
                    $trigger,
                    $operation,
                    $identifier,
                    str_replace("'", "''", $table),
                    strtolower($operation),
                ));
                if (!$created) {
                    self::fail($table . ' ' . $operation . ': ' . $copy->lastErrorMsg());
                }
            }
        }
        self::assertTrue($copy->exec('PRAGMA user_version = ' . (SchemaMigrator::SCHEMA_VERSION + 1)));
        $copy->close();

        $template = (string) file_get_contents(dirname(__DIR__, 5) . '/src/Config/.config.json.template');
        $config = json_decode(
            str_starts_with($template, "\xEF\xBB\xBF") ? substr($template, 3) : $template,
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        self::assertIsArray($config);
        self::assertIsArray($config['global_config']);
        $config['global_config']['db_dir'] = $databaseDirectory;
        file_put_contents($dataRoot . '/config.json', json_encode($config, JSON_THROW_ON_ERROR));
        $environment = ProcessEnvironment::forChild([
            'TABULARR_DATA_DIR' => $dataRoot,
            'TABULARR_DB_PATH' => '',
        ]);
        self::assertTrue($environment->isSuccess(), $environment->getMessage());
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__, 5) . '/bin/run.php', '--list'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            $environment->getValue(),
        );
        self::assertIsResource($process);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        self::assertSame(1, $exitCode, (string) $stdout . (string) $stderr);
        self::assertStringContainsString('or install the newer version again', (string) $stdout . (string) $stderr);
        $after = new SqliteConnection($databasePath, SQLITE3_OPEN_READONLY);
        self::assertSame(0, $after->querySingle('SELECT COUNT(*) FROM cli_write_audit'), 'CLI boot must not touch a table in a newer database.');
        $after->close();
    }

    /**
     * A command run against a database below the floor exits 1 with the refusal, before
     * anything reads a table the old schema lacks.
     */
    public function testARealCliBootStopsAtADatabaseBelowTheFloor(): void
    {
        $dataRoot = $this->createTemporaryDirectory('too-old-cli');
        mkdir($dataRoot . '/databases');
        $databasePath = $dataRoot . '/databases/tabularr.db';
        $old = new SqliteConnection($databasePath);
        MigrationV81Fixture::load($old);
        self::assertTrue($old->exec('PRAGMA user_version = ' . (SchemaMigrator::MIN_SUPPORTED_VERSION - 1)));
        $old->close();

        $template = (string) file_get_contents(dirname(__DIR__, 5) . '/src/Config/.config.json.template');
        $config = json_decode(
            str_starts_with($template, "\xEF\xBB\xBF") ? substr($template, 3) : $template,
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        self::assertIsArray($config);
        self::assertIsArray($config['global_config']);
        $config['global_config']['db_dir'] = $dataRoot . '/databases';
        file_put_contents($dataRoot . '/config.json', json_encode($config, JSON_THROW_ON_ERROR));
        $environment = ProcessEnvironment::forChild(['TABULARR_DATA_DIR' => $dataRoot, 'TABULARR_DB_PATH' => '']);
        self::assertTrue($environment->isSuccess(), $environment->getMessage());
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__, 5) . '/bin/run.php', '--list'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            $environment->getValue(),
        );
        self::assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        self::assertSame(1, proc_close($process), $output);
        self::assertStringContainsString(
            sprintf('the oldest schema this release updates is v%d', SchemaMigrator::MIN_SUPPORTED_VERSION),
            $output,
        );
        $logs = glob($dataRoot . '/*/app.log') ?: [];
        self::assertCount(1, $logs, 'The command wrote its app.log.');
        $log = (string) file_get_contents($logs[0]);
        self::assertStringContainsString('the oldest schema this release updates', $log);
        self::assertStringNotContainsString('no such', $output . $log, 'Nothing read a table of the old database.');
        $after = new SqliteConnection($databasePath, SQLITE3_OPEN_READONLY);
        self::assertSame(SchemaMigrator::MIN_SUPPORTED_VERSION - 1, (int) $after->querySingle('PRAGMA user_version'));
        $after->close();
    }

    /**
     * A step that fails part-way leaves the header where the last successful step put it,
     * records the failure naming that step, and still attaches the siblings.
     *
     * It is driven through `migrate()` rather than by calling the step directly, because
     * the runner is what decides not to stamp and what has to leave a record behind.
     * Without the record the app carried on and produced unexplained 500s from whatever
     * touched a column the failed step never added.
     */
    public function testAFailedStepLeavesTheHeaderUnstampedAndRecordsWhichStepFailed(): void
    {
        $this->seedV81Fixture();
        // V82 renames the old task id in `jobs`. A trigger that refuses the update fails it.
        self::assertTrue($this->db->exec("INSERT INTO jobs (task_id) VALUES ('" . V82CleanSubtitlesTaskId::OLD_ID . "')"));
        self::assertTrue($this->db->exec(
            "CREATE TRIGGER refuse_job_update BEFORE UPDATE ON jobs BEGIN SELECT RAISE(ABORT, 'refused'); END",
        ));

        $runtimeDatabase = $this->createMock(RuntimeDatabase::class);
        $runtimeDatabase->expects(self::once())
            ->method('ensureAttached')
            ->willReturn(Result::success('attached.', LogLevel::Debug)->withCategory('RuntimeDatabase'));
        $cacheSchema = $this->createMock(CacheSchema::class);
        $cacheSchema->expects(self::once())
            ->method('ensure')
            ->willReturn(Result::success('ensured.', LogLevel::Debug)->withCategory('CacheSchema'));

        $this->createMigrator($runtimeDatabase, $cacheSchema)->migrate();

        self::assertSame(MigrationV81Fixture::VERSION, $this->userVersion(), 'A failed step must not stamp the header.');

        $snapshot = $this->state->read();
        self::assertSame(MigrationStatus::Failed, $snapshot->status);
        self::assertSame(MigrationV81Fixture::VERSION, $snapshot->fromVersion);
        self::assertSame(MigrationV81Fixture::VERSION, $snapshot->currentVersion, 'The database is still at the last version a step completed.');
        self::assertSame(SchemaMigrator::SCHEMA_VERSION, $snapshot->targetVersion);
        self::assertSame((new V82CleanSubtitlesTaskId())->describe(), $snapshot->stepLabel, 'The record names the step that failed.');
        self::assertNotSame('', $snapshot->error, 'The step\'s own message is what the status page shows.');
    }

    /**
     * A step that fails on every try stops the update after its tries, so nothing starts it again
     * for good, and the record keeps the step, the reason, and the version that last opened the
     * database. A stopped update stays stopped until Try Again, and Try Again starts the tries over.
     * The web tier announces each start before it hands the update to the runner, as it does on an
     * install, which records the update as running and must not lose why the last try failed.
     */
    public function testAStepThatFailsOnEveryTryStopsTheUpdateUntilTryAgain(): void
    {
        $this->seedV81Fixture();
        self::assertTrue($this->db->exec("INSERT INTO app_settings (setting_key, setting_value) VALUES ('app.last_seen_version', '0.2.0-beta')"));
        self::assertTrue($this->db->exec("INSERT INTO jobs (task_id) VALUES ('" . V82CleanSubtitlesTaskId::OLD_ID . "')"));
        self::assertTrue($this->db->exec("CREATE TRIGGER refuse_job_update BEFORE UPDATE ON jobs BEGIN SELECT RAISE(ABORT, 'refused'); END"));

        for ($try = 1; $try <= SettingsRegistry::MIGRATION_TRIES; $try++) {
            $this->createMigrator()->announcePending();
            $this->createMigrator()->migrate();
            $snapshot = $this->state->read();
            self::assertSame(MigrationStatus::Failed, $snapshot->status, 'Try ' . $try . ' fails and waits for the next.');
            self::assertSame($try, $snapshot->tries);
            self::assertSame('0.2.0-beta', $snapshot->previousVersion, 'The version to go back to is the one that last opened the database.');
        }

        $this->createMigrator()->announcePending();
        self::assertSame(MigrationStatus::Running, $this->state->read()->status);
        $this->createMigrator()->migrate();
        $stopped = $this->state->read();
        self::assertSame(MigrationStatus::Stopped, $stopped->status, 'A try past the bound stops the update.');
        self::assertSame((new V82CleanSubtitlesTaskId())->describe(), $stopped->stepLabel);
        self::assertStringContainsString('refused', $stopped->error, 'The reason the last try gave is kept.');
        self::assertSame('0.2.0-beta', $stopped->previousVersion);
        self::assertSame(MigrationV81Fixture::VERSION, $this->userVersion());

        $this->createMigrator()->migrate();
        self::assertSame(MigrationStatus::Stopped, $this->state->read()->status, 'A stopped update does not start again by itself.');

        self::assertTrue($this->db->exec('DROP TRIGGER refuse_job_update'));
        self::assertTrue($this->state->tryAgain(), 'Try Again starts the tries of a stopped update over.');
        self::assertSame(0, $this->state->read()->tries);
        $this->createMigrator()->migrate();
        self::assertSame(MigrationStatus::Idle, $this->state->read()->status, 'With the cause removed, the update finishes.');
        self::assertSame(SchemaMigrator::SCHEMA_VERSION, $this->userVersion());
    }

    /**
     * A try that ended without a word, as a process the system killed or one PHP stopped before
     * this record existed, leaves the update recorded as running, and it counts as a try, so such
     * tries stop too.
     */
    public function testTriesThatEndedWithoutAWordStopTheUpdateToo(): void
    {
        $this->seedV81Fixture();
        self::assertSucceeded($this->state->markRunning(MigrationV81Fixture::VERSION, SchemaMigrator::SCHEMA_VERSION, 'Some step', tries: SettingsRegistry::MIGRATION_TRIES, previousVersion: '0.2.0-beta'));

        $this->createMigrator()->migrate();

        $stopped = $this->state->read();
        self::assertSame(MigrationStatus::Stopped, $stopped->status);
        self::assertSame(MigrationV81Fixture::VERSION, $this->userVersion(), 'No step ran.');
        self::assertStringContainsString('ended without a word', $stopped->error);
    }

    /**
     * A step that finished is progress, so a try that stops at the next step starts its count
     * there afresh rather than adding to the tries of an earlier step.
     */
    public function testATryThatGetsFurtherStartsItsCountAgain(): void
    {
        $this->seedV81Fixture();
        self::assertSucceeded($this->state->markRunning(MigrationV81Fixture::VERSION - 1, SchemaMigrator::SCHEMA_VERSION, 'An earlier step', tries: SettingsRegistry::MIGRATION_TRIES));

        $this->createMigrator()->migrate();

        self::assertSame(MigrationStatus::Idle, $this->state->read()->status);
        self::assertSame(SchemaMigrator::SCHEMA_VERSION, $this->userVersion());
    }

    /**
     * A step whose column SQLite refuses to add fails, though the step itself reports success, and
     * the header stays at the version before it. V84 adds one column and runs nothing after it, so
     * without the runner's check it would be stamped with the column missing for good.
     */
    public function testAStepWhoseColumnIsNotAddedFailsAndIsNotStamped(): void
    {
        $this->seedV81Fixture();
        // V83 creates `staged_outputs` only where it is missing. A generated column of the name
        // is one `PRAGMA table_info` does not list and SQLite refuses to add again, which stands in
        // for a lock held past the busy timeout.
        self::assertTrue($this->db->exec(str_replace(
            'staged_at     TEXT    NOT NULL,',
            "staged_at     TEXT    NOT NULL,\n    review_reason TEXT GENERATED ALWAYS AS (NULL) VIRTUAL,",
            V83StagedOutputs::ddl(),
        )));

        $this->createMigrator()->migrate();

        self::assertSame(83, $this->userVersion(), 'The step before is stamped, and the one whose column is missing is not.');
        $snapshot = $this->state->read();
        self::assertSame(MigrationStatus::Failed, $snapshot->status);
        self::assertSame((new V84StagedOutputReviewReason())->describe(), $snapshot->stepLabel);
        self::assertStringContainsString('staged_outputs.review_reason', $snapshot->error);
    }

    /**
     * A completed forward walk stamps the header, records `complete`, and announces the
     * upgrade exactly once.
     *
     * The announcement is how the composition root turns a schema bump into a user-facing
     * event, and it is set only on this exit. A fresh build is an installation, not an
     * upgrade. Dropping the `return` that ends the forward branch (`:361`) takes the run
     * on into the "too old to migrate" error instead, which records a `failed` state for
     * a migration that just succeeded.
     */
    public function testACompletedForwardWalkStampsRecordsAndAnnouncesTheUpgrade(): void
    {
        $this->seedV81Fixture();

        $migrator = $this->createMigrator();
        $migrator->migrate();

        self::assertSame(SchemaMigrator::SCHEMA_VERSION, $this->userVersion());
        self::assertSame(
            'Database upgraded to schema version ' . SchemaMigrator::SCHEMA_VERSION . '.',
            $migrator->upgradeAnnouncement(),
        );

        $snapshot = $this->state->read();
        self::assertSame(MigrationStatus::Idle, $snapshot->status, 'markComplete() records Idle — the only status that does not gate.');
        self::assertSame(SchemaMigrator::SCHEMA_VERSION, $snapshot->currentVersion);
        self::assertSame('', $snapshot->error);
    }

    /** A fresh build is an installation: it stamps and completes, but announces nothing. */
    public function testAFreshBuildCompletesWithoutAnnouncingAnUpgrade(): void
    {
        $migrator = $this->createMigrator();
        $migrator->migrate();

        self::assertSame(SchemaMigrator::SCHEMA_VERSION, $this->userVersion());
        self::assertNull($migrator->upgradeAnnouncement(), 'There is nobody a fresh install would be news to.');
        self::assertSame(0, $migrator->upgradeFreedBytes(), 'A file built to the current shape has nothing to reclaim.');
        self::assertSame(MigrationStatus::Idle, $this->state->read()->status);
    }

    /**
     * A step that drops a table reports what it left in the file, so the boot can bring the
     * weekly Optimize Databases forward.
     *
     * SQLite keeps those pages: the file does not shrink by a byte and only a `VACUUM` gives
     * them back. A table rebuild left 1.46 GB that way on the reference library, and a user
     * watching the size cannot tell that from a leak. The table dropped here is
     * `servarr_titles`, which V86 rebuilds as `mediamanager_titles`, filled wide enough that
     * the drop is worth measuring.
     */
    public function testAForwardWalkReportsTheFreeSpaceItsDropsLeftInTheFile(): void
    {
        $this->seedV81Fixture();
        $this->seedARetiredTableWorthDropping();
        $sizeBefore = (int) filesize($this->library->getDatabasePath());

        $migrator = $this->createMigrator();
        $migrator->migrate();

        self::assertSame(SchemaMigrator::SCHEMA_VERSION, $this->userVersion(), 'precondition: the walk completed');
        self::assertGreaterThan(0, $migrator->upgradeFreedBytes());
        self::assertSame(
            (int) $this->db->querySingle('PRAGMA freelist_count') * (int) $this->db->querySingle('PRAGMA page_size'),
            $migrator->upgradeFreedBytes(),
            'The database started with an empty freelist, so the delta is the whole of it.',
        );
        self::assertGreaterThanOrEqual($sizeBefore, (int) filesize($this->library->getDatabasePath()), 'The drop returns nothing to the disk.');
    }

    /**
     * An ordinary walk frees a rounding error, so it never brings a whole-file VACUUM
     * forward.
     *
     * A walk from the floor on a small fixture leaves a few pages behind, which is why the
     * figure is compared against a threshold rather than against zero. A step that rebuilds
     * a table frees something on every install, and reacting to that would put an exclusive
     * lock on the database after every upgrade for no gain.
     */
    public function testAnOrdinaryForwardWalkFreesFarTooLittleToActOn(): void
    {
        $this->seedV81Fixture();

        $migrator = $this->createMigrator();
        $migrator->migrate();

        self::assertNotNull($migrator->upgradeAnnouncement(), 'precondition: this is a forward walk');
        self::assertLessThan(SettingsRegistry::MIGRATION_OPTIMIZE_EXPEDITE_MIN_BYTES, $migrator->upgradeFreedBytes());
    }

    /**
     * Fills `servarr_titles`, which V86 rebuilds, wide enough that dropping it frees many pages.
     *
     * Each row is over half a page, so SQLite gives it a page of its own and the drop puts
     * every one of them on the freelist. The tables and indexes later steps add take some of them again.
     */
    private function seedARetiredTableWorthDropping(): void
    {
        $now = '2026-09-26 00:00:00';
        $wide = str_repeat('x', 3000);
        $this->db->exec('BEGIN');
        $this->db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'radarr-main', 'Radarr', 'radarr')");
        for ($i = 1; $i <= 400; $i++) {
            $this->db->exec("INSERT INTO media_titles (id, title_path, created_at, updated_at) VALUES ({$i}, '/movies/{$i}', '{$now}', '{$now}')");
            $this->db->exec("INSERT INTO servarr_titles (media_title_id, connection_id, summary, created_at, updated_at) VALUES ({$i}, 1, '{$wide}', '{$now}', '{$now}')");
        }
        $this->db->exec('COMMIT');

        self::assertSame(400, (int) $this->db->querySingle('SELECT COUNT(*) FROM servarr_titles'), 'precondition: the rows are in');
        self::assertSame(0, (int) $this->db->querySingle('PRAGMA freelist_count'), 'precondition: nothing is free before the walk');
    }

    /**
     * A populated database below the supported floor is recorded as too old, and left alone.
     *
     * `SchemaMigratorTest::testAZeroStampedPopulatedDatabaseHitsTheTooOldFloor` covers the "left
     * alone" half. The record is what the web tier gates on. Nothing is attached, because
     * runtime.db's own steps read main-database tables the old schema lacks, and the migrator
     * logs nothing at warning or above, because Bootstrap reports the refusal once per launch.
     */
    public function testADatabaseBelowTheFloorIsRecordedAsTooOldAndAttachesNothing(): void
    {
        $floor = (new \ReflectionClass(SchemaMigrator::class))->getConstant('MIN_SUPPORTED_VERSION');
        self::assertIsInt($floor);
        $this->db->exec('CREATE TABLE media_episodes (id INTEGER PRIMARY KEY)');
        self::assertTrue($this->db->exec('PRAGMA user_version = ' . ($floor - 1)));

        $runtimeDatabase = $this->createMock(RuntimeDatabase::class);
        $runtimeDatabase->expects(self::never())->method('ensureAttached');
        $cacheSchema = $this->createMock(CacheSchema::class);
        $cacheSchema->expects(self::never())->method('ensure');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('warning');
        $logger->expects(self::never())->method('error');

        $migrator = $this->createMigrator($runtimeDatabase, $cacheSchema, $logger);
        $migrator->migrate();

        self::assertSame($floor - 1, $this->userVersion(), 'A too-old database is never stamped.');

        $snapshot = $this->state->read();
        self::assertSame(MigrationStatus::TooOld, $snapshot->status);
        self::assertTrue($snapshot->status->blocksRequests());
        self::assertTrue($snapshot->status->needsAction());
        self::assertSame([$floor - 1, $floor - 1, SchemaMigrator::SCHEMA_VERSION, $floor], [
            $snapshot->fromVersion,
            $snapshot->currentVersion,
            $snapshot->targetVersion,
            $snapshot->oldestVersion,
        ]);
        self::assertSame(['', '', 0], [$snapshot->stepLabel, $snapshot->error, $snapshot->stepsTotal()], 'No step ran, so none failed.');

        $refusal = $migrator->refusal();
        self::assertNotNull($refusal);
        self::assertStringContainsString(sprintf('schema v%d', $floor - 1), $refusal);
        self::assertStringContainsString(sprintf('oldest schema this release updates is v%d', $floor), $refusal);
        self::assertStringContainsString(sprintf('Restore a backup taken at v%d or later', $floor), $refusal);
        self::assertStringContainsString($this->library->getDatabasePath(), $refusal, 'The log line names the file to move aside.');
        self::assertStringNotContainsString('fail', $refusal);
    }

    /** A fresh or current database leaves the refusal unset, and a newer one carries its own. */
    public function testOnlyADatabaseBelowTheFloorCarriesARefusal(): void
    {
        $fresh = $this->createMigrator();
        $fresh->migrate();
        self::assertNull($fresh->refusal(), 'a fresh build');

        $current = $this->createMigrator();
        $current->migrate();
        self::assertNull($current->refusal(), 'an already current database');

        self::assertTrue($this->db->exec('PRAGMA user_version = ' . (SchemaMigrator::SCHEMA_VERSION + 1)));
        $newer = $this->createMigrator();
        $newer->migrate();
        self::assertNotNull($newer->refusal(), 'a newer database');
        self::assertSame(MigrationStatus::TooNew, $this->state->read()->status);
    }

    /** A real v81 schema, the migration floor. */
    private function seedV81Fixture(): void
    {
        MigrationV81Fixture::load($this->db);
    }

    private function userVersion(): int
    {
        return (int) $this->db->querySingle('PRAGMA user_version');
    }

    private function createMigrator(
        ?RuntimeDatabase $runtimeDatabase = null,
        ?CacheSchema $cacheSchema = null,
        ?LoggerInterface $logger = null,
    ): SchemaMigrator {
        if ($runtimeDatabase === null) {
            $runtimeDatabase = self::createStub(RuntimeDatabase::class);
            $runtimeDatabase->method('ensureAttached')
                ->willReturn(Result::success('attached.', LogLevel::Debug)->withCategory('RuntimeDatabase'));
        }
        if ($cacheSchema === null) {
            $cacheSchema = self::createStub(CacheSchema::class);
            $cacheSchema->method('ensure')
                ->willReturn(Result::success('ensured.', LogLevel::Debug)->withCategory('CacheSchema'));
        }

        return new SchemaMigrator(
            new \App\Core\Utils\SystemMonotonicClock(),
            $this->library,
            $logger ?? self::createStub(LoggerInterface::class),
            $runtimeDatabase,
            $cacheSchema,
            $this->state,
            MigrationStates::temporaryLock(),
        );
    }

    private function createMainDatabase(): MainDatabase
    {
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->tempDir);


        return new MainDatabase(new \App\Core\Utils\SystemMonotonicClock(), $config, self::createStub(LoggerInterface::class));
    }
}
