<?php

declare(strict_types=1);

namespace Tests\Unit\Backup\Recovery;

use App\Backup\BackupFileProbe;
use App\Backup\BackupStaging;
use App\Backup\Recovery\DatabaseRecovery;
use App\Backup\RestoreSettlement;
use App\Config\Config;
use App\Core\Database\DatabaseDamageMarker;
use App\Core\Database\DatabaseFileInspector;
use App\Core\Database\DatabaseRecoveryLock;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\MigrationState;
use App\Core\Database\Migration\MigrationStatus;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\NewDatabaseConsent;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteFileSwap;
use App\Core\Utils\Json;
use App\Core\Utils\ResultHandler;
use PHPUnit\Framework\TestCase;
use Tests\Support\Database\DatabaseFileFixtures;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The two choices the recovery page and bin/restore-backup.php offer, run against real files.
 */
final class DatabaseRecoveryTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $dir;
    private string $databasePath;
    private string $backupDir;
    private NewDatabaseConsent $consent;
    private DatabaseDamageMarker $marker;

    protected function setUp(): void
    {
        $this->dir = $this->createTemporaryDirectory('recovery');
        $this->databasePath = $this->dir . '/tabularr.db';
        $this->backupDir = $this->dir . '/backups';
        mkdir($this->backupDir);
        mkdir($this->dir . '/runtime');
        $this->consent = NewDatabaseConsent::in($this->dir . '/runtime');
        $this->marker = DatabaseDamageMarker::in($this->dir . '/runtime');
        putenv(MainDatabase::PATH_ENVIRONMENT_VARIABLE . '=' . $this->databasePath);
    }

    protected function tearDown(): void
    {
        putenv(MainDatabase::PATH_ENVIRONMENT_VARIABLE);
    }

    public function testListsTheBackupsNewestFirst(): void
    {
        $older = $this->writeBackup('backup_older.db');
        $newer = $this->writeBackup('backup_newer.db');
        touch($older, time() - 3600);
        touch($newer, time() - 60);
        file_put_contents($this->backupDir . '/notes.txt', 'not a backup');

        $names = array_map(static fn($file): string => $file->name, $this->recovery()->backupFiles());

        self::assertSame(['backup_newer.db', 'backup_older.db'], $names);
    }

    /** A copy a start made before a restore landed is offered while it waits beside the database. */
    public function testACopyWaitingBesideTheDatabaseIsListed(): void
    {
        $waiting = \App\Backup\BackupWorkingFolder::besideDatabase($this->databasePath);
        mkdir($waiting . '/0123456789ab', 0777, true);
        $copy = $this->writeBackup('pre_restore_waiting.db');
        rename($copy, $waiting . '/pre_restore_waiting.db');
        DatabaseFileFixtures::usable($waiting . '/0123456789ab/half.db');

        self::assertSame(['pre_restore_waiting.db'], $this->listed());
    }

    /** Other programs' newer files take no place in the list, so a full folder still offers the backup. */
    public function testOtherProgramsNewerFilesDoNotPushABackupOut(): void
    {
        touch($this->writeBackup('mine.db'), time() - 3600);
        for ($i = 0; $i <= DatabaseRecovery::LISTED_BACKUPS; $i++) {
            DatabaseFileFixtures::usable($this->backupDir . '/backup_v1.0_20260101_1200' . sprintf('%02d', $i) . '.db');
        }
        DatabaseFileFixtures::garbage($this->backupDir . '/Thumbs.db');

        self::assertSame(['mine.db'], $this->listed());
    }

    /** A damaged backup of this app is listed as before, and its restore says what is wrong with it. */
    public function testADamagedBackupOfThisAppIsListed(): void
    {
        $header = $this->writeBackup('by_hand.db');
        file_put_contents($header, str_repeat("\0", 100) . substr((string) file_get_contents($header), 100));
        DatabaseFileFixtures::schemaDamaged($this->backupDir . '/backup_v1.0_20260101_120000.db');
        DatabaseFileFixtures::garbage($this->backupDir . '/pre_restore_20260101_120000.db');
        file_put_contents($this->backupDir . '/backup_v1.0_20260102_120000.db.gz', 'not an archive');
        file_put_contents($this->backupDir . '/backup_20260103_120000.db', '');
        file_put_contents($this->backupDir . '/backup_v1.0_20260104_120000.db.gz', substr((string) gzencode((string) file_get_contents($this->writeBackup('whole.db'))), 0, 40));
        unlink($this->backupDir . '/whole.db');

        $listed = $this->listed();
        sort($listed);
        self::assertSame(['backup_20260103_120000.db', 'backup_v1.0_20260101_120000.db', 'backup_v1.0_20260102_120000.db.gz', 'backup_v1.0_20260104_120000.db.gz', 'by_hand.db', 'pre_restore_20260101_120000.db'], $listed);
        self::assertStringNotContainsString('No backup named', $this->recovery()->restore('by_hand.db')->getMessage());
    }

    /** @return list<string> */
    private function listed(): array
    {
        return array_map(static fn($file): string => $file->name, $this->recovery()->backupFiles());
    }

    public function testRestorePutsTheBackupInPlaceAndKeepsTheDamagedFile(): void
    {
        DatabaseFileFixtures::schemaDamaged($this->databasePath);
        $damaged = (string) file_get_contents($this->databasePath);
        $this->writeBackup('backup_good.db');
        $this->marker->record([$this->databasePath], 'malformed');
        $this->consent->grant();

        $result = $this->recovery()->restore('backup_good.db');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $db = new SqliteConnection($this->databasePath, SQLITE3_OPEN_READONLY);
        self::assertSame('restored', $db->querySingle("SELECT value FROM app_settings WHERE key = 'marker'"));
        $db->close();
        $kept = glob($this->databasePath . SqliteFileSwap::SET_ASIDE_INFIX . '*') ?: [];
        self::assertCount(1, $kept);
        self::assertSame($damaged, file_get_contents($kept[0]));
        self::assertSame('Restored backup_good.db. The previous file is kept at ' . $kept[0] . '.', $result->getValue());
        self::assertNull($this->marker->read());
        self::assertFalse($this->consent->granted());
        self::assertSame([], glob(SqliteFileSwap::stagingGlob($this->databasePath)) ?: [], 'No staging copy is left.');
    }

    /**
     * A backup from an older schema is the backup of everything the update that brings it up to
     * date changes, so that update starts from it and makes no copy of its own, as after the
     * restore on Settings, Backups.
     */
    public function testTheUpdateAfterARestoreOfAnOlderBackupStartsFromThatBackup(): void
    {
        DatabaseFileFixtures::schemaDamaged($this->databasePath);
        $backup = $this->writeBackup('backup_older.db', SchemaMigrator::SCHEMA_VERSION - 3);

        $result = $this->recovery()->restore('backup_older.db');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $state = (new MigrationState($this->dir . '/runtime/' . MigrationState::FILE_NAME))->read();
        self::assertSame(
            [MigrationStatus::Running, SchemaMigrator::SCHEMA_VERSION - 3, SchemaMigrator::SCHEMA_VERSION, $backup, 0],
            [$state->status, $state->fromVersion, $state->targetVersion, $state->updateBackup, $state->tries],
        );
    }

    /** A backup at this version's schema has nothing to update, so no update is recorded. */
    public function testARestoreOfABackupAtThisSchemaRecordsNoUpdate(): void
    {
        DatabaseFileFixtures::schemaDamaged($this->databasePath);
        $this->writeBackup('backup_good.db');

        self::assertTrue($this->recovery()->restore('backup_good.db')->isSuccess());

        self::assertSame(MigrationStatus::Idle, (new MigrationState($this->dir . '/runtime/' . MigrationState::FILE_NAME))->read()->status);
    }

    /**
     * The recovery page and bin/restore-backup.php land a backup too. The runs that waited in it
     * end before the app opens it, its job ids start above runtime.db's, and the start that
     * opens it finds a report, which realigns the schedules the backup brought.
     */
    public function testARecoveredBackupEndsItsWaitingRunsAndNumbersAboveRuntime(): void
    {
        DatabaseFileFixtures::schemaDamaged($this->databasePath);
        $path = $this->writeBackup('backup_waiting.db');
        $backup = new SqliteConnection($path);
        $backup->exec("CREATE TABLE jobs (id INTEGER PRIMARY KEY AUTOINCREMENT, task_key TEXT NOT NULL, status TEXT NOT NULL DEFAULT 'queued', error_message TEXT)");
        $backup->exec("INSERT INTO jobs (task_key, status) VALUES ('delete-title', 'queued')");
        $backup->close();
        $runtime = new SqliteConnection($this->dir . '/runtime.db');
        $runtime->exec('CREATE TABLE job_logs (id INTEGER PRIMARY KEY AUTOINCREMENT, job_id INTEGER NOT NULL UNIQUE, raw_output TEXT NOT NULL)');
        $runtime->exec("INSERT INTO job_logs (job_id, raw_output) VALUES (57, 'a run made after the backup')");
        $runtime->close();

        $result = $this->recovery()->restore('backup_waiting.db');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $db = new SqliteConnection($this->databasePath);
        self::assertSame('canceled', $db->querySingle('SELECT status FROM jobs WHERE id = 1'));
        self::assertSame(RestoreSettlement::REASON, $db->querySingle('SELECT error_message FROM jobs WHERE id = 1'));
        $db->exec("INSERT INTO jobs (task_key) VALUES ('library-scan')");
        self::assertSame(58, $db->lastInsertRowID());
        $db->close();
        $report = Json::decodeArrayOrEmpty((string) @file_get_contents(SqliteFileSwap::applicableReportPath($this->databasePath)));
        self::assertSame('backup_waiting.db', $report['backup_name'] ?? null);
        self::assertSame(['1 task that waited in the backup was canceled. Run it again if you still want it.'], $report['notes'] ?? null);
        $untouched = new SqliteConnection($path, SQLITE3_OPEN_READONLY);
        self::assertSame('queued', $untouched->querySingle('SELECT status FROM jobs WHERE id = 1'), 'The backup file itself is never changed.');
        $untouched->close();
    }

    public function testRestoreWithNoDatabaseFileSaysThereWasNothingToKeep(): void
    {
        $this->writeBackup('backup_good.db');

        $result = $this->recovery()->restore('backup_good.db');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame('Restored backup_good.db. There was no database file to keep.', $result->getValue());
    }

    public function testABackupThatIsNotThisAppsChangesNothing(): void
    {
        DatabaseFileFixtures::schemaDamaged($this->databasePath);
        $damaged = (string) file_get_contents($this->databasePath);
        DatabaseFileFixtures::usable($this->backupDir . '/backup_foreign.db');

        $result = $this->recovery()->restore('backup_foreign.db');

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('not one of Tabularr\'s', $result->getMessage());
        self::assertSame($damaged, file_get_contents($this->databasePath));
        self::assertSame([], glob($this->databasePath . SqliteFileSwap::SET_ASIDE_INFIX . '*') ?: []);
    }

    public function testOnlyAFileListedInTheBackupFolderCanBeRestored(): void
    {
        $this->writeBackup('backup_good.db');
        DatabaseFileFixtures::usable($this->dir . '/outside.db');

        $result = $this->recovery()->restore('../outside.db');

        self::assertTrue($result->isFileNotFoundFailure());
        self::assertSame('No backup named ../outside.db is in ' . \App\Core\Utils\PathNormalizer::forDisplay($this->backupDir) . '.', $result->getMessage());
    }

    public function testStartNewSetsTheFileAsideAndRecordsTheChoice(): void
    {
        DatabaseFileFixtures::garbage($this->databasePath);
        $this->marker->record([$this->databasePath], 'not a database');

        $result = $this->recovery()->startNew();

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertFileDoesNotExist($this->databasePath);
        self::assertCount(1, glob($this->databasePath . SqliteFileSwap::SET_ASIDE_INFIX . '*') ?: []);
        self::assertTrue($this->consent->granted());
        self::assertNull($this->marker->read());
        self::assertStringStartsWith('Started a new database. The previous file is kept at ', $result->getValue());
    }

    /**
     * A choice acts on a look taken when the request began. A second choice made at the same
     * moment finds the database the first put in place, and touches neither it nor anything else.
     */
    public function testAChoiceFindingADatabaseThatOpensChangesNothing(): void
    {
        $this->writeBackup('backup_good.db');
        DatabaseFileFixtures::garbage($this->databasePath);
        self::assertTrue($this->recovery()->restore('backup_good.db')->isSuccess());
        $restored = (string) file_get_contents($this->databasePath);

        $second = $this->recovery()->startNew();
        $third = $this->recovery()->restore('backup_good.db');

        self::assertTrue($second->isFailure() && $third->isFailure());
        self::assertSame(
            ['The database opens now, so nothing was changed.', 'The database opens now, so nothing was changed.'],
            [$second->getMessage(), $third->getMessage()],
        );
        self::assertSame($restored, file_get_contents($this->databasePath));
        self::assertFalse($this->consent->granted());
        self::assertCount(1, glob($this->databasePath . SqliteFileSwap::SET_ASIDE_INFIX . '*') ?: [], 'Only the garbage file was set aside.');
    }

    /** A backup folder pointed at the database folder never offers the database files themselves. */
    /** A swap a start has to settle may hold the only copy of the database in its recovery files. */
    public function testAChoiceBesideAnInterruptedSwapChangesNothing(): void
    {
        DatabaseFileFixtures::schemaDamaged($this->databasePath);
        $this->writeBackup('backup_good.db');
        file_put_contents(SqliteFileSwap::journalPath($this->databasePath), '{}');

        $restored = $this->recovery()->restore('backup_good.db');
        $new = $this->recovery()->startNew();

        self::assertTrue($restored->isFailure());
        self::assertTrue($new->isFailure());
        self::assertStringStartsWith('A restore was interrupted while it was put in place', $restored->getMessage());
        self::assertSame([], glob($this->databasePath . SqliteFileSwap::SET_ASIDE_INFIX . '*') ?: []);
        self::assertFalse($this->consent->granted());
    }

    public function testTheListingLeavesOutTheDatabaseAndRuntimeFiles(): void
    {
        $config = self::createStub(Config::class);
        $config->method('getDbBackupDir')->willReturn($this->dir);
        DatabaseFileFixtures::garbage($this->databasePath);
        DatabaseFileFixtures::usable($this->dir . '/runtime.db');
        rename($this->writeBackup('backup_here.db'), $this->dir . '/backup_here.db');

        $names = array_map(static fn($file): string => $file->name, $this->recovery($config)->backupFiles());

        self::assertSame(['backup_here.db'], $names);
    }

    /** A restore parked for the next start would replace this choice, so the choice sets it aside. */
    public function testAChoiceSetsAsideARestoreParkedForTheNextStart(): void
    {
        DatabaseFileFixtures::garbage($this->databasePath);
        $parked = SqliteFileSwap::pendingPath($this->databasePath);
        DatabaseFileFixtures::usable($parked);
        file_put_contents(SqliteFileSwap::pendingReportPath($this->databasePath), '{}');

        $result = $this->recovery()->startNew();

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertFileDoesNotExist($parked);
        self::assertFileDoesNotExist(SqliteFileSwap::pendingReportPath($this->databasePath));
        self::assertCount(1, glob($parked . SqliteFileSwap::SET_ASIDE_INFIX . '*') ?: []);
        self::assertStringContainsString('A restore that was waiting for a restart was set aside at ' . $parked . SqliteFileSwap::SET_ASIDE_INFIX, $result->getValue());
    }

    /** A backup the staging judge accepts: this app's two marker tables and a row to find. */
    private function writeBackup(string $name, int $schema = SchemaMigrator::SCHEMA_VERSION): string
    {
        $path = $this->backupDir . '/' . $name;
        $db = new SqliteConnection($path);
        $db->exec('PRAGMA journal_mode=DELETE');
        $db->exec('CREATE TABLE media_files(id INTEGER PRIMARY KEY, path TEXT)');
        $db->exec('CREATE TABLE app_settings(key TEXT PRIMARY KEY, value TEXT)');
        // A backup always has a schema version, and a restore refuses a file without one.
        $db->exec('PRAGMA user_version = ' . $schema);
        $db->exec("INSERT INTO app_settings(key, value) VALUES ('marker', 'restored')");
        $db->close();

        return $path;
    }

    private function recovery(?Config $config = null): DatabaseRecovery
    {
        if ($config === null) {
            $config = self::createStub(Config::class);
            $config->method('getDbBackupDir')->willReturn($this->backupDir);
        }
        $logger = new SpyLogger();

        return new DatabaseRecovery(
            $config,
            new BackupStaging($logger),
            $this->consent,
            $this->marker,
            new ResultHandler($logger),
            new DatabaseFileInspector($logger),
            DatabaseRecoveryLock::in($this->dir . '/runtime'),
            new BackupFileProbe(new DatabaseFileInspector($logger)),
            new MigrationState($this->dir . '/runtime/' . MigrationState::FILE_NAME),
        );
    }
}
