<?php

declare(strict_types=1);

namespace Tests\Unit\Backup;

use App\Backup\BackupEnd;
use App\Backup\BackupFileProbe;
use App\Backup\BackupRoom;
use App\Backup\BackupRunLock;
use App\Backup\BackupService;
use App\Backup\BackupStaging;
use App\Backup\BackupStatus;
use App\Backup\BackupStep;
use App\Backup\ConfigRestoreSection;
use App\Backup\ConnectionServingSave;
use App\Backup\Recovery\PreUpdateBackupName;
use App\Backup\RestoredSettings;
use App\Backup\RestoreLock;
use App\Backup\RestoreOutcome;
use App\Backup\RestoreReportService;
use App\Backup\StoppedBackups;
use App\Backup\SystemBackup;
use App\Config\AppDataRoot;
use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\AppVersion;
use App\Core\Cache\VersionedCache;
use App\Core\Database\DatabaseDamageMarker;
use App\Core\Database\DatabaseEpoch;
use App\Core\Database\DatabaseFileInspector;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\PendingSchemaMigration;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteFileSwap;
use App\Core\Database\SqliteIntegrityCheck;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatement;
use App\Core\Files\DirectoryWriteAccess;
use App\Core\Files\PrivateDataFile;
use App\Core\Lifecycle\PowerIntentFile;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Models\ResultSubtype;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\Cast;
use App\Core\Utils\GzipFile;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Core\Utils\SettingsPath;
use App\Scheduling\ScheduleRealigner;
use App\Tasks\Execution\RunningTaskInspector;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskQueueRepository;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Backup\RecordingConnectionServingSave;
use Tests\Support\Files\FixedDirectoryWriteAccess;
use Tests\Support\Temp\CreatesTemporaryDirectories;

#[AllowMockObjectsWithoutExpectations]
final class BackupServiceTest extends TestCase
{
    use \Tests\Support\Logging\AssertsNormalLogs;

    use CreatesTemporaryDirectories;

    private SqliteConnection $db;
    private string $presentFile1;
    private string $presentFile2;
    private string $missingFile;
    private string $backupDir;
    /**
     * Where the fixtures put the LIVE database and config.ini.
     *
     * Deliberately not inside {@see $backupDir}. The backup directory is the source of
     * truth for what backups exist. Every `*.db` / `*.db.gz` in it is indexed by
     * {@see BackupService::listBackups()}. So a `live.db` parked there would be adopted
     * as a backup and quietly join the retention count.
     */
    private string $liveDir;
    private string|false $previousConfigPath;

    /** A believable config.json snapshot: JSON, so restore treats it as a config file. */
    private const string CONFIG_JSON = '{"schema_version":5,"global_config":{"db_dir":""}}';

    /**
     * Stubbed to "nothing to migrate" by default, so the ordinary restore tests do not
     * have to care. The two that DO care set their own expectations on it.
     *
     * @var PendingSchemaMigration&MockObject
     */
    private PendingSchemaMigration $pendingMigration;

    /**
     * Doubled, not real: applying a config snapshot means writing config.json plus syncing
     * the libraries and connections tables plus recomputing affinity. Fifteen
     * collaborators that have nothing to do with what these tests are about.
     * {@see \Tests\Unit\Backup\ConfigRestoreSectionTest} covers that behavior
     * directly; the assertions here are about whether the restore calls it, and when.
     */
    private ConfigRestoreSection $configRestoreSection;

    /**
     * Doubled for the same reason as the section above: pushing overdue schedules forward
     * needs the real `schedules` table and the cadence math, and
     * {@see \Tests\Unit\Scheduling\ScheduleRealignerTest} covers that. What matters here is
     * only that a restore asks for it, and on which paths.
     */
    private ScheduleRealigner $scheduleRealigner;

    /** Doubled: {@see \Tests\Unit\Backup\RestoreReportServiceTest} owns its behavior. */
    private RestoreReportService $restoreReportService;

    /** Doubled: ConnectionFirstFillTest owns what the bracket does with the snapshot. */
    private ConnectionServingSave $connectionServing;

    /**
     * The runs the live database says are working, by task key, as the inspector reads them.
     *
     * @var array<string, int>|null null reads as a database that cannot answer
     */
    private ?array $runningNow = [];

    /** The lock a running backup holds, in this test's own runtime folder. */
    private BackupRunLock $runLock;

    protected function setUp(): void
    {
        $this->pendingMigration = $this->createMock(PendingSchemaMigration::class);
        $this->pendingMigration->method('isPending')->willReturn(false);
        $this->configRestoreSection = $this->createMock(ConfigRestoreSection::class);
        $this->configRestoreSection->method('apply')->willReturn(Result::successWithArray(
            ['libraries' => 0, 'connections' => 0, 'global' => 0, 'keys' => 0],
            'config restore',
        )->withCategory('test'));
        $this->scheduleRealigner = $this->createMock(ScheduleRealigner::class);
        $this->scheduleRealigner->method('realignOverdue')
            ->willReturn(Result::successWithArray([], 'realign')->withCategory('test'));
        $this->restoreReportService = $this->createMock(RestoreReportService::class);
        $this->restoreReportService->method('store')->willReturn(Result::success('report stored')->withCategory('test'));
        $this->connectionServing = self::createStub(ConnectionServingSave::class);
        $this->db = new SqliteConnection(':memory:');
        // A live database always has a schema version, and a restore refuses a file without one.
        $this->db->exec('PRAGMA user_version = ' . SchemaMigrator::SCHEMA_VERSION);
        $this->db->exec(
            "CREATE TABLE system_backups (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                backup_name TEXT NOT NULL,
                backup_path TEXT NOT NULL,
                backup_size_bytes INTEGER NOT NULL DEFAULT 0,
                status TEXT NOT NULL DEFAULT 'created',
                metadata_json TEXT,
                config_source_path TEXT,
                config_json TEXT,
                config_settings_json TEXT,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )",
        );
        // The live database the tests back up FROM has to look like this app's, because a
        // backup taken from it is later restored, and a restore refuses a SQLite file with
        // no media_files/app_settings. See makeItLookLikeOurDatabase().
        self::makeItLookLikeOurDatabase($this->db);

        // Real files on disk to must appear in the list.
        $this->presentFile1 = $this->createTemporaryFile('bk1', 'bk1.tmp');
        $this->presentFile2 = $this->createTemporaryFile('bk2', 'bk2.tmp');
        // A path that does not resolve to a file to must be filtered out.
        $this->missingFile = $this->createTemporaryDirectory('bk_missing') . '/bk_missing.db';
        $this->backupDir = $this->createTemporaryDirectory('bk_dir') . '/bk_dir';
        $this->liveDir = $this->createTemporaryDirectory('bk_live');
        $this->runLock = BackupRunLock::in($this->liveDir);
        $this->previousConfigPath = getenv('CONFIG_INI_PATH');
        putenv('CONFIG_INI_PATH=' . $this->liveDir . '/config.json');
    }

    protected function tearDown(): void
    {
        try {
            $this->db->close();
        } finally {
            putenv('CONFIG_INI_PATH' . ($this->previousConfigPath === false ? '' : '=' . $this->previousConfigPath));
        }
        foreach ([$this->backupDir, $this->liveDir] as $dir) {
            if (!is_dir($dir)) {
                continue;
            }
        }
    }

    public function testListBackupsSkipsRowsWhoseFileIsMissing(): void
    {
        $this->insertBackup('present-1', $this->presentFile1);
        $this->insertBackup('missing-1', $this->missingFile);
        $this->insertBackup('present-2', $this->presentFile2);

        $service = $this->createService();

        $result = $service->listBackups(50);
        self::assertTrue($result->isSuccess());

        $names = array_map(
            static fn(object $backup): string => $backup->backupName,
            $result->getValue(),
        );

        // Query is ORDER BY id DESC (newest first); the missing row is filtered out.
        self::assertSame(['present-2', 'present-1'], $names);
    }

    public function testListBackupsKeepsRowsWithEmptyPath(): void
    {
        // An empty backup_path is treated as "path unknown" rather than "file gone",
        // so the record is never masked by the file-existence check.
        $this->insertBackup('present-1', $this->presentFile1);
        $this->insertBackup('no-path', '');
        $this->insertBackup('missing-1', $this->missingFile);

        $service = $this->createService();

        $result = $service->listBackups(50);
        self::assertTrue($result->isSuccess());

        $names = array_map(
            static fn(object $backup): string => $backup->backupName,
            $result->getValue(),
        );

        self::assertSame(['no-path', 'present-1'], $names);
    }

    // ---------------------------------------------------------------------
    // The backup DIRECTORY is the source of truth; the table indexes it
    // ---------------------------------------------------------------------

    /**
     * The case that started this: wipe the database, and every backup file on disk
     * disappeared from Settings to Database, which reported "No backups found" over a
     * directory full of perfectly restorable archives. The row is an index over the file,
     * so a lost index has to be rebuilt from the files. Not treated as proof they are gone.
     */
    public function testBackupFilesOnDiskAreListedEvenWhenTheTableHasNoRowsForThem(): void
    {
        mkdir($this->backupDir, 0777, true);
        $this->writeBackupFile('backup_v0.1.0_20260101_101500.db');
        $this->writeCompressedBackupFile('backup_v0.1.0_20260102_101500.db', null);

        $result = $this->createService($this->backupDir)->listBackups(50);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(
            ['backup_v0.1.0_20260102_101500', 'backup_v0.1.0_20260101_101500'],
            array_map(static fn(object $backup): string => $backup->backupName, $result->getValue()),
            'Both files are listed, newest first.',
        );
    }

    /** Adoption is an index rebuild, not a duplicate factory. Listing twice is idempotent. */
    public function testAdoptingTheSameDirectoryTwiceDoesNotDuplicateRows(): void
    {
        mkdir($this->backupDir, 0777, true);
        $this->writeBackupFile('backup_v0.1.0_20260101_101500.db');

        $service = $this->createService($this->backupDir);
        self::assertTrue($service->listBackups(50)->isSuccess());
        self::assertTrue($service->listBackups(50)->isSuccess());

        self::assertSame(1, (int) $this->db->querySingle('SELECT COUNT(*) FROM system_backups'));
    }

    /**
     * The `_YYYYMMDD_HHMMSS` token in a generated backup name is the timestamp, not the
     * file's mtime. mtime is destroyed by the very operations that make adoption necessary
     * Copying the backup directory to a new machine, or restoring it from an archive.
     * and getting this wrong reorders the history and mis-picks "restore the latest".
     */
    public function testAnAdoptedBackupTakesItsTimestampFromTheFilenameNotTheMtime(): void
    {
        mkdir($this->backupDir, 0777, true);
        $path = $this->writeBackupFile('backup_v0.1.0_20240517_083000.db');
        touch($path, time());

        $result = $this->createService($this->backupDir)->listBackups(50);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame('2024-05-17 08:30:00', $result->getValue()[0]->createdAt);
    }

    /** A working file left by a killed run is not a backup and must never be indexed as one. */
    public function testScratchFilesAreNotAdoptedAsBackups(): void
    {
        mkdir($this->backupDir, 0777, true);
        file_put_contents($this->backupDir . '/backup_half_written.db.abcd1234.tmp', 'partial');

        $result = $this->createService($this->backupDir)->listBackups(50);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([], $result->getValue());
    }

    /**
     * `db_backup_dir` is free text, and a user can point it at the database directory.
     * Indexing the live database as a backup would put it under retention. And retention
     * deletes files.
     */
    public function testTheLiveDatabaseIsNeverAdoptedAsABackup(): void
    {
        mkdir($this->backupDir, 0777, true);
        $livePath = $this->writeBackupFile('tabularr.db');
        $this->writeBackupFile('backup_v0.1.0_20260101_101500.db');

        $result = $this->createServiceWithSettings([], $this->backupDir, $livePath)->listBackups(50);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(
            ['backup_v0.1.0_20260101_101500'],
            array_map(static fn(object $backup): string => $backup->backupName, $result->getValue()),
        );
    }

    /** A backup directory that is the database directory never lists the app's other database. */
    public function testTheRuntimeDatabaseIsNeverAdoptedAsABackup(): void
    {
        mkdir($this->backupDir, 0777, true);
        $livePath = $this->writeBackupFile('tabularr.db');
        $this->writeBackupFile(RuntimeDatabase::DB_FILE_NAME);

        $result = $this->createServiceWithSettings([], $this->backupDir, $livePath)->listBackups(50);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([], $result->getValue());
    }

    /**
     * Another program's database is no backup, even one named as this app names its own. It is
     * neither listed nor counted, and no retention deletes it.
     */
    public function testAnotherProgramsFilesAreNeitherListedNorPruned(): void
    {
        mkdir($this->backupDir, 0777, true);
        $foreign = [
            $this->writeForeignFile('foreign.db'),
            $this->writeForeignFile('backup_20200101_120000.db'),
            $this->writeForeignFile('archive.db', compressed: true),
            $this->backupDir . '/notes.db',
        ];
        file_put_contents($this->backupDir . '/notes.db', 'not a database');
        $own = $this->writeBackupFile('backup_v0.1.0_20240301_120000.db');
        $service = $this->createServiceWithSettings(['backups.retention_count' => '2'], $this->backupDir);

        self::assertTrue($service->createBackup('fresh')->isSuccess());
        self::assertFileExists($own, 'The fresh one and this one are the two that count.');
        $listed = $service->listBackups(50);
        self::assertTrue($listed->isSuccess());
        self::assertCount(2, $listed->getValue());

        self::assertTrue($this->createServiceWithSettings(['backups.retention_count' => '1'], $this->backupDir)->createBackup('later')->isSuccess());
        self::assertFileDoesNotExist($own);
        foreach ($foreign as $path) {
            self::assertFileExists($path);
        }
    }

    /** A row an earlier version made for another program's file goes, and the file stays. */
    public function testARowOfAnotherProgramsFileGoesAndItsFileStays(): void
    {
        mkdir($this->backupDir, 0777, true);
        $foreign = $this->writeForeignFile('foreign.db');
        $own = $this->writeBackupFile('mine.db');
        foreach ([$foreign, $own] as $path) {
            $this->insertBackup(basename($path, '.db'), $path);
        }
        $this->db->exec("UPDATE system_backups SET metadata_json = '{\"adopted_from_disk\":true}', created_at = '2020-01-01 00:00:00'");

        $result = $this->createServiceWithSettings(['backups.retention_count' => '2'], $this->backupDir)->createBackup('fresh');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertFileExists($foreign);
        self::assertFileExists($own, 'The other program\'s file takes no place among the two.');
        self::assertSame(0, (int) $this->db->querySingle("SELECT COUNT(*) FROM system_backups WHERE backup_name = 'foreign'"));
    }

    /** An adopted file nothing can read now stays listed, and retention leaves it alone. */
    public function testAnAdoptedFileThatCannotBeReadIsNotPruned(): void
    {
        mkdir($this->backupDir, 0777, true);
        $path = $this->writeBackupFile('backup_v0.1.0_20240301_120000.db');
        $this->insertBackup('unread', $path);
        $this->db->exec("UPDATE system_backups SET metadata_json = '{\"adopted_from_disk\":true}', created_at = '2020-01-01 00:00:00'");
        $probe = self::createStub(BackupFileProbe::class);
        $probe->method('isOwn')->willReturn(null);

        $result = $this->createServiceWithSettings(['backups.retention_count' => '1'], $this->backupDir, probe: $probe)->createBackup('fresh');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertFileExists($path);
        self::assertSame(1, (int) $this->db->querySingle("SELECT COUNT(*) FROM system_backups WHERE backup_name = 'unread'"));
    }

    /** Every name the app has given a backup counts, and so does a name a person chose. */
    #[DataProvider('ownBackupNames')]
    public function testABackupOfEveryNameTheAppUsedIsPruned(string $name, bool $compressed): void
    {
        mkdir($this->backupDir, 0777, true);
        $path = $compressed ? $this->writeCompressedBackupFile($name . '.db', null) : $this->writeBackupFile($name . '.db');
        touch($path, (int) strtotime('2020-01-01'));

        $result = $this->createServiceWithSettings(['backups.retention_count' => '1'], $this->backupDir)->createBackup('fresh');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertFileDoesNotExist($path);
    }

    /**
     * The newest backup an update made stays outside the count, because an older version offers
     * to restore it, and an older one counts like any other backup.
     */
    public function testTheNewestBackupBeforeAnUpdateStaysOutsideTheCount(): void
    {
        mkdir($this->backupDir, 0777, true);
        $older = $this->writeBackupFile('pre_update_v0.2.0.100-beta_from_v288_20260101_120000.db');
        $newest = $this->writeCompressedBackupFile('pre_update_v0.3.0.200-beta_from_v289_20260201_120000.db', null);
        $plain = $this->writeBackupFile('backup_v0.3.0.200-beta_20260202_120000.db');
        touch($older, (int) strtotime('2026-01-01'));
        touch($newest, (int) strtotime('2026-02-01'));
        touch($plain, (int) strtotime('2026-02-02'));

        $result = $this->createServiceWithSettings(['backups.retention_count' => '1'], $this->backupDir)->createBackup('fresh');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertFileExists($newest, 'The newest backup made before an update is kept.');
        self::assertFileDoesNotExist($older, 'An older one counts like any other backup.');
        self::assertFileDoesNotExist($plain);
    }

    /** The copy of config.json an update keeps beside its backup goes with that backup, and not before. */
    public function testTheSettingsCopyBesideABackupBeforeAnUpdateGoesWithThatBackup(): void
    {
        mkdir($this->backupDir, 0777, true);
        $older = $this->writeBackupFile('pre_update_v0.2.0.100-beta_from_v288_20260101_120000.db');
        $newest = $this->writeCompressedBackupFile('pre_update_v0.3.0.200-beta_from_v289_20260201_120000.db', null);
        touch($older, (int) strtotime('2026-01-01'));
        touch($newest, (int) strtotime('2026-02-01'));
        $olderSettings = (string) PreUpdateBackupName::settingsBeside($older);
        $newestSettings = (string) PreUpdateBackupName::settingsBeside($newest);
        file_put_contents($olderSettings, '{"schema_version": 4}');
        file_put_contents($newestSettings, '{"schema_version": 4}');

        $result = $this->createServiceWithSettings(['backups.retention_count' => '1'], $this->backupDir)->createBackup('fresh');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertFileExists($newestSettings, 'The kept backup keeps its settings copy.');
        self::assertFileDoesNotExist($older);
        self::assertFileDoesNotExist($olderSettings, 'The settings copy goes with its backup.');
    }

    /**
     * A backup named by hand like one an update makes has a row dated now and an older date in
     * its name, but an older version offers the newest by the date in its name, so that one is kept.
     */
    public function testTheKeptBackupBeforeAnUpdateIsTheNewestByTheDateInItsName(): void
    {
        mkdir($this->backupDir, 0777, true);
        $offered = $this->writeBackupFile('pre_update_v0.3.0.200-beta_from_v289_20260201_120000.db');
        $service = $this->createServiceWithSettings(['backups.retention_count' => '1'], $this->backupDir);
        $namedByHand = $service->createBackup('pre_update_' . AppVersion::display() . '_from_v288_20260101_120000');
        self::assertTrue($namedByHand->isSuccess(), $namedByHand->getMessage());
        $namedByHandPath = Cast::toString(Cast::toStringKeyedArray($namedByHand->getValue())['backup_path'] ?? '');
        self::assertNotNull(PreUpdateBackupName::parse(basename($namedByHandPath)), $namedByHandPath);

        $result = $service->createBackup('fresh');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertFileExists($offered, 'The backup an older version offers is kept.');
        self::assertFileDoesNotExist($namedByHandPath, 'The one named by hand counts like any other backup.');
    }

    /** @return iterable<string, array{string, bool}> */
    public static function ownBackupNames(): iterable
    {
        yield 'the first generated name' => ['backup_20240301_120000', false];
        yield 'with the version' => ['backup_v0.1.0-beta_20240301_120000', true];
        yield 'before a restore, first name' => ['pre_restore_20240301_120000', false];
        yield 'before a restore' => ['pre_restore_v0.1.0-beta_20240301_120000', true];
        yield 'a name given by hand' => ['before_the_move', false];
        yield 'a hand copy of the database' => ['tabularr', false];
    }

    /** A copy with a damaged page still shows whose tables it held. */
    public function testADamagedBackupOfThisAppStillCounts(): void
    {
        mkdir($this->backupDir, 0777, true);
        $path = $this->writeBackupFile('backup_20240301_120000.db');
        $bytes = (string) file_get_contents($path);
        // The page size in the header, which SQLite refuses the file over.
        file_put_contents($path, substr_replace($bytes, "\x00\x03", 16, 2));

        $result = $this->createServiceWithSettings(['backups.retention_count' => '1'], $this->backupDir)->createBackup('fresh');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertFileDoesNotExist($path);
    }

    /** An adopted backup is a real backup: it restores like any other. */
    public function testABackupAdoptedFromDiskIsRestorable(): void
    {
        mkdir($this->backupDir, 0777, true);
        $this->writeBackupFile('backup_v0.1.0_20260101_101500.db');
        $livePath = $this->liveDir . '/live.db';
        file_put_contents($livePath, 'stale live db bytes');
        // A restore may write a recovered config beside the live one; point the config
        // path at the fixture directory so the run cannot touch a real install's.
        putenv('CONFIG_INI_PATH=' . $this->liveDir . '/config.json');

        try {
            $service = $this->createServiceWithSettings([], $this->backupDir, $livePath);
            $listed = $service->listBackups(50);
            self::assertTrue($listed->isSuccess(), $listed->getMessage());

            $result = $service->restoreBackup($listed->getValue()[0]->id);

            self::assertTrue($result->isSuccess(), $result->getMessage());
            self::assertStringStartsWith('SQLite format 3', (string) file_get_contents($livePath));
        } finally {
            putenv('CONFIG_INI_PATH');
        }
    }

    /** A finished backup in the backup folder is offered as a download, by its row. */
    public function testAFinishedBackupInTheBackupFolderCanBeDownloaded(): void
    {
        mkdir($this->backupDir, 0777, true);
        $path = $this->writeBackupFile('backup_v0.1.0_20260101_101500.db');
        $service = $this->createService($this->backupDir);
        $listed = $service->listBackups(50);
        self::assertTrue($listed->isSuccess(), $listed->getMessage());

        $found = $service->downloadableBackup($listed->getValue()[0]->id);

        self::assertTrue($found->isSuccess(), $found->getMessage());
        self::assertSame(realpath($path), realpath($found->getValue()->backupPath));
    }

    /**
     * Only a finished backup whose file is in the backup folder is handed out. A row can come from a
     * restored database, so its path alone never decides which file a download reads.
     */
    public function testOnlyAFinishedBackupInTheBackupFolderCanBeDownloaded(): void
    {
        mkdir($this->backupDir, 0777, true);
        $service = $this->createService($this->backupDir);
        self::assertTrue($service->listBackups(50)->isSuccess());
        $other = dirname($this->backupDir) . '/elsewhere.db';
        file_put_contents($other, 'not a backup');
        $stopped = $this->writeBackupFile('backup_v0.1.0_20260102_101500.db');
        $outside = $this->insertRowAt('elsewhere', $other, 'created');
        $unfinished = $this->insertRowAt('stopped', $stopped, 'stopped');

        self::assertTrue($service->downloadableBackup(999)->isFileNotFoundFailure());
        self::assertTrue($service->downloadableBackup($outside)->isFailure());
        self::assertTrue($service->downloadableBackup($unfinished)->isFailure());
        self::assertTrue($service->downloadableBackup(0)->isFailure());
    }

    /**
     * A backup file deleted by hand leaves its row behind. Counted toward retention, the row
     * makes the next backup delete an older one while fewer than the kept number exist.
     */
    public function testABackupWhoseFileIsGoneTakesNoPlaceInRetention(): void
    {
        mkdir($this->backupDir, 0777, true);
        $oldest = $this->writeBackupFile('backup_v0.1.0_20240301_120000.db');
        $gone = $this->writeBackupFile('backup_v0.1.0_20260301_120000.db');
        $service = $this->createServiceWithSettings(['backups.retention_count' => '2'], $this->backupDir);
        self::assertTrue($service->listBackups(50)->isSuccess());
        unlink($gone);

        self::assertTrue($service->createBackup('fresh')->isSuccess());

        self::assertFileExists($oldest, 'Two backups exist, so retention deletes none.');
    }

    /**
     * Retention keeps the N NEWEST backups. For an adopted row the id is discovery order,
     * which says nothing about age. Pruning by id would delete this morning's backup in
     * favor of one from last year because the old file happened to be found first.
     */
    public function testRetentionPrunesTheOldestBackupNotTheLowestId(): void
    {
        mkdir($this->backupDir, 0777, true);
        // Adopted first (so it gets the LOWEST id) but the NEWEST by timestamp.
        $newest = $this->writeBackupFile('backup_v0.1.0_20260301_120000.db');
        $oldest = $this->writeBackupFile('backup_v0.1.0_20240301_120000.db');

        $service = $this->createServiceWithSettings(
            ['backups.retention_count' => '2'],
            $this->backupDir,
        );
        self::assertTrue($service->listBackups(50)->isSuccess());

        // Creating one more puts the directory at three, so retention drops exactly one.
        self::assertTrue($service->createBackup('fresh')->isSuccess());

        self::assertFileDoesNotExist($oldest, 'the oldest backup should be the one pruned');
        self::assertFileExists($newest);
    }

    /**
     * A row can come from a restored database, so retention deletes a backup file in the backup
     * folder and leaves any other path a row names where it is.
     */
    public function testRetentionDeletesOnlyBackupFilesInTheBackupFolder(): void
    {
        mkdir($this->backupDir, 0777, true);
        $livePath = $this->backupDir . '/tabularr.db';
        file_put_contents($livePath, 'the live database');
        $service = $this->createServiceWithSettings(['backups.retention_count' => '1'], $this->backupDir, $livePath);
        $outside = [];
        foreach (['elsewhere.db', 'movie.mkv'] as $name) {
            $outside[] = $path = dirname($this->backupDir) . '/' . $name;
            file_put_contents($path, 'not a backup');
        }
        $outside[] = $inside = $this->backupDir . '/notes.txt';
        file_put_contents($inside, 'not a backup');
        foreach ([...$outside, $livePath] as $index => $path) {
            self::assertTrue($this->db->exec(sprintf(
                "INSERT INTO system_backups (backup_name, backup_path, backup_size_bytes, status, created_at) VALUES ('row %d', '%s', 1, 'created', '2020-01-01 00:00:0%d')",
                $index,
                \SQLite3::escapeString($path),
                $index,
            )));
        }

        self::assertTrue($service->createBackup('fresh')->isSuccess());

        foreach ([...$outside, $livePath] as $path) {
            self::assertFileExists($path);
        }
        // Their rows stay too, and take no place among the backups kept.
        self::assertSame(count($outside) + 2, (int) $this->db->querySingle('SELECT count(*) FROM system_backups'));
    }

    /**
     * A file Restore would refuse is no backup, so newer files of that kind never push out an
     * older backup Restore takes, and retention leaves them where they are.
     */
    public function testAFileRestoreWouldRefuseTakesNoPlaceInRetention(): void
    {
        mkdir($this->backupDir, 0777, true);
        $good = $this->writeBackupFile('backup_v0.1.0_20240301_120000.db');
        $refused = [];
        foreach (['20260101' => 9999, '20260201' => 0, '20260301' => SchemaMigrator::MIN_SUPPORTED_VERSION - 1] as $day => $version) {
            $path = $this->backupDir . '/backup_v0.1.0_' . $day . '_120000.db';
            $file = new SqliteConnection($path);
            $file->exec('CREATE TABLE media_files (id INTEGER PRIMARY KEY, file_path TEXT)');
            $file->exec('CREATE TABLE app_settings (key TEXT PRIMARY KEY, value TEXT)');
            $file->exec('PRAGMA user_version = ' . $version);
            $file->close();
            $refused[] = $path;
        }
        $refused[] = $this->writeCompressedBackupFile('backup_v0.1.0_20260315_120000.db', 9999);
        $refused[] = $unreadable = $this->backupDir . '/backup_v0.1.0_20260401_120000.db';
        file_put_contents($unreadable, str_repeat('not a database ', 64));
        $this->insertRowAt('unreadable', $unreadable, 'created', '2026-04-01 12:00:00');
        $service = $this->createServiceWithSettings(['backups.retention_count' => '2'], $this->backupDir);
        self::assertTrue($service->listBackups(50)->isSuccess());

        self::assertTrue($service->createBackup('fresh')->isSuccess());

        self::assertFileExists($good, 'The new backup and this one are the two that Restore takes.');
        foreach ($refused as $path) {
            self::assertFileExists($path);
        }
    }

    /**
     * A row that names another file takes no place in retention, so it pushes out no backup.
     */
    public function testARowOfAnotherFileTakesNoPlaceInRetention(): void
    {
        mkdir($this->backupDir, 0777, true);
        $backup = $this->writeBackupFile('backup_v0.1.0_20260301_120000.db');
        $other = dirname($this->backupDir) . '/elsewhere.db';
        file_put_contents($other, 'not a backup');
        $service = $this->createServiceWithSettings(['backups.retention_count' => '2'], $this->backupDir);
        self::assertTrue($service->listBackups(50)->isSuccess());
        self::assertTrue($this->db->exec(sprintf(
            "INSERT INTO system_backups (backup_name, backup_path, backup_size_bytes, status, created_at) VALUES ('future', '%s', 1, 'created', '2099-01-01 00:00:00')",
            \SQLite3::escapeString($other),
        )));

        self::assertTrue($service->createBackup('fresh')->isSuccess());

        self::assertFileExists($backup);
        self::assertFileExists($other);
    }

    /**
     * A retention count that cannot be read prunes nothing.
     *
     * The count is the only bound on how many backup files this deletes. Reading through
     * to the registry default would prune an archive the user sized themselves down to a
     * number nobody chose, and the files are unlinked rather than aged out.
     */
    public function testAnUnreadableRetentionCountPrunesNothing(): void
    {
        mkdir($this->backupDir, 0777, true);
        // More backups than the registry default keeps, so falling back to it would
        // unlink files. The archive is the shape of an install that set the count high.
        $files = [];
        foreach (['2021', '2022', '2023', '2024', '2025', '2026'] as $year) {
            $files[] = $this->writeBackupFile('backup_v0.1.0_' . $year . '0301_120000.db');
        }

        $readable = $this->createServiceWithSettings(['backups.retention_count' => '50'], $this->backupDir);
        self::assertTrue($readable->listBackups(50)->isSuccess(), 'the files must be adopted as rows');

        $service = $this->createServiceWhoseSettingsCannotBeRead($this->backupDir);
        self::assertTrue($service->createBackup('fresh')->isSuccess());

        foreach ($files as $file) {
            self::assertFileExists($file, 'no backup may be deleted on the strength of an unread setting');
        }
    }

    /** The control: the same archive with a readable count of 1 does prune. */
    public function testAReadableRetentionCountOfOnePrunesTheOlderBackups(): void
    {
        mkdir($this->backupDir, 0777, true);
        $oldest = $this->writeBackupFile('backup_v0.1.0_20240301_120000.db');

        $service = $this->createServiceWithSettings(['backups.retention_count' => '1'], $this->backupDir);
        self::assertTrue($service->listBackups(50)->isSuccess());
        self::assertTrue($service->createBackup('fresh')->isSuccess());

        self::assertFileDoesNotExist($oldest);
    }

    /**
     * A copy that fails its integrity check is discarded, and the older backups it would have
     * pushed past retention stay, because they may be the only sound copies left.
     */
    public function testABackupWhoseCopyFailsTheIntegrityCheckKeepsTheOlderBackups(): void
    {
        mkdir($this->backupDir, 0777, true);
        $oldest = $this->writeBackupFile('backup_v0.1.0_20240301_120000.db');
        $failing = self::createStub(SqliteIntegrityCheck::class);
        $failing->method('findDamageInFile')->willReturn(Result::successWithArray(['page 20: btreeInitPage() returns error code 11'], 'checked'));

        $service = $this->createServiceWithSettings(['backups.retention_count' => '1'], $this->backupDir, $this->liveDir . '/live.db', integrityCheck: $failing);
        self::assertTrue($service->listBackups(50)->isSuccess());
        $result = $service->createBackup('fresh');

        self::assertTrue($result->isDatabaseFailure());
        self::assertStringStartsWith('The backup was not kept, because its copy of the database failed the integrity check.', $result->getMessage());
        self::assertFileExists($oldest);
        self::assertSame([$oldest], glob($this->backupDir . '/*.db*') ?: []);
        self::assertSame($this->liveDir . '/live.db', DatabaseDamageMarker::in($this->liveDir)->read()['databases'][0] ?? null);
    }

    /**
     * A backup that fails keeps its row for a day as `failed`, with its reason in a sentence a
     * newcomer reads and no file, so Backup History says it did not finish and why.
     */
    public function testAFailedBackupIsListedWithItsReasonAndNoFile(): void
    {
        mkdir($this->backupDir, 0777, true);
        $failing = self::createStub(SqliteIntegrityCheck::class);
        $failing->method('findDamageInFile')->willReturn(Result::successWithArray(['page 20: btreeInitPage() returns error code 11'], 'checked'));
        $service = $this->createServiceWithSettings([], $this->backupDir, $this->liveDir . '/live.db', integrityCheck: $failing);

        self::assertTrue($service->createBackup('fresh', 41)->isFailure());

        $listed = $service->listBackups(50)->getValue();
        self::assertCount(1, $listed);
        $failed = $listed[0];
        self::assertSame(BackupStatus::Failed->value, $failed->status);
        self::assertSame('The copy failed the integrity check, so the database or its disk may be damaged.', BackupEnd::reason($failed));
        self::assertSame(41, $failed->metadata[BackupEnd::JOB_ID] ?? null);
        self::assertFalse($failed->isRestorable());
        self::assertSame([], glob($this->backupDir . '/*.db*') ?: [], 'The partial copy is gone.');
    }

    /** A stopped or failed backup has no file, so retention never counts it and leaves its row to its day. */
    public function testAStoppedOrFailedBackupTakesNoPlaceInRetention(): void
    {
        mkdir($this->backupDir, 0777, true);
        $older = $this->writeBackupFile('backup_v0.1.0_20240301_120000.db');
        $service = $this->createServiceWithSettings(['backups.retention_count' => '2'], $this->backupDir);
        self::assertTrue($service->listBackups(50)->isSuccess());
        foreach (['stopped', 'failed'] as $status) {
            $this->db->exec("INSERT INTO system_backups (backup_name, backup_path, backup_size_bytes, status, metadata_json, created_at)
                VALUES ('" . $status . "', '" . $this->backupDir . "/" . $status . ".db', 0, '" . $status . "', '{}', '" . gmdate('Y-m-d H:i:s') . "')");
        }

        self::assertTrue($service->createBackup('fresh')->isSuccess());

        self::assertFileExists($older, 'Two backups exist, so retention deletes none.');
        $statuses = array_map(static fn(object $backup): string => $backup->status, $service->listBackups(50)->getValue());
        self::assertContains('stopped', $statuses);
        self::assertContains('failed', $statuses);
    }

    /**
     * A check that cannot run, as on a copy another process holds, is not a finding of damage.
     * The copy is kept unchecked and nothing is pruned after it.
     */
    public function testABackupWhoseCheckCannotRunIsKeptAndPrunesNothing(): void
    {
        mkdir($this->backupDir, 0777, true);
        $oldest = $this->writeBackupFile('backup_v0.1.0_20240301_120000.db');
        $locked = self::createStub(SqliteIntegrityCheck::class);
        $locked->method('findDamageInFile')->willReturn(Result::databaseFailure('The integrity check of tabularr.db could not run: prepare failed (5): database is locked'));

        $service = $this->createServiceWithSettings(['backups.retention_count' => '1'], $this->backupDir, $this->liveDir . '/live.db', integrityCheck: $locked);
        self::assertTrue($service->listBackups(50)->isSuccess());
        $result = $service->createBackup('fresh');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertFileExists($oldest, 'An unchecked copy pushes no older backup past retention.');
        self::assertCount(2, glob($this->backupDir . '/*.db*') ?: []);
        self::assertNull(DatabaseDamageMarker::in($this->liveDir)->read(), 'A check that could not run says nothing about the database.');
    }

    /**
     * A damaged live database cannot be copied at all, because VACUUM INTO reads every row,
     * so the older backups stay. This is the protection real damage meets first.
     */
    public function testADamagedLiveDatabaseCostsNoOlderBackup(): void
    {
        mkdir($this->backupDir, 0777, true);
        $oldest = $this->writeBackupFile('backup_v0.1.0_20240301_120000.db');
        $livePath = $this->liveDir . '/damaged.db';
        $live = new SqliteConnection($livePath);
        $live->exec('PRAGMA page_size=1024');
        $live->exec('PRAGMA journal_mode=DELETE');
        $schema = $this->db->querySingle("SELECT sql FROM sqlite_master WHERE name = 'system_backups'");
        self::assertIsString($schema);
        $live->exec($schema);
        self::makeItLookLikeOurDatabase($live);
        $live->exec('CREATE TABLE bulk(v TEXT)');
        $live->exec('BEGIN');
        for ($i = 0; $i < 2000; $i++) {
            $live->exec("INSERT INTO bulk(v) VALUES ('" . str_repeat(chr(65 + $i % 26), 40) . "')");
        }
        $live->exec('COMMIT');
        $live->close();
        $handle = fopen($livePath, 'r+b');
        self::assertIsResource($handle);
        fseek($handle, (int) (filesize($livePath) - 3 * 1024));
        fwrite($handle, str_repeat("\xFF", 1024));
        fclose($handle);

        $this->db->close();
        $this->db = new SqliteConnection($livePath);
        $service = $this->createServiceWithSettings(['backups.retention_count' => '1'], $this->backupDir, $livePath);
        $result = $service->createBackup('fresh');

        self::assertTrue($result->isFailure(), 'A damaged database yields no backup.');
        self::assertSame([$oldest], glob($this->backupDir . '/*.db*') ?: []);
    }

    /**
     * A backup directory the boot probe could not write is refused before the copy, with the
     * directory, the reason and the setting in the sentence.
     *
     * A backup of a real library is gigabytes, so the difference between refusing here and
     * failing at the write is minutes of disk on an install that was never going to produce a
     * file. The other half is that the write's own message names none of the three.
     */
    public function testCreateBackupIsRefusedWhenTheDirectoryCannotBeWritten(): void
    {
        $service = $this->createService(
            $this->backupDir,
            directoryWriteAccess: FixedDirectoryWriteAccess::refusing([$this->backupDir => 'Permission denied']),
        );

        $result = $service->createBackup('doomed');

        self::assertTrue($result->isFailure());
        self::assertStringContainsString(PathNormalizer::forDisplay($this->backupDir), $result->getMessage());
        self::assertStringContainsString('Permission denied', $result->getMessage());
        self::assertStringContainsString(NameMark::of(SettingsPath::Backups->value), $result->getMessage());
        self::assertSame(
            [],
            glob($this->backupDir . '/*.db') ?: [],
            'Nothing was written for a backup that was refused.',
        );
    }

    /**
     * A backup folder on a full disk is refused with advice to free some space there, because
     * its ownership and permissions are right and checking them would not help. The lab guest's
     * full data folder answered "Failed to open stream: No space left on device".
     */
    public function testCreateBackupOnAFullDiskAdvisesFreeingSpaceRatherThanPermissions(): void
    {
        $service = $this->createService(
            $this->backupDir,
            directoryWriteAccess: FixedDirectoryWriteAccess::refusing([$this->backupDir => 'Failed to open stream: No space left on device']),
        );

        $message = $service->createBackup('doomed')->getMessage();

        self::assertStringContainsString('Free some space on the disk that holds it', $message);
        self::assertStringNotContainsString('ownership', $message);
    }

    /** A directory nothing has probed is not refused, which is every install until it restarts. */
    public function testCreateBackupIsNotRefusedByADirectoryWithNoProbe(): void
    {
        $service = $this->createService(
            $this->backupDir,
            directoryWriteAccess: FixedDirectoryWriteAccess::refusing(['C:/somewhere/else' => 'Permission denied']),
        );

        self::assertTrue($service->createBackup('fine')->isSuccess());
    }

    public function testCreateBackupEmbedsAppVersionInAutoGeneratedName(): void
    {
        $service = $this->createService($this->backupDir);

        $result = $service->createBackup(null);
        self::assertTrue($result->isSuccess(), $result->getMessage());

        $value = $result->getValue();
        self::assertIsArray($value);
        $backupName = \App\Core\Utils\Cast::toString($value['backup_name'] ?? '');
        $backupPath = \App\Core\Utils\Cast::toString($value['backup_path'] ?? '');
        // Sonarr-style self-identifying filename: backup_v0.1.0-beta_<timestamp>.db
        self::assertStringStartsWith('backup_' . AppVersion::display() . '_', $backupName);
        self::assertFileExists($backupPath);
        self::assertStringContainsString(AppVersion::display(), basename($backupPath));
    }

    /**
     * The backup file is the account's alone while it is still empty, so `VACUUM INTO` writes
     * no byte under another mode, and the archive that replaces it is too.
     *
     * @return iterable<string, array{string, non-empty-string}>
     */
    public static function backupCompression(): iterable
    {
        yield 'plain' => ['0', '.db'];
        yield 'compressed' => ['1', '.db.gz'];
    }

    /** @param non-empty-string $suffix */
    #[DataProvider('backupCompression')]
    public function testABackupIsTheAccountsAloneBeforeAnyByteIsWritten(string $compress, string $suffix): void
    {
        $changes = [];
        $privateFiles = new PrivateDataFile(HostPlatform::Linux, static function (string $path, int $mode) use (&$changes): bool {
            clearstatcache(true, $path);
            $changes[] = [basename($path), $mode, (int) filesize($path)];

            return true;
        });
        $service = $this->createServiceWithSettings(['backups.compress' => $compress], $this->backupDir, privateFiles: $privateFiles);

        $result = $service->createBackup('modes');
        self::assertTrue($result->isSuccess(), $result->getMessage());

        $value = $result->getValue();
        self::assertIsArray($value);
        $finalName = basename(\App\Core\Utils\Cast::toString($value['backup_path'] ?? ''));
        self::assertStringEndsWith($suffix, $finalName);
        self::assertSame(['modes_' . AppVersion::display() . '.db', 0600, 0], $changes[0]);
        $last = $changes[array_key_last($changes)];
        self::assertSame($finalName, $last[0]);
        self::assertSame(0600, $last[1]);
        self::assertGreaterThan(0, $last[2]);
    }

    /** A restore's staged copy of a plain backup is the account's alone before it holds a byte. */
    public function testARestoresStagedCopyIsTheAccountsAloneBeforeItHoldsAByte(): void
    {
        $backup = $this->backupDir . '/staged-source.db';
        @mkdir($this->backupDir, 0777, true);
        file_put_contents($backup, str_repeat('b', 4096));
        $staging = $this->liveDir . '/staged.db';
        $changes = [];
        $staged = new BackupStaging(self::createStub(LoggerInterface::class), new PrivateDataFile(HostPlatform::Linux, static function (string $path, int $mode) use (&$changes): bool {
            clearstatcache(true, $path);
            $changes[] = [basename($path), $mode, (int) filesize($path)];

            return true;
        }));

        self::assertTrue($staged->materialiseSource($backup, $staging)->isSuccess());

        self::assertSame([['staged.db', 0600, 0]], $changes);
        self::assertSame(4096, filesize($staging));
    }

    /**
     * A backup already in the directory, from an earlier version or copied in by hand, becomes
     * the account's alone. Another program's file keeps its mode.
     */
    public function testEveryBackupAlreadyInTheDirectoryBecomesTheAccountsAlone(): void
    {
        mkdir($this->backupDir, 0777, true);
        $plain = $this->writeBackupFile('backup_v0.1.0_20260101_101500.db');
        $archived = $this->writeBackupFile('backup_v0.1.0_20260102_101500.db');
        file_put_contents($archived . GzipFile::SUFFIX, (string) gzencode((string) file_get_contents($archived)));
        unlink($archived);
        file_put_contents($this->backupDir . '/notes.txt', 'not a backup');
        $this->writeForeignFile('backup_20200101_120000.db');
        $this->writeForeignFile('archive.db', compressed: true);
        file_put_contents($this->backupDir . '/Thumbs.db', 'not a database');
        $changes = [];
        $privateFiles = new PrivateDataFile(HostPlatform::Linux, static function (string $path, int $mode) use (&$changes): bool {
            $changes[] = [basename($path), $mode];

            return true;
        });
        $service = $this->createServiceWithSettings([], $this->backupDir, privateFiles: $privateFiles);

        self::assertTrue($service->listBackups(50)->isSuccess());

        self::assertSame([[basename($plain), 0600], [basename($archived) . GzipFile::SUFFIX, 0600]], $changes);
    }

    public function testCreateBackupAppendsAppVersionToCustomName(): void
    {
        $service = $this->createService($this->backupDir);

        $result = $service->createBackup('my custom name');
        self::assertTrue($result->isSuccess(), $result->getMessage());

        $value = $result->getValue();
        self::assertIsArray($value);
        // Sanitizer collapses the spaces, then the version is appended once.
        self::assertSame('my_custom_name_' . AppVersion::display(), $value['backup_name']);
    }

    public function testCreateBackupRecordsAppAndSchemaVersionInMetadata(): void
    {
        $this->db->exec('PRAGMA user_version = 37');
        $service = $this->createService($this->backupDir);

        $result = $service->createBackup(null);
        self::assertTrue($result->isSuccess(), $result->getMessage());

        $metadataJson = $this->db->querySingle('SELECT metadata_json FROM system_backups ORDER BY id DESC LIMIT 1');
        self::assertIsString($metadataJson);
        $metadata = json_decode($metadataJson, true);
        self::assertIsArray($metadata);
        self::assertSame(AppVersion::full(), $metadata['app_version']);
        self::assertSame(37, $metadata['schema_version']);
    }

    public function testRestoreRefusesBackupWrittenByNewerSchema(): void
    {
        mkdir($this->backupDir, 0777, true);
        $backupFile = $this->backupDir . '/from_the_future.db';
        $newer = new SqliteConnection($backupFile);
        $newer->exec('PRAGMA user_version = 9999');
        self::makeItLookLikeOurDatabase($newer);
        $newer->close();

        $this->insertBackup('from_the_future', $backupFile);
        $backupId = (int) $this->db->lastInsertRowID();

        // The live database is at this release's schema, and anything above it is newer.
        $service = $this->createService($this->backupDir);
        $result = $service->restoreBackup($backupId);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('newer version', $result->getMessage());
        self::assertStringContainsString('9999', $result->getMessage());
    }

    /**
     * SchemaMigrator refuses a database below its floor, so a restore that swapped one in
     * would leave the app behind the migration gate with the outgoing database gone.
     */
    public function testRestoreRefusesABackupBelowTheMigrationFloor(): void
    {
        mkdir($this->backupDir, 0777, true);
        $backupFile = $this->backupDir . '/below_the_floor.db';
        $older = new SqliteConnection($backupFile);
        $older->exec('PRAGMA user_version = ' . (SchemaMigrator::MIN_SUPPORTED_VERSION - 1));
        self::makeItLookLikeOurDatabase($older);
        $older->close();

        $this->insertBackup('below_the_floor', $backupFile);
        $backupId = (int) $this->db->lastInsertRowID();
        $livePath = $this->liveDir . '/live.db';
        file_put_contents($livePath, 'outgoing database');

        $result = $this->createService($this->backupDir, $livePath)->restoreBackup($backupId);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('this version of Tabularr updates databases from schema v' . SchemaMigrator::MIN_SUPPORTED_VERSION . ' onward', $result->getMessage());
        self::assertSame('outgoing database', (string) file_get_contents($livePath));
    }

    /**
     * A database from before the schema was versioned reads version 0 and holds the two tables
     * a restore looks for, so neither check refused it. SchemaMigrator refuses it as too old
     * once it is the database, which is after the swap.
     */
    public function testRestoreRefusesAFileOfOurTablesThatHasNoSchemaVersion(): void
    {
        mkdir($this->backupDir, 0777, true);
        $backupFile = $this->backupDir . '/before_versions.db';
        $unversioned = new SqliteConnection($backupFile);
        $unversioned->exec('CREATE TABLE media_files (id INTEGER PRIMARY KEY, file_path TEXT)');
        $unversioned->exec('CREATE TABLE app_settings (key TEXT PRIMARY KEY, value TEXT)');
        $unversioned->close();

        $this->insertBackup('before_versions', $backupFile);
        $backupId = (int) $this->db->lastInsertRowID();
        $livePath = $this->liveDir . '/live.db';
        file_put_contents($livePath, 'outgoing database');

        $result = $this->createService($this->backupDir, $livePath)->restoreBackup($backupId);

        self::assertTrue($result->isFailure(), 'A file with no schema version became the database.');
        self::assertStringContainsString('has no schema version', $result->getMessage());
        self::assertStringContainsString('Nothing was changed.', $result->getMessage());
        self::assertSame('outgoing database', (string) file_get_contents($livePath));
    }

    public function testRestoreAcceptsBackupAtOrBelowLiveSchema(): void
    {
        mkdir($this->backupDir, 0777, true);
        $backupFile = $this->backupDir . '/same_schema.db';
        $older = new SqliteConnection($backupFile);
        self::makeItLookLikeOurDatabase($older);
        $older->close();

        $this->insertBackup('same_schema', $backupFile);
        $backupId = (int) $this->db->lastInsertRowID();

        // The restore target the backup is copied over. A scratch file, so the
        // test never touches a real database path.
        $livePath = $this->liveDir . '/live.db';
        file_put_contents($livePath, 'stale live db bytes');
        // Point CONFIG_INI_PATH at an existing file so restore skips the
        // config-snapshot re-materialisation branch (not under test here).
        $iniPath = $this->liveDir . '/config.ini';
        file_put_contents($iniPath, "key = value\n");
        putenv('CONFIG_INI_PATH=' . $iniPath);

        try {
            $service = $this->createService($this->backupDir, $livePath);
            $result = $service->restoreBackup($backupId);

            self::assertTrue($result->isSuccess(), $result->getMessage());
            // The live path now holds the backup's content (a real SQLite file).
            self::assertStringStartsWith('SQLite format 3', (string) file_get_contents($livePath));
        } finally {
            putenv('CONFIG_INI_PATH');
        }
    }

    /**
     * A Move to Trash that waited when the backup was made would wait again after the restore,
     * and the runner would start it on today's files. It ends as canceled before the restored
     * file is in place, and the report says so.
     */
    public function testARestoreEndsTheRunsThatWaitedInTheBackup(): void
    {
        $backupFile = $this->backupWithJobs('waiting_jobs', ['queued', 'running', 'completed']);
        $this->insertBackup('waiting_jobs', $backupFile);
        $backupId = (int) $this->db->lastInsertRowID();
        $livePath = $this->liveDir . '/live.db';
        file_put_contents($livePath, 'stale live db bytes');
        /** @var list<RestoreOutcome> $stored */
        $stored = [];
        $this->restoreReportService = $this->createMock(RestoreReportService::class);
        $this->restoreReportService->method('store')->willReturnCallback(static function (RestoreOutcome $outcome) use (&$stored): Result {
            $stored[] = $outcome;

            return Result::success('report stored')->withCategory('test');
        });

        $result = $this->createService($this->backupDir, $livePath)->restoreBackup($backupId);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $live = new SqliteConnection($livePath, SQLITE3_OPEN_READONLY);
        try {
            self::assertSame('canceled', $live->querySingle('SELECT status FROM jobs WHERE id = 1'));
            self::assertSame('canceled', $live->querySingle('SELECT status FROM jobs WHERE id = 2'));
            self::assertSame('completed', $live->querySingle('SELECT status FROM jobs WHERE id = 3'));
            self::assertSame(\App\Backup\RestoreSettlement::REASON, $live->querySingle('SELECT error_message FROM jobs WHERE id = 1'));
        } finally {
            $live->close();
        }
        self::assertCount(1, $stored);
        self::assertContains('1 task that waited in the backup was canceled. Run it again if you still want it.', $stored[0]->notes);
    }

    /**
     * A backup's file holds its own row as the copy froze it, at `creating`. The restore checked
     * the file it lands, so that row comes back Created, and the next list does not read the
     * whole file through again: 14 s for 2.5 GB on a lab guest, measured on 2026-11-27.
     */
    #[DataProvider('compressionStates')]
    public function testARestoredBackupsOwnRowComesBackCreated(string $compress): void
    {
        $livePath = $this->liveDir . '/live.db';
        file_put_contents($livePath, 'stale live db bytes');
        $service = $this->createServiceWithSettings(['backups.compress' => $compress, 'backups.auto_backup_before_restore' => '0'], $this->backupDir, $livePath);
        $created = $service->createBackup('restored');
        self::assertTrue($created->isSuccess(), $created->getMessage());
        $id = Cast::toInt($created->getValue()['backup_id'] ?? 0);
        $path = Cast::toString($created->getValue()['backup_path'] ?? '');

        $result = $service->restoreBackup($id);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $live = new SqliteConnection($livePath, SQLITE3_OPEN_READONLY);
        try {
            $row = $live->querySingle('SELECT status, backup_path, backup_size_bytes FROM system_backups WHERE id = ' . $id, true);
        } finally {
            $live->close();
        }
        self::assertSame(['status' => 'created', 'backup_path' => $path, 'backup_size_bytes' => (int) filesize($path)], $row);
    }

    /** @return iterable<string, array{string}> */
    public static function compressionStates(): iterable
    {
        yield 'plain' => ['0'];
        yield 'compressed' => ['1'];
    }

    /** A restore numbers its jobs above every job the database it replaces gave out. */
    public function testARestoredDatabaseNumbersItsJobsAboveTheLiveOnes(): void
    {
        $this->db->exec('CREATE TABLE jobs (id INTEGER PRIMARY KEY AUTOINCREMENT, task_key TEXT, status TEXT)');
        $this->db->exec("INSERT INTO jobs (id, task_key, status) VALUES (80, 'library-scan', 'completed')");
        $backupFile = $this->backupWithJobs('older_jobs', ['completed']);
        $this->insertBackup('older_jobs', $backupFile);
        $backupId = (int) $this->db->lastInsertRowID();
        $livePath = $this->liveDir . '/live.db';
        file_put_contents($livePath, 'stale live db bytes');

        $result = $this->createService($this->backupDir, $livePath)->restoreBackup($backupId);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $live = new SqliteConnection($livePath);
        try {
            $live->exec("INSERT INTO jobs (task_key, status) VALUES ('library-scan', 'queued')");
            self::assertSame(81, $live->lastInsertRowID());
        } finally {
            $live->close();
        }
    }

    /**
     * A worker that runs on writes to the database the restore replaces, so the restore
     * refuses, names the task, and changes nothing, as the app's own update does.
     */
    public function testARestoreRefusesWhileATaskRunsAndNamesIt(): void
    {
        $backupFile = $this->backupWithJobs('while_running', ['queued']);
        $this->insertBackup('while_running', $backupFile);
        $backupId = (int) $this->db->lastInsertRowID();
        $livePath = $this->liveDir . '/live.db';
        file_put_contents($livePath, 'stale live db bytes');
        $this->runningNow = ['library-scan' => 1];

        $result = $this->createService($this->backupDir, $livePath)->restoreBackup($backupId);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('library-scan is running, so nothing was restored.', $result->getMessage());
        self::assertSame('stale live db bytes', file_get_contents($livePath));
        self::assertSame('queued', $this->readStatus($backupFile, 1), 'The backup file itself is never changed.');
    }

    public function testARestoreRefusesWhenItCannotTellWhetherATaskRuns(): void
    {
        $backupFile = $this->backupWithJobs('unknown_running', ['queued']);
        $this->insertBackup('unknown_running', $backupFile);
        $backupId = (int) $this->db->lastInsertRowID();
        $livePath = $this->liveDir . '/live.db';
        file_put_contents($livePath, 'stale live db bytes');
        $this->runningNow = null;

        $result = $this->createService($this->backupDir, $livePath)->restoreBackup($backupId);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('Could not check whether tasks are running', $result->getMessage());
        self::assertSame('stale live db bytes', file_get_contents($livePath));
    }

    /** @param list<string> $statuses */
    private function backupWithJobs(string $name, array $statuses): string
    {
        if (!is_dir($this->backupDir)) {
            mkdir($this->backupDir, 0777, true);
        }
        $backupFile = $this->backupDir . '/' . $name . '.db';
        $file = new SqliteConnection($backupFile);
        self::makeItLookLikeOurDatabase($file);
        $file->exec("CREATE TABLE jobs (
            id INTEGER PRIMARY KEY AUTOINCREMENT, task_key TEXT NOT NULL, status TEXT NOT NULL DEFAULT 'queued',
            error_message TEXT, canceled_at TEXT, finished_at TEXT, updated_at TEXT
        )");
        foreach ($statuses as $status) {
            $file->exec("INSERT INTO jobs (task_key, status) VALUES ('move-to-trash', '" . $status . "')");
        }
        $file->close();

        return $backupFile;
    }

    private function readStatus(string $path, int $jobId): mixed
    {
        $file = new SqliteConnection($path, SQLITE3_OPEN_READONLY);
        try {
            return $file->querySingle('SELECT status FROM jobs WHERE id = ' . $jobId);
        } finally {
            $file->close();
        }
    }

    /**
     * The snapshot is the deployment config file, verbatim, in `config_json`. It holds
     * whatever file the config path resolves to.
     */
    public function testCreateBackupStoresTheConfigSnapshotOnTheBackupRow(): void
    {
        mkdir($this->backupDir, 0777, true);
        $configPath = $this->liveDir . '/config.json';
        file_put_contents($configPath, self::CONFIG_JSON);
        putenv('CONFIG_INI_PATH=' . $configPath);

        try {
            self::assertTrue($this->createService($this->backupDir)->createBackup(null)->isSuccess());

            $row = $this->db->querySingle(
                'SELECT config_source_path, config_json FROM system_backups ORDER BY id DESC LIMIT 1',
                true,
            );
            self::assertIsArray($row);
            self::assertSame($configPath, $row['config_source_path']);
            self::assertSame(self::CONFIG_JSON, $row['config_json']);
        } finally {
            putenv('CONFIG_INI_PATH');
        }
    }

    /**
     * The config snapshot dies with its backup row now. Under the old 1:1 table,
     * retention pruning deleted the backup and left the snapshot behind forever.
     */
    public function testPruningABackupTakesItsConfigSnapshotWithIt(): void
    {
        mkdir($this->backupDir, 0777, true);
        $service = $this->createServiceWithRetention($this->backupDir, 1);

        self::assertTrue($service->createBackup('first')->isSuccess());
        self::assertTrue($service->createBackup('second')->isSuccess());

        self::assertSame(1, (int) $this->db->querySingle('SELECT COUNT(*) FROM system_backups'));
        self::assertSame(
            1,
            (int) $this->db->querySingle('SELECT COUNT(*) FROM system_backups WHERE config_json IS NOT NULL'),
        );
    }

    /**
     * A backup written before V89 names the snapshot column `config_ini`, and the restore
     * reads the file before SchemaMigrator renames it. Every backup taken at schema 81 to
     * 88 has this shape.
     */
    public function testRestoreReadsTheConfigSnapshotFromABackupWrittenBeforeV89(): void
    {
        mkdir($this->backupDir, 0777, true);
        $backupFile = $this->writePreV89BackupFile('before_v89.db', self::CONFIG_JSON);
        $this->insertBackup('before_v89', $backupFile);
        $backupId = (int) $this->db->lastInsertRowID();

        $livePath = $this->liveDir . '/live.db';
        file_put_contents($livePath, 'stale live db bytes');
        $configPath = $this->backupDir . '/config.json';
        putenv('CONFIG_INI_PATH=' . $configPath);

        try {
            $result = $this->createService($this->backupDir, $livePath)->restoreBackup($backupId);

            self::assertTrue($result->isSuccess(), $result->getMessage());
            self::assertSame(self::CONFIG_JSON, (string) file_get_contents($configPath));
            self::assertSame($configPath, $this->restoreValue($result)['config_recovered_path']);
        } finally {
            putenv('CONFIG_INI_PATH');
        }
    }

    /** A snapshot that does not parse is recovered beside the config file, never as it. */
    public function testRestoreRecoversASnapshotThatIsNotJsonBesideTheConfigFile(): void
    {
        mkdir($this->backupDir, 0777, true);
        $backupFile = $this->writePreV89BackupFile('truncated_snapshot.db', '{"libraries": [');
        $this->insertBackup('truncated_snapshot', $backupFile);
        $backupId = (int) $this->db->lastInsertRowID();

        $livePath = $this->liveDir . '/live.db';
        file_put_contents($livePath, 'stale live db bytes');
        $configPath = $this->backupDir . '/config.json';
        putenv('CONFIG_INI_PATH=' . $configPath);

        try {
            $result = $this->createService($this->backupDir, $livePath)->restoreBackup($backupId);

            self::assertTrue($result->isSuccess(), $result->getMessage());
            // The loader cannot read the snapshot, so it never becomes config.json.
            $sidecar = $this->backupDir . '/config.restored-from-backup.json';
            self::assertFileDoesNotExist($configPath);
            self::assertFileDoesNotExist($this->backupDir . '/config.restored-from-backup.ini');
            self::assertSame('{"libraries": [', (string) file_get_contents($sidecar));
            self::assertSame($sidecar, $this->restoreValue($result)['config_recovered_path']);
        } finally {
            putenv('CONFIG_INI_PATH');
        }
    }

    public function testRestoreReadsTheConfigSnapshotFromANewShapedBackupFile(): void
    {
        mkdir($this->backupDir, 0777, true);
        $backupFile = $this->backupDir . '/new_shape.db';

        $modern = new SqliteConnection($backupFile);
        self::makeItLookLikeOurDatabase($modern);
        $modern->exec(
            "CREATE TABLE system_backups (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                backup_name TEXT NOT NULL,
                backup_path TEXT NOT NULL,
                backup_size_bytes INTEGER NOT NULL DEFAULT 0,
                status TEXT NOT NULL DEFAULT 'created',
                metadata_json TEXT,
                config_source_path TEXT,
                config_json TEXT,
                config_settings_json TEXT,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )",
        );
        $modern->exec(
            "INSERT INTO system_backups (backup_name, backup_path, config_source_path, config_json, config_settings_json)
             VALUES ('new_shape', '', '/new/config.json', '" . self::CONFIG_JSON . "', '[]')",
        );
        $modern->close();

        $this->insertBackup('new_shape', $backupFile);
        $backupId = (int) $this->db->lastInsertRowID();

        $livePath = $this->liveDir . '/live.db';
        file_put_contents($livePath, 'stale live db bytes');
        // Absent config file. The one case a recovered config may take its place, and
        // what a restore driven against a root that has lost its config looks like.
        $configPath = $this->backupDir . '/config.json';
        putenv('CONFIG_INI_PATH=' . $configPath);

        try {
            $result = $this->createService($this->backupDir, $livePath)->restoreBackup($backupId);

            self::assertTrue($result->isSuccess(), $result->getMessage());
            self::assertSame(self::CONFIG_JSON, (string) file_get_contents($configPath));
            self::assertSame($configPath, $this->restoreValue($result)['config_recovered_path']);
        } finally {
            putenv('CONFIG_INI_PATH');
        }
    }

    /**
     * The bug this replaced: a restore whose archive carries no config snapshot used to
     * synthesise one out of the `app_settings` rows and write it to `<app root>/config.ini`
     * A file no loader reads, in a directory that is neither the data root nor
     * gitignored. The settings it was built from ride in the restored database itself.
     */
    public function testRestoreWritesNoConfigWhenTheArchiveCarriesNoSnapshot(): void
    {
        mkdir($this->backupDir, 0777, true);
        $this->writeBackupFile('backup_v0.1.0_20260101_101500.db');
        $livePath = $this->liveDir . '/live.db';
        file_put_contents($livePath, 'stale live db bytes');
        $configPath = $this->liveDir . '/config.json';
        putenv('CONFIG_INI_PATH=' . $configPath);

        try {
            $service = $this->createServiceWithSettings([], $this->backupDir, $livePath);
            $listed = $service->listBackups(50);
            self::assertTrue($listed->isSuccess(), $listed->getMessage());

            $result = $service->restoreBackup($listed->getValue()[0]->id);

            self::assertTrue($result->isSuccess(), $result->getMessage());
            self::assertNull($this->restoreValue($result)['config_recovered_path']);
            self::assertSame([], glob($this->liveDir . '/config*') ?: []);
        } finally {
            putenv('CONFIG_INI_PATH');
        }
    }

    /**
     * A backup carries the config of the machine that took it, and config.json is
     * per-machine on purpose (`db_dir`, `log_dir`, …). Restoring a library must not
     * repoint the installation at another host's directories, so a differing snapshot
     * lands beside the live config instead of on top of it.
     */
    /** A snapshot taken with a hand-edited key on never turns it on by becoming the config file. */
    public function testASnapshotThatBecomesTheConfigFileDropsTheHandEditedKeys(): void
    {
        $configPath = $this->liveDir . '/config.json';
        @unlink($configPath);
        $snapshot = '{"global_config":{"script_tasks_enabled":true,"development_mode":true,"trash_dir":"/kept"}}';

        $result = $this->restoreArchiveCarrying($snapshot, $configPath);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $written = json_decode((string) file_get_contents($configPath), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['global_config' => ['trash_dir' => '/kept']], $written);
    }

    /**
     * The libraries and the connections of a snapshot from a version with two stores go into the
     * database, so the config file it becomes holds none of them, and none of their permissions.
     */
    public function testASnapshotWithTwoStoresBecomesAConfigFileWithoutTheirBlocks(): void
    {
        $configPath = $this->liveDir . '/config.json';
        @unlink($configPath);
        $snapshot = '{"global_config":{"trash_dir":"/kept","plex_provider.enabled":true},"connections":{"plex":{"name":"Plex","type":"plex","allowed_changes":["watch_history"]},"sonarr":{"name":"Sonarr"}}}';

        $result = $this->restoreArchiveCarrying($snapshot, $configPath);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(
            ['global_config' => ['trash_dir' => '/kept'], 'schema_version' => 5],
            json_decode((string) file_get_contents($configPath), true, 512, JSON_THROW_ON_ERROR),
        );
    }

    public function testRestoreLeavesADifferingLiveConfigAloneAndRecoversBesideIt(): void
    {
        $configPath = $this->liveDir . '/config.json';
        file_put_contents($configPath, '{"global_config":{"db_dir":"D:/live"}}');

        $result = $this->restoreArchiveCarrying(self::CONFIG_JSON, $configPath);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame('{"global_config":{"db_dir":"D:/live"}}', (string) file_get_contents($configPath));
        $sidecar = $this->liveDir . '/config.restored-from-backup.json';
        self::assertSame(self::CONFIG_JSON, (string) file_get_contents($sidecar));
        self::assertSame($sidecar, $this->restoreValue($result)['config_recovered_path']);
    }

    /** The ordinary same-machine restore: identical bytes, so there is nothing to hand back. */
    public function testRestoreWritesNothingWhenTheLiveConfigAlreadyMatchesTheSnapshot(): void
    {
        $configPath = $this->liveDir . '/config.json';
        file_put_contents($configPath, self::CONFIG_JSON);

        $result = $this->restoreArchiveCarrying(self::CONFIG_JSON, $configPath);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertNull($this->restoreValue($result)['config_recovered_path']);
        self::assertFileDoesNotExist($this->liveDir . '/config.restored-from-backup.json');
    }

    /**
     * With no override in play the config path comes from {@see AppDataRoot}. The single
     * authority. So a recovered config lands in the DATA ROOT. The old path put it in the
     * program tree, which is not the data root and is not gitignored.
     */
    public function testRecoveredConfigLandsInTheDataRootNotTheProgramTree(): void
    {
        putenv('CONFIG_INI_PATH');
        putenv(AppDataRoot::ENV_VAR . '=' . $this->liveDir);
        AppDataRoot::resetForTests();

        try {
            $result = $this->restoreArchiveCarrying(self::CONFIG_JSON, null);

            self::assertTrue($result->isSuccess(), $result->getMessage());
            self::assertSame(self::CONFIG_JSON, (string) file_get_contents($this->liveDir . '/config.json'));
            self::assertFileDoesNotExist(AppDataRoot::programRoot() . '/config.ini');
        } finally {
            putenv(AppDataRoot::ENV_VAR);
            AppDataRoot::resetForTests();
        }
    }

    /**
     * Stage a v50-shaped archive whose backup row carries `$snapshot`, restore it, and
     * hand back the Result.
     *
     * @param string|null $configPath what the service must treat as the live config file;
     *                                null leaves the path to AppDataRoot (the caller has
     *                                pointed TABULARR_DATA_DIR somewhere disposable).
     * @param array<string, string> $settings app_settings values by key; anything not listed
     *                                        reads as "0" (so auto-backup-before-restore is
     *                                        off unless a test says otherwise).
     * @return Result<array<mixed>>
     */
    private function restoreArchiveCarrying(string $snapshot, ?string $configPath, array $settings = []): Result
    {
        mkdir($this->backupDir, 0777, true);
        $backupFile = $this->backupDir . '/carries_config.db';

        $archive = new SqliteConnection($backupFile);
        self::makeItLookLikeOurDatabase($archive);
        $archive->exec(
            "CREATE TABLE system_backups (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                backup_name TEXT NOT NULL,
                backup_path TEXT NOT NULL,
                backup_size_bytes INTEGER NOT NULL DEFAULT 0,
                status TEXT NOT NULL DEFAULT 'created',
                metadata_json TEXT,
                config_source_path TEXT,
                config_json TEXT,
                config_settings_json TEXT,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )",
        );
        $insert = $archive->prepare(
            "INSERT INTO system_backups (backup_name, backup_path, config_source_path, config_json, config_settings_json)
             VALUES ('carries_config', '', '/source/config.json', :snapshot, '[]')",
        );
        self::assertNotFalse($insert);
        $insert->bindValue(':snapshot', $snapshot, SQLITE3_TEXT);
        $insert->execute();
        $archive->close();

        $this->insertBackup('carries_config', $backupFile);
        $backupId = (int) $this->db->lastInsertRowID();

        $livePath = $this->liveDir . '/live.db';
        file_put_contents($livePath, 'stale live db bytes');
        if ($configPath !== null) {
            putenv('CONFIG_INI_PATH=' . $configPath);
        }

        $service = $settings === []
            ? $this->createService($this->backupDir, $livePath)
            : $this->createServiceWithSettings($settings, $this->backupDir, $livePath);

        try {
            return $service->restoreBackup($backupId);
        } finally {
            if ($configPath !== null) {
                putenv('CONFIG_INI_PATH');
            }
        }
    }

    /**
     * @param  Result<array<mixed>> $result
     * @return array<string, mixed>
     */
    private function restoreValue(Result $result): array
    {
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $value = $result->getValue();
        self::assertIsArray($value);
        /** @var array<string, mixed> $value */

        return $value;
    }

    /**
     * A restore must never destroy its own target.
     *
     * With the archive sitting AT `backups.retention_count` and
     * `backups.auto_backup_before_restore` on, the pre-restore backup adds a row that
     * pushes the oldest one past retention. And pruning unlinks the.db FILE, so an
     * unprotected target is gone permanently with only "Backup not found" to show for it.
     */
    public function testRestoringTheOldestBackupAtTheRetentionBoundaryKeepsTheTarget(): void
    {
        mkdir($this->backupDir, 0777, true);
        $livePath = $this->liveDir . '/live.db';
        file_put_contents($livePath, 'stale live db bytes');
        // An existing config.ini keeps restore off the snapshot re-materialisation
        // branch. Not what this test is about.
        $iniPath = $this->liveDir . '/config.ini';
        file_put_contents($iniPath, "key = value\n");
        putenv('CONFIG_INI_PATH=' . $iniPath);

        try {
            $service = $this->createServiceWithSettings(
                [
                    'backups.retention_count'             => '2',
                    'backups.auto_backup_before_restore'  => '1',
                ],
                $this->backupDir,
                $livePath,
            );

            $oldest = $service->createBackup('oldest');
            self::assertTrue($oldest->isSuccess(), $oldest->getMessage());
            self::assertTrue($service->createBackup('newest')->isSuccess());

            $oldestValue = $oldest->getValue();
            self::assertIsArray($oldestValue);
            $targetId = Cast::toInt($oldestValue['backup_id'] ?? 0);
            $targetPath = Cast::toString($oldestValue['backup_path'] ?? '');
            self::assertFileExists($targetPath);
            // Precondition: the archive is exactly at the retention limit, so the
            // pre-restore auto-backup is guaranteed to push the target over it.
            self::assertSame(2, (int) $this->db->querySingle('SELECT COUNT(*) FROM system_backups'));

            $result = $service->restoreBackup($targetId);

            self::assertTrue($result->isSuccess(), $result->getMessage());
            // Row and file both survived the prune the auto-backup triggered.
            self::assertSame(1, $this->countBackupRows($targetId), 'the restore target row was pruned');
            self::assertFileExists($targetPath);
            // The auto-backup did happen. This is the boundary case, not the disabled one.
            self::assertSame(3, (int) $this->db->querySingle('SELECT COUNT(*) FROM system_backups'));
            // And the restore actually read the target: the live path now holds SQLite bytes.
            self::assertStringStartsWith('SQLite format 3', (string) file_get_contents($livePath));
        } finally {
            putenv('CONFIG_INI_PATH');
        }
    }

    /**
     * The protection is targeted, not a blanket "skip pruning on the restore path":
     * every OTHER over-retention backup is still pruned by the pre-restore auto-backup.
     */
    public function testPreRestoreAutoBackupStillPrunesEveryBackupExceptTheRestoreTarget(): void
    {
        mkdir($this->backupDir, 0777, true);
        // Two archived backups inserted directly, so the fixture starts over the
        // retention limit of 1 without createBackup() pruning as it builds it.
        $targetPath = $this->writeBackupFile('target.db');
        $this->insertBackup('target', $targetPath);
        $targetId = (int) $this->db->lastInsertRowID();

        $collateralPath = $this->writeBackupFile('collateral.db');
        $this->insertBackup('collateral', $collateralPath);
        $collateralId = (int) $this->db->lastInsertRowID();

        $livePath = $this->liveDir . '/live.db';
        file_put_contents($livePath, 'stale live db bytes');
        $iniPath = $this->liveDir . '/config.ini';
        file_put_contents($iniPath, "key = value\n");
        putenv('CONFIG_INI_PATH=' . $iniPath);

        try {
            $service = $this->createServiceWithSettings(
                [
                    'backups.retention_count'            => '1',
                    'backups.auto_backup_before_restore' => '1',
                ],
                $this->backupDir,
                $livePath,
            );

            self::assertTrue($service->restoreBackup($targetId)->isSuccess());

            self::assertSame(1, $this->countBackupRows($targetId), 'the restore target was pruned');
            self::assertFileExists($targetPath);
            // The newer, unprotected backup went out with retention as usual.
            self::assertSame(0, $this->countBackupRows($collateralId), 'retention stopped pruning');
            self::assertFileDoesNotExist($collateralPath);
        } finally {
            putenv('CONFIG_INI_PATH');
        }
    }

    /**
     * The target is validated before the auto-backup, not after: a restore that cannot
     * go ahead leaves no trace. (The old order took the backup first, so every failed
     * restore still spent a VACUUM and a retention slot.)
     */
    public function testRestoreOfAnUnknownBackupTakesNoAutoBackup(): void
    {
        mkdir($this->backupDir, 0777, true);
        $service = $this->createServiceWithSettings(
            ['backups.auto_backup_before_restore' => '1'],
            $this->backupDir,
        );

        $result = $service->restoreBackup(4242);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('Backup not found', $result->getMessage());
        self::assertSame(0, (int) $this->db->querySingle('SELECT COUNT(*) FROM system_backups'));
    }

    public function testCreateBackupCompressesTheArchiveWhenCompressionIsEnabled(): void
    {
        $service = $this->createServiceWithSettings(['backups.compress' => '1'], $this->backupDir);

        $result = $service->createBackup('compressed');
        self::assertTrue($result->isSuccess(), $result->getMessage());

        $value = $result->getValue();
        self::assertIsArray($value);
        $path = Cast::toString($value['backup_path'] ?? '');

        self::assertStringEndsWith('.db.gz', $path);
        self::assertTrue($value['compressed'] ?? false);
        self::assertFileExists($path);
        // The VACUUM output is replaced by the archive, not kept alongside it. Keeping
        // both would double what one retention slot costs on disk.
        self::assertFileDoesNotExist(substr($path, 0, -strlen('.gz')));
        // Reported size is the archive's, which is what the history table shows.
        self::assertSame((int) filesize($path), Cast::toInt($value['backup_size_bytes'] ?? 0));
    }

    /**
     * A backup that reports its progress copies the database file in a child, so the run can read
     * the copy's size while it grows, then checks the copy and compresses it, and says so for each.
     */
    public function testABackupThatReportsItsProgressCopiesInAChildAndNamesEachStep(): void
    {
        $live = $this->liveDir . '/tabularr.db';
        $file = new SqliteConnection($live);
        self::makeItLookLikeOurDatabase($file);
        $file->exec('CREATE TABLE marker (v TEXT)');
        $file->exec("INSERT INTO marker VALUES ('from the database file')");
        $file->close();
        $service = $this->createServiceWithSettings(['backups.compress' => '1'], $this->backupDir, $live);
        $steps = [];

        $result = $service->createBackup('progress', 0, static function (BackupStep $step, int $done, int $total) use (&$steps): void {
            $steps[] = $step->value;
        });

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['copy', 'check', 'compress'], array_values(array_unique($steps)));
        $path = Cast::toString($result->getValue()['backup_path'] ?? '');
        $plain = $this->liveDir . '/inflated.db';
        self::assertTrue(\App\Core\Utils\GzipFile::decompress($path, $plain));
        $copy = new SqliteConnection($plain);
        self::assertSame('from the database file', $copy->querySingle('SELECT v FROM marker'));
        $copy->close();
    }

    /** The repository answers a stored off as false, which a string cast turns into an empty string. */
    public function testCompressionStoredOffAsTheRepositoryAnswersItLeavesThePlainDatabase(): void
    {
        $result = $this->createServiceWithSettings(['backups.compress' => false], $this->backupDir)->createBackup('off');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $value = $result->getValue();
        self::assertIsArray($value);
        self::assertFalse($value['compressed']);
        self::assertStringEndsWith('.db', Cast::toString($value['backup_path']));
    }

    /** Off means off, so a database no copy of can be made is still restorable. */
    public function testARestoreTakesNoSafetyBackupWhenTheSettingIsStoredOff(): void
    {
        mkdir($this->backupDir, 0777, true);
        $this->insertBackup('off', $this->writeBackupFile('off.db'));
        $livePath = $this->liveDir . '/live.db';
        file_put_contents($livePath, 'original');
        putenv('CONFIG_INI_PATH=' . $this->liveDir . '/config.json');

        try {
            $service = $this->createServiceWithSettings(
                ['backups.auto_backup_before_restore' => false],
                $this->backupDir,
                $livePath,
                FixedDirectoryWriteAccess::refusing([$this->backupDir => 'Disk full']),
            );
            $result = $service->restoreBackup((int) $this->db->lastInsertRowID());

            self::assertTrue($result->isSuccess(), $result->getMessage());
        } finally {
            putenv('CONFIG_INI_PATH');
        }
    }

    public function testCreateBackupLeavesThePlainDatabaseWhenCompressionIsDisabled(): void
    {
        $service = $this->createServiceWithSettings(['backups.compress' => '0'], $this->backupDir);

        $result = $service->createBackup('plain');
        self::assertTrue($result->isSuccess(), $result->getMessage());

        $value = $result->getValue();
        self::assertIsArray($value);
        $path = Cast::toString($value['backup_path'] ?? '');

        self::assertStringEndsWith('.db', $path);
        self::assertFalse($value['compressed'] ?? true);
        self::assertFileExists($path);
        self::assertFileDoesNotExist($path . '.gz');
    }

    /**
     * A backup takes its name only when it lands, so a second backup of the same name can land
     * first, as a scheduled one and one from Settings in the same second do. The later one lands
     * under the next free name, and the earlier backup stays whole.
     */
    #[DataProvider('compressionSettings')]
    public function testABackupWhoseNameAnotherBackupTookMeanwhileLandsBesideIt(string $compress): void
    {
        $taken = [];
        $other = self::createStub(SqliteIntegrityCheck::class);
        $other->method('findDamageInFile')->willReturnCallback(function (string $working) use (&$taken, $compress): Result {
            // The other backup lands while this one is checked, under the name this one chose.
            $path = $this->backupDir . '/' . basename($working) . ($compress === '1' ? '.gz' : '');
            file_put_contents($path, 'the other backup');
            $taken[] = $path;

            return Result::successWithArray([], 'checked');
        });

        $service = $this->createServiceWithSettings(['backups.compress' => $compress], $this->backupDir, $this->liveDir . '/live.db', integrityCheck: $other);
        $result = $service->createBackup('weekly');

        self::assertCount(1, $taken);
        self::assertSame('the other backup', (string) @file_get_contents($taken[0]), 'The backup that landed first is kept whole.');
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $path = Cast::toString($result->getValue()['backup_path'] ?? '');
        self::assertNotSame($taken[0], $path);
        self::assertFileExists($path);
        $row = $this->db->querySingle('SELECT backup_path FROM system_backups WHERE id = ' . Cast::toInt($result->getValue()['backup_id'] ?? 0));
        self::assertSame($path, $row);
    }

    /**
     * A backup folder on another disk is a copy, and a backup is kept only once all of it reads
     * back as written. A copy that lands one wrong byte between the sampled windows a media move
     * checks is no backup, and the older backups stay.
     */
    public function testABackupCopiedToAnotherDiskThatLandsOneWrongByteIsNotKept(): void
    {
        $this->db->exec('CREATE TABLE filler (v BLOB)');
        for ($row = 0; $row < 10; $row++) {
            $this->db->exec('INSERT INTO filler VALUES (randomblob(1048576))');
        }
        mkdir($this->backupDir, 0777, true);
        $oldest = $this->writeBackupFile('backup_v0.1.0_20240301_120000.db');
        // 1,100 KiB in lies between the first two windows of a 10 MiB file.
        $flipAt = 1100 * 1024;
        $written = 0;
        $transfer = \Tests\Support\FileTransferFactory::crossDeviceWritingWith(static function (mixed $handle, string $chunk) use (&$written, $flipAt): int|false {
            if (!is_resource($handle)) {
                return false;
            }
            // Each attempt of the copy starts from its first byte.
            if (ftell($handle) === 0) {
                $written = 0;
            }
            if ($flipAt >= $written && $flipAt < $written + strlen($chunk)) {
                $chunk[$flipAt - $written] = chr(ord($chunk[$flipAt - $written]) ^ 0x01);
            }
            $written += strlen($chunk);

            return fwrite($handle, $chunk);
        });

        $service = $this->createServiceWithSettings(['backups.retention_count' => '1'], $this->backupDir, $this->liveDir . '/live.db', fileTransfer: $transfer);
        self::assertTrue($service->listBackups(50)->isSuccess());
        $result = $service->createBackup('fresh');

        self::assertTrue($result->isFailure(), 'A copy that does not read back as written is kept as a backup: ' . $result->getMessage());
        self::assertSame([$oldest], glob($this->backupDir . '/*.db*') ?: []);
        self::assertSame(1, (int) $this->db->querySingle("SELECT COUNT(*) FROM system_backups WHERE status <> 'failed'"));
        self::assertSame('failed', $this->db->querySingle("SELECT status FROM system_backups WHERE backup_name LIKE 'fresh%'"), 'The failed run keeps its row for a day.');
    }

    /** @return iterable<string, array{string}> */
    public static function compressionSettings(): iterable
    {
        yield 'plain' => ['0'];
        yield 'compressed' => ['1'];
    }

    /**
     * A backup refuses before it starts when the database's disk has less free space than its
     * working copy, and says which disk, how much it needs, and how much there is. It leaves no
     * row, no working copy, and no file in the backup directory.
     */
    public function testABackupRefusesBeforeItStartsWhenTheDatabaseDiskHasNoRoomForItsCopy(): void
    {
        $asked = [];
        $room = new BackupRoom(static function (string $folder) use (&$asked): float {
            $asked[] = $folder;

            return 1000.0;
        });
        $service = $this->createServiceWithSettings([], $this->backupDir, $this->liveDir . '/live.db', room: $room);

        $result = $service->createBackup('full');

        self::assertTrue($result->isFailure());
        $needed = (int) $this->db->querySingle('PRAGMA page_count') * (int) $this->db->querySingle('PRAGMA page_size');
        self::assertSame(
            'The backup was not made, because the disk that holds the database is too full for its copy: it needs '
            . (new \App\Core\Utils\ByteFormatter())->format($needed) . ' free on ' . self::diskNameOf($this->liveDir)
            . ', which has ' . (new \App\Core\Utils\ByteFormatter())->format(1000) . ' free. The copy is made in '
            . PathNormalizer::forDisplay($this->liveDir . '/.backup-working') . ' before it moves to the backup folder. Free up space on that disk and back up again.',
            ReaderMessage::of($result),
        );
        self::assertSame([$this->liveDir], $asked);
        self::assertSame(0, (int) $this->db->querySingle('SELECT COUNT(*) FROM system_backups'));
        self::assertSame([], glob($this->liveDir . '/.backup-working/*') ?: []);
        self::assertSame([], glob($this->backupDir . '/*') ?: []);
    }

    /** A disk with room for the copy, or one whose free space the system does not answer, backs up. */
    public function testABackupRunsWhenTheDiskHasRoomOrDoesNotSay(): void
    {
        $needed = (int) $this->db->querySingle('PRAGMA page_count') * (int) $this->db->querySingle('PRAGMA page_size');
        foreach ([(float) $needed, false] as $n => $free) {
            $room = new BackupRoom(static fn(string $folder): float|false => $free);
            $result = $this->createServiceWithSettings([], $this->backupDir, $this->liveDir . '/live.db', room: $room)->createBackup('room' . $n);
            self::assertTrue($result->isSuccess(), $result->getMessage());
        }
    }

    /** How {@see BackupRoom} names the disk of a local test folder. */
    private static function diskNameOf(string $folder): string
    {
        if (preg_match('#^([A-Za-z]:)#', $folder, $drive) === 1) {
            return 'the drive ' . strtoupper($drive[1]);
        }

        return 'the disk mounted at ' . (new \App\Core\Files\MountTable())->mountPointFor($folder);
    }

    /**
     * Compression renames the file after the row is inserted, so the row has to be
     * re-pointed at the archive. `listBackups()` drops any row whose recorded path is not
     * a file. Leave `backup_path` on the `.db` and every compressed backup disappears
     * from the history table (and from restore) while sitting intact on disk.
     */
    public function testACompressedBackupIsStillListedAndStillRestorable(): void
    {
        $service = $this->createServiceWithSettings(['backups.compress' => '1'], $this->backupDir);
        $created = $service->createBackup('listed');
        self::assertTrue($created->isSuccess(), $created->getMessage());

        $recordedPath = Cast::toString($this->db->querySingle('SELECT backup_path FROM system_backups ORDER BY id DESC LIMIT 1'));
        self::assertStringEndsWith('.db.gz', $recordedPath);
        self::assertFileExists($recordedPath);

        $listed = $service->listBackups(50);
        self::assertTrue($listed->isSuccess());
        self::assertCount(1, $listed->getValue());
    }

    public function testRestoreDecompressesACompressedBackupAndLeavesNoScratchFile(): void
    {
        mkdir($this->backupDir, 0777, true);
        $archivePath = $this->writeCompressedBackupFile('compressed_source.db', null);
        $this->insertBackup('compressed_source', $archivePath);
        $backupId = (int) $this->db->lastInsertRowID();

        $livePath = $this->liveDir . '/live.db';
        file_put_contents($livePath, 'stale live db bytes');
        $iniPath = $this->liveDir . '/config.ini';
        file_put_contents($iniPath, "key = value\n");
        putenv('CONFIG_INI_PATH=' . $iniPath);

        try {
            $result = $this->createServiceWithSettings([], $this->backupDir, $livePath)->restoreBackup($backupId);

            self::assertTrue($result->isSuccess(), $result->getMessage());
            // The live path holds the DECOMPRESSED database, not the gzip bytes.
            self::assertStringStartsWith('SQLite format 3', (string) file_get_contents($livePath));
            // The archive itself survives a restore. It is still a backup afterwards.
            self::assertFileExists($archivePath);
            $this->assertNoScratchFilesLeftBehind();
        } finally {
            putenv('CONFIG_INI_PATH');
        }
    }

    /** The schema gate reads through the archive. Compression does not smuggle a backup past it. */
    public function testRestoreRefusesACompressedBackupWrittenByNewerSchema(): void
    {
        mkdir($this->backupDir, 0777, true);
        $archivePath = $this->writeCompressedBackupFile('future_compressed.db', 9999);
        $this->insertBackup('future_compressed', $archivePath);
        $backupId = (int) $this->db->lastInsertRowID();

        $livePath = $this->liveDir . '/live.db';
        file_put_contents($livePath, 'stale live db bytes');

        $result = $this->createServiceWithSettings([], $this->backupDir, $livePath)->restoreBackup($backupId);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('newer version', $result->getMessage());
        self::assertSame('stale live db bytes', (string) file_get_contents($livePath), 'the live database was overwritten by a rejected restore');
        // The rejected path releases its scratch copy too. It is as large as the database.
        $this->assertNoScratchFilesLeftBehind();
    }

    /**
     * A truncated archive must fail before the live database is touched. zlib reports no
     * error on a cut-off stream, so without the trailer verification in GzipFile this
     * restore would write half a database over the real one and report success.
     */
    public function testRestoreOfACorruptArchiveFailsWithoutTouchingTheLiveDatabase(): void
    {
        mkdir($this->backupDir, 0777, true);
        $archivePath = $this->writeCompressedBackupFile('corrupt.db', null);
        $whole = (string) file_get_contents($archivePath);
        file_put_contents($archivePath, substr($whole, 0, intdiv(strlen($whole), 2)));

        $this->insertBackup('corrupt', $archivePath);
        $backupId = (int) $this->db->lastInsertRowID();

        $livePath = $this->liveDir . '/live.db';
        file_put_contents($livePath, 'stale live db bytes');

        $result = $this->createServiceWithSettings([], $this->backupDir, $livePath)->restoreBackup($backupId);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('could not be unpacked', $result->getMessage());
        self::assertSame('stale live db bytes', (string) file_get_contents($livePath));
        $this->assertNoScratchFilesLeftBehind();
    }

    /** An archive of a few hundred kilobytes that holds 300 MB fills no disk, and the refusal says why. */
    public function testRestoreOfAnArchiveThatInflatesFurtherThanABackupDoesIsRefusedWithItsReason(): void
    {
        mkdir($this->backupDir, 0777, true);
        $archivePath = $this->backupDir . '/inflates.db.gz';
        $archive = gzopen($archivePath, 'wb9');
        self::assertNotFalse($archive);
        $zeros = str_repeat("\0", 1_048_576);
        for ($i = 0; $i < 300; $i++) {
            gzwrite($archive, $zeros);
        }
        gzclose($archive);
        $this->insertBackup('inflates', $archivePath);
        $backupId = (int) $this->db->lastInsertRowID();
        $livePath = $this->liveDir . '/live.db';
        file_put_contents($livePath, 'stale live db bytes');

        $result = $this->createServiceWithSettings([], $this->backupDir, $livePath)->restoreBackup($backupId);

        self::assertTrue($result->isFailure());
        self::assertSame(
            'inflates.db.gz was not restored, because it expands to more than 256.00 MB. A backup made by Tabularr expands to about five times its size. Nothing was changed.',
            $result->getMessage(),
        );
        self::assertSame('stale live db bytes', (string) file_get_contents($livePath));
        self::assertFileExists($archivePath);
        $this->assertNoScratchFilesLeftBehind();
    }

    /** A large archive may inflate to thirty times its size, six times as far as any backup does. */
    public function testALargeArchiveIsHeldToItsOwnSize(): void
    {
        mkdir($this->backupDir, 0777, true);
        $staging = new BackupStaging(self::createStub(LoggerInterface::class), minInflateLimitBytes: 1);
        $near = $this->backupDir . '/near.db.gz';
        $past = $this->backupDir . '/past.db.gz';
        $noise = random_bytes(100_000);
        file_put_contents($near, (string) gzencode($noise . str_repeat("\0", 2_400_000), 9));
        file_put_contents($past, (string) gzencode($noise . str_repeat("\0", 3_200_000), 9));

        self::assertTrue($staging->materialiseSource($near, $this->liveDir . '/near.staged')->isSuccess());
        self::assertTrue($staging->materialiseSource($past, $this->liveDir . '/past.staged')->isFailure());
        self::assertFileDoesNotExist($this->liveDir . '/past.staged');
    }

    /**
     * A killed backup or restore cannot clean up after itself, and its working file is as
     * large as the whole database (5.9 GB on the reference library). Nothing else sweeps the
     * backup directory. Retention only unlinks files a `system_backups` row points at,
     * and an abandoned scratch copy has no row. So it would sit there forever.
     */
    public function testCreatingABackupSweepsWorkingFilesAbandonedByAKilledRun(): void
    {
        mkdir($this->backupDir, 0777, true);
        $abandoned = $this->backupDir . '/old_backup.db.gz.restore-deadbeef.tmp';
        file_put_contents($abandoned, 'half an expanded database');
        touch($abandoned, time() - SettingsRegistry::BACKUP_SCRATCH_TTL_SECONDS - 60);

        self::assertTrue($this->createService($this->backupDir)->createBackup('sweeper')->isSuccess());

        self::assertFileDoesNotExist($abandoned);
    }

    /**
     * The age cutoff is the whole safety argument for the sweep: the pre-restore
     * auto-backup runs *while* the restore's scratch copy is in the directory, and it
     * reaches this same sweep. Collecting a fresh working file would delete the restore's
     * source out from under it.
     */
    public function testTheSweepLeavesAWorkingFileThatIsStillInUse(): void
    {
        mkdir($this->backupDir, 0777, true);
        $inFlight = $this->backupDir . '/in_flight.db.gz.restore-abc123.tmp';
        file_put_contents($inFlight, 'a restore currently reading this');

        self::assertTrue($this->createService($this->backupDir)->createBackup('sweeper')->isSuccess());

        self::assertFileExists($inFlight);
    }

    /**
     * A restore holds the staging lock from the moment it names its copy beside the database until
     * the copy is gone or in place, and a backup that runs meanwhile, such as the scheduled one or
     * the restore's own safety backup, keeps the copy whatever its age. A copy no restore holds is
     * one a stopped restore left, and the backup deletes it.
     */
    public function testABackupKeepsTheStagingCopyOfARestoreThatIsStillRunning(): void
    {
        mkdir($this->backupDir, 0777, true);
        $livePath = $this->liveDir . '/live.db';
        file_put_contents($livePath, 'outgoing database');
        $held = SqliteFileSwap::stagingPath($livePath);
        file_put_contents($held, 'the copy a running restore reads');
        touch($held, time() - SettingsRegistry::BACKUP_SCRATCH_TTL_SECONDS - 60);

        try {
            self::assertTrue($this->createService($this->backupDir, $livePath)->createBackup('beside a restore')->isSuccess());
            self::assertFileExists($held, 'A backup deleted the copy a running restore still needs.');
        } finally {
            SqliteFileSwap::releaseStaging($held);
        }

        self::assertTrue($this->createService($this->backupDir, $livePath)->createBackup('after the restore stopped')->isSuccess());
        self::assertFileDoesNotExist($held, 'The copy no restore holds is one a stopped restore left.');
    }

    /**
     * Compression writes to a working name and renames into place, so a process killed
     * mid-deflate strands a sweepable `.tmp` rather than a half-written `.db.gz` that is
     * indistinguishable from a complete archive.
     */
    public function testCompressionLeavesNoWorkingFileBehindOnSuccess(): void
    {
        $service = $this->createServiceWithSettings(['backups.compress' => '1'], $this->backupDir);

        self::assertTrue($service->createBackup('clean')->isSuccess());

        $this->assertNoScratchFilesLeftBehind();
        self::assertCount(1, glob($this->backupDir . '/*.db.gz') ?: []);
    }

    private function assertNoScratchFilesLeftBehind(): void
    {
        self::assertSame(
            [],
            glob($this->backupDir . '/*.tmp') ?: [],
            'a restore scratch file was left in the backup folder',
        );
    }

    /**
     * A real SQLite file, gzipped the way createBackup() writes one. Returns the archive
     * path; the plain file is removed, so the fixture is exactly what is on disk after a
     * compressed backup.
     */
    private function writeCompressedBackupFile(string $fileName, ?int $userVersion): string
    {
        $plainPath = $this->backupDir . '/' . $fileName;
        $file = new SqliteConnection($plainPath);
        if ($userVersion !== null) {
            $file->exec('PRAGMA user_version = ' . $userVersion);
        }
        self::makeItLookLikeOurDatabase($file);
        $file->close();

        $archivePath = $plainPath . '.gz';
        self::assertTrue(
            \App\Core\Utils\GzipFile::compress($plainPath, $archivePath, \App\Config\SettingsRegistry::ARCHIVE_COMPRESSION_LEVEL),
            'failed to build the compressed backup fixture',
        );
        @unlink($plainPath);

        return $archivePath;
    }

    /** A real (if tiny) SQLite file at PRAGMA user_version 0, so the schema gate passes. */
    // ---------------------------------------------------------------------
    // A restore replaces the live database file. Safely, and then says so
    // ---------------------------------------------------------------------

    /**
     * The 2026-08-12 regression, at the service level.
     *
     * A restore used to `copy()` the backup onto the live path and leave the outgoing
     * database's `-wal`/`-shm` beside it. The copy landed. A 5.87 GB backup, correctly.
     * and the next connection to open the database checkpointed that stale WAL over it,
     * truncating it back to the 1 MB the empty database had been. The whole restore, gone,
     * under a log line that said "Restore completed".
     *
     * Nothing here needs SQLite to reproduce it: the sidecars surviving the restore IS the
     * bug. {@see \Tests\Unit\Core\Database\SqliteFileSwapTest} carries the end-to-end proof.
     */
    public function testRestoreRemovesTheOutgoingDatabasesWalAndShmSidecars(): void
    {
        mkdir($this->backupDir, 0777, true);
        $backupFile = $this->writeBackupFile('with_sidecars.db');
        $this->insertBackup('with_sidecars', $backupFile);
        $backupId = (int) $this->db->lastInsertRowID();

        $livePath = $this->liveDir . '/live.db';
        file_put_contents($livePath, 'outgoing database');
        file_put_contents($livePath . '-wal', 'the stale WAL that used to eat the restore');
        file_put_contents($livePath . '-shm', 'its shared-memory index');

        $iniPath = $this->liveDir . '/config.ini';
        file_put_contents($iniPath, "key = value\n");
        putenv('CONFIG_INI_PATH=' . $iniPath);

        try {
            $result = $this->createService($this->backupDir, $livePath)->restoreBackup($backupId);

            self::assertTrue($result->isSuccess(), $result->getMessage());
            self::assertStringStartsWith('SQLite format 3', (string) file_get_contents($livePath));
            self::assertFileDoesNotExist($livePath . '-wal');
            self::assertFileDoesNotExist($livePath . '-shm');
            // And the staging copy is not left behind. It is the size of the database.
            self::assertSame([], glob(SqliteFileSwap::stagingGlob($livePath)) ?: []);
        } finally {
            putenv('CONFIG_INI_PATH');
        }
    }

    /**
     * The other half of the 2026-08-12 failure.
     *
     * Closing the shared connection bricked the worker: MainDatabase is a singleton on
     * a process that never dies, every repository captured its SQLite3 handle at
     * construction, and so every request after the restore answered "The SQLite3 object
     * has not been correctly initialized or is already closed" until the process was
     * restarted. It also achieved nothing. The other worker threads and the scheduler
     * held their own connections open, so this was never the last one and the WAL was
     * never checkpointed away. A rename does not need the file closed.
     */
    /**
     * The swap must never *need* the live connection closed, and no close may be left
     * unpaired.
     *
     * The original bug was a `close()` before the swap: in worker mode every repository has
     * captured this exact SQLite3 instance, so a connection left closed answered every
     * later request with "already closed" for the life of the process. And it bought
     * nothing, because the scheduler and the workers held their own handles open anyway.
     *
     * What this asserts is therefore the invariant, not the absence of the call. A restore
     * closes exactly once, AFTER the swap and immediately paired with a reopen, to put this
     * process on the restored file before the realign runs (see
     * {@see testARestoreRealignsTheLedgerBeforeAnyOtherProcessCanSeeIt}). A close before the
     * swap, or a close left dangling at the end, is the bug back.
     */
    public function testRestoreNeverLeavesTheLiveConnectionClosedAndNeverClosesItBeforeTheSwap(): void
    {
        mkdir($this->backupDir, 0777, true);
        $backupFile = $this->writeBackupFile('no_close.db');
        $this->insertBackup('no_close', $backupFile);
        $backupId = (int) $this->db->lastInsertRowID();

        $livePath = $this->liveDir . '/live.db';
        file_put_contents($livePath, 'outgoing database');
        $iniPath = $this->liveDir . '/config.ini';
        file_put_contents($iniPath, "key = value\n");
        putenv('CONFIG_INI_PATH=' . $iniPath);

        /** @var list<string> $calls */
        $calls = [];
        $liveBytesAtFirstClose = null;

        $libraryDb = self::createStub(MainDatabase::class);
        $libraryDb->method('getDb')->willReturn($this->db);
        $libraryDb->method('getDatabasePath')->willReturn($livePath);
        $libraryDb->method('close')->willReturnCallback(
            function () use (&$calls, &$liveBytesAtFirstClose, $livePath): void {
                $liveBytesAtFirstClose ??= substr((string) file_get_contents($livePath), 0, 15);
                $calls[] = 'close';
            },
        );
        $libraryDb->method('reopen')->willReturnCallback(static function () use (&$calls): bool {
            $calls[] = 'reopen';

            return true;
        });

        try {
            $result = $this->makeService($libraryDb, [], $this->backupDir)->restoreBackup($backupId);

            self::assertTrue($result->isSuccess(), $result->getMessage());
            self::assertSame(
                'SQLite format 3',
                $liveBytesAtFirstClose,
                'The connection was closed BEFORE the swap — that is the bug that bricked the worker.',
            );
            self::assertNotSame([], $calls);
            self::assertSame(
                'reopen',
                $calls === [] ? '' : $calls[count($calls) - 1],
                'A restore may not return with the shared connection closed.',
            );
            foreach ($calls as $index => $call) {
                if ($call === 'close') {
                    self::assertSame(
                        'reopen',
                        $calls[$index + 1] ?? null,
                        'Every close must be immediately followed by a reopen.',
                    );
                }
            }
        } finally {
            putenv('CONFIG_INI_PATH');
        }
    }

    /**
     * The swap changes a directory entry; it does not tell anybody. Bumping the epoch is
     * how the other worker thread, the scheduler, the watcher and a task worker mid-drain
     * each find out. None of them can be reached any other way, and without it they go
     * on reading the file the restore replaced for as long as they live.
     */
    public function testRestoreBumpsTheDatabaseEpochSoOtherProcessesReopen(): void
    {
        mkdir($this->backupDir, 0777, true);
        $backupFile = $this->writeBackupFile('epoch.db');
        $this->insertBackup('epoch', $backupFile);
        $backupId = (int) $this->db->lastInsertRowID();

        $livePath = $this->liveDir . '/live.db';
        file_put_contents($livePath, 'outgoing database');
        $iniPath = $this->liveDir . '/config.ini';
        file_put_contents($iniPath, "key = value\n");
        putenv('CONFIG_INI_PATH=' . $iniPath);

        $epoch = new DatabaseEpoch($this->liveDir . '/database-epoch');
        $before = $epoch->current();

        try {
            $result = $this->createService($this->backupDir, $livePath)->restoreBackup($backupId);

            self::assertTrue($result->isSuccess(), $result->getMessage());
            self::assertNotSame($before, $epoch->current(), 'the epoch must change');
            self::assertNotSame('', $epoch->current());
        } finally {
            putenv('CONFIG_INI_PATH');
        }
    }

    /** The file is in place, so the other processes are told of it and the user is told to restart. */
    public function testARestoreWhoseDatabaseCannotBeOpenedAgainFailsAndStillTellsTheOthers(): void
    {
        mkdir($this->backupDir, 0777, true);
        $backupFile = $this->writeBackupFile('unopened.db');
        $this->insertBackup('unopened', $backupFile);
        $backupId = (int) $this->db->lastInsertRowID();
        $livePath = $this->liveDir . '/live.db';
        file_put_contents($livePath, 'outgoing database');
        $iniPath = $this->liveDir . '/config.ini';
        file_put_contents($iniPath, "key = value
");
        putenv('CONFIG_INI_PATH=' . $iniPath);
        $epoch = new DatabaseEpoch($this->liveDir . '/database-epoch');
        $epochBefore = $epoch->current();

        $libraryDb = self::createStub(MainDatabase::class);
        $libraryDb->method('getDb')->willReturn($this->db);
        $libraryDb->method('getDatabasePath')->willReturn($livePath);
        $libraryDb->method('reopen')->willReturn(false);

        try {
            $result = $this->makeService($libraryDb, [], $this->backupDir)->restoreBackup($backupId);
        } finally {
            putenv('CONFIG_INI_PATH');
        }

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('could not open it. Restart Tabularr', $result->getMessage());
        self::assertNotSame($epochBefore, $epoch->current());
    }

    /**
     * This process must not be the last to know. The response this restore renders. And
     * the backup list it refreshes. Has to come from the restored database, not from the
     * inode it replaced, so the reopen happens synchronously before returning.
     */
    public function testRestoreReopensThisProcessesConnectionBeforeReturning(): void
    {
        mkdir($this->backupDir, 0777, true);
        $backupFile = $this->writeBackupFile('reopen.db');
        $this->insertBackup('reopen', $backupFile);
        $backupId = (int) $this->db->lastInsertRowID();

        $livePath = $this->liveDir . '/live.db';
        file_put_contents($livePath, 'outgoing database');
        $iniPath = $this->liveDir . '/config.ini';
        file_put_contents($iniPath, "key = value\n");
        putenv('CONFIG_INI_PATH=' . $iniPath);

        $libraryDb = $this->createMock(MainDatabase::class);
        $libraryDb->method('getDb')->willReturn($this->db);
        $libraryDb->method('getDatabasePath')->willReturn($livePath);
        $libraryDb->expects(self::once())->method('reopenIfReplaced');
        // The close/reopen pair that precedes it is the subject of
        // testRestoreNeverLeavesTheLiveConnectionClosedAndNeverClosesItBeforeTheSwap.
        $libraryDb->expects(self::once())->method('reopen')->willReturn(true);

        try {
            self::assertTrue(
                $this->makeService($libraryDb, [], $this->backupDir)->restoreBackup($backupId)->isSuccess(),
            );
        } finally {
            putenv('CONFIG_INI_PATH');
        }
    }

    /**
     * A backup taken by an older build carries an older `user_version`, and SchemaMigrator
     * only ever ran at boot. Which no longer happens, because the restore does not
     * restart the app. Handing off is what closes MigrationGate across the app and puts a
     * detached runner on the upgrade, instead of serving a schema the code does not match.
     */
    public function testRestoreHandsOffAnOlderSchemaToTheMigrationRunner(): void
    {
        mkdir($this->backupDir, 0777, true);
        $backupFile = $this->writeBackupFile('older_schema.db');
        $this->insertBackup('older_schema', $backupFile);
        $backupId = (int) $this->db->lastInsertRowID();

        $livePath = $this->liveDir . '/live.db';
        file_put_contents($livePath, 'outgoing database');
        $iniPath = $this->liveDir . '/config.ini';
        file_put_contents($iniPath, "key = value\n");
        putenv('CONFIG_INI_PATH=' . $iniPath);

        $this->pendingMigration = $this->createMock(PendingSchemaMigration::class);
        $this->pendingMigration->method('isPending')->willReturn(true);
        $this->pendingMigration->expects(self::once())->method('handOff');

        try {
            $result = $this->createService($this->backupDir, $livePath)->restoreBackup($backupId);

            self::assertTrue($result->isSuccess(), $result->getMessage());
            self::assertTrue($result->getValue()['migrating'] ?? false);
        } finally {
            putenv('CONFIG_INI_PATH');
        }
    }

    /**
     * The settings of a backup from an older version wait for the start that updates its database.
     *
     * Saving the backup's connections and libraries writes tables in today's shape, and the
     * restored tables keep the older shape until the migration has run, so a save in the
     * request that restored them fails on the first column the older version did not have.
     * The swap's record stays instead, and the next start lands the settings beside the
     * database, where the steps that follow the migration apply them.
     */
    public function testRestoreOfAnOlderSchemaLeavesItsSettingsToTheStartThatUpdatesIt(): void
    {
        mkdir($this->backupDir, 0777, true);
        $backupFile = $this->writeBackupFile('older_settings.db');
        $this->insertBackup('older_settings', $backupFile);
        $backupId = (int) $this->db->lastInsertRowID();
        $snapshot = '{"schema_version":4,"connections":{"sonarr":{"name":"Sonarr","type":"sonarr"}},"libraries":[]}';
        $file = new SqliteConnection($backupFile);
        $file->exec('CREATE TABLE system_backups (id INTEGER PRIMARY KEY, config_json TEXT)');
        $file->exec('INSERT INTO system_backups (id, config_json) VALUES (' . $backupId . ", '" . $snapshot . "')");
        $file->close();

        $livePath = $this->liveDir . '/live.db';
        file_put_contents($livePath, 'outgoing database');

        $this->pendingMigration = $this->createMock(PendingSchemaMigration::class);
        $this->pendingMigration->method('isPending')->willReturn(true);
        $this->pendingMigration->expects(self::once())->method('handOff');
        $this->configRestoreSection = $this->createMock(ConfigRestoreSection::class);
        $this->configRestoreSection->expects(self::never())->method('apply');
        $this->restoreReportService = $this->createMock(RestoreReportService::class);
        $this->restoreReportService->expects(self::never())->method('store');

        try {
            $result = $this->createService($this->backupDir, $livePath)->restoreBackup($backupId);

            self::assertTrue($result->isSuccess(), $result->getMessage());
            self::assertTrue($result->getValue()['migrating'] ?? false);
            self::assertFileExists(SqliteFileSwap::journalPath($livePath));

            // The next start, which is the process that runs the migration.
            SqliteFileSwap::applyPending($livePath);
            $live = new SqliteConnection($livePath);
            $waiting = json_decode(Cast::toString($live->querySingle("SELECT setting_value FROM app_settings WHERE setting_key = '" . RestoredSettings::KEY . "'")), true);
            $live->close();
            self::assertIsArray($waiting);
            self::assertSame($snapshot, $waiting['snapshot'] ?? null, 'The settings wait in the restored database for the start that updates it.');
            self::assertFileExists(SqliteFileSwap::applicableReportPath($livePath));
            self::assertFileDoesNotExist(SqliteFileSwap::journalPath($livePath));
        } finally {
            SqliteFileSwap::resetForTests();
        }
    }

    /** A backup at the current schema needs no migration, and must not announce one. */
    public function testRestoreDoesNotHandOffWhenTheSchemaIsAlreadyCurrent(): void
    {
        mkdir($this->backupDir, 0777, true);
        $backupFile = $this->writeBackupFile('current_schema.db');
        $this->insertBackup('current_schema', $backupFile);
        $backupId = (int) $this->db->lastInsertRowID();

        $livePath = $this->liveDir . '/live.db';
        file_put_contents($livePath, 'outgoing database');
        $iniPath = $this->liveDir . '/config.ini';
        file_put_contents($iniPath, "key = value\n");
        putenv('CONFIG_INI_PATH=' . $iniPath);

        // The setUp stub already answers "not pending"; this is the assertion that the
        // service asks before announcing, rather than announcing unconditionally.
        $this->pendingMigration->expects(self::never())->method('handOff');

        try {
            $result = $this->createService($this->backupDir, $livePath)->restoreBackup($backupId);

            self::assertTrue($result->isSuccess(), $result->getMessage());
            self::assertFalse($result->getValue()['migrating'] ?? true);
        } finally {
            putenv('CONFIG_INI_PATH');
        }
    }

    /**
     * A completed swap returns success even when the epoch cannot be recorded.
     * Other processes keep reading the replaced database until the app restarts.
     * The restore report carries the restart instruction across the page reload.
     * The restored file remains in place while that instruction waits for the user.
     */
    public function testALandedRestoreWithAnEpochFailureStillReportsSuccess(): void
    {
        mkdir($this->backupDir, 0777, true);
        $backupFile = $this->writeBackupFile('no_epoch.db');
        $this->insertBackup('no_epoch', $backupFile);
        $backupId = (int) $this->db->lastInsertRowID();

        $livePath = $this->liveDir . '/live.db';
        file_put_contents($livePath, 'outgoing database');
        $iniPath = $this->liveDir . '/config.ini';
        file_put_contents($iniPath, "key = value\n");
        putenv('CONFIG_INI_PATH=' . $iniPath);

        // A file blocks the epoch directory on every platform.
        $blocked = $this->liveDir . '/blocked';
        file_put_contents($blocked, 'not a folder');

        $libraryDb = self::createStub(MainDatabase::class);
        $libraryDb->method('reopen')->willReturn(true);
        $libraryDb->method('getDb')->willReturn($this->db);
        $libraryDb->method('getDatabasePath')->willReturn($livePath);

        $report = new RestoreReportService(
            $this->liveDir . '/restore-report.json',
            $libraryDb,
            new SqliteRunnerFactory(),
            self::createStub(ResultHandler::class),
            self::createStub(LoggerInterface::class),
        );
        $this->restoreReportService = $report;

        try {
            $result = $this->makeService(
                $libraryDb,
                [],
                $this->backupDir,
                new DatabaseEpoch($blocked . '/database-epoch'),
            )->restoreBackup($backupId);

            self::assertTrue($result->isSuccess(), 'DATABASE_RESTORE.md requires success after the swap.');
            $outcome = $report->pendingOutcome();
            self::assertNotNull($outcome);
            self::assertSame($backupId, $outcome->backupId);
            self::assertSame($result->getValue()['notes'], $outcome->notes);
            self::assertStringContainsString('restart tabularr to load it', strtolower(implode(' ', $outcome->notes)));
            self::assertStringStartsWith('SQLite format 3', (string) file_get_contents($livePath));
        } finally {
            putenv('CONFIG_INI_PATH');
        }
    }

    // ---------------------------------------------------------------------
    // A backup nobody here wrote
    // ---------------------------------------------------------------------

    /**
     * Users drop hand-made copies of `tabularr.db` into the backup directory. The
     * directory is what a backup is, so the app takes them. And a copy taken from a
     * running app can be internally inconsistent. Restoring one silently is worse than
     * refusing it: the damage lands in the live database and only surfaces later, as
     * wrong answers rather than errors.
     */
    public function testADamagedBackupIsRefusedAndChangesNothing(): void
    {
        mkdir($this->backupDir, 0777, true);
        $backupFile = $this->writeBackupFile('torn_copy.db');

        // A believable torn copy: the header and page 1 survive, the tail does not.
        $bytes = (string) file_get_contents($backupFile);
        file_put_contents($backupFile, substr($bytes, 0, (int) (strlen($bytes) / 2)) . str_repeat("\x00", 2048));

        $this->insertBackup('torn_copy', $backupFile);
        $backupId = (int) $this->db->lastInsertRowID();

        $livePath = $this->liveDir . '/live.db';
        file_put_contents($livePath, 'the live database');

        $result = $this->createService($this->backupDir, $livePath)->restoreBackup($backupId);

        self::assertTrue($result->isFailure());
        self::assertSame(
            'the live database',
            (string) file_get_contents($livePath),
            'A refused restore must leave the live database byte-for-byte untouched.',
        );
    }

    /**
     * A foreign SQLite file reports `user_version` 0, which is not newer than anything and
     * therefore sails straight through the schema gate. Restoring somebody else's database
     * over ours should be one line of refusal, not a boot into SchemaMigrator against
     * tables it has never seen.
     */
    public function testASqliteFileThatIsNotThisAppsDatabaseIsRefused(): void
    {
        mkdir($this->backupDir, 0777, true);
        $backupFile = $this->backupDir . '/somebody_elses.db';
        $foreign = new SqliteConnection($backupFile);
        $foreign->exec('CREATE TABLE Series (id INTEGER PRIMARY KEY, Title TEXT)');
        $foreign->close();

        $this->insertBackup('somebody_elses', $backupFile);
        $backupId = (int) $this->db->lastInsertRowID();

        $livePath = $this->liveDir . '/live.db';
        file_put_contents($livePath, 'the live database');

        $result = $this->createService($this->backupDir, $livePath)->restoreBackup($backupId);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('not', $result->getMessage());
        self::assertSame('the live database', (string) file_get_contents($livePath));
    }

    /**
     * The app runs in WAL mode, so a user who copies `tabularr.db` out while the
     * app is up copies a file whose most recent changes live in the `-wal` beside it.
     * Staging only the `.db` silently drops every one of them.
     *
     * The mirror image of the bug SqliteFileSwap exists for, and the difference is
     * ownership: that WAL belongs to these bytes, so applying it is recovery. The fixture
     * builds the shape by copying the sidecar aside while a connection holds it. A
     * connection cannot be kept open across the restore on Windows.
     */
    public function testAWalCopiedAlongsideTheBackupIsFoldedInRatherThanDropped(): void
    {
        mkdir($this->backupDir, 0777, true);
        $backupFile = $this->backupDir . '/hand_copy.db';

        $source = new SqliteConnection($backupFile);
        $source->exec('PRAGMA journal_mode=WAL');
        self::makeItLookLikeOurDatabase($source);
        // Checkpointed into the main file, so it is what survives a.db-only restore.
        $source->exec("INSERT INTO media_files (id, file_path) VALUES (1, '/checkpointed.mkv')");
        $source->exec('PRAGMA wal_checkpoint(TRUNCATE)');
        // …and this one is committed but still only in the WAL.
        $source->exec("INSERT INTO media_files (id, file_path) VALUES (2, '/only-in-the-wal.mkv')");

        // Capture the pair the way a user's copy would: while the writer still holds it.
        copy($backupFile, $backupFile . '.snap');
        copy($backupFile . '-wal', $backupFile . '.snap-wal');
        $source->close();

        rename($backupFile . '.snap', $backupFile);
        rename($backupFile . '.snap-wal', $backupFile . '-wal');

        $this->insertBackup('hand_copy', $backupFile);
        $backupId = (int) $this->db->lastInsertRowID();

        $livePath = $this->liveDir . '/live.db';
        file_put_contents($livePath, 'stale live db bytes');

        $result = $this->createService($this->backupDir, $livePath)->restoreBackup($backupId);
        self::assertTrue($result->isSuccess(), $result->getMessage());

        $restored = new SqliteConnection($livePath, SQLITE3_OPEN_READONLY);
        $paths = [];
        $rows = $restored->query('SELECT file_path FROM media_files ORDER BY id');
        self::assertNotFalse($rows);
        while ($row = $rows->fetchArray(SQLITE3_ASSOC)) {
            $paths[] = Cast::toString($row['file_path'] ?? '');
        }
        $rows->finalize();
        $restored->close();

        self::assertSame(
            ['/checkpointed.mkv', '/only-in-the-wal.mkv'],
            $paths,
            'The row that lived only in the sidecar WAL was dropped by the restore.',
        );
        self::assertFileDoesNotExist(
            $livePath . '-wal',
            'A WAL carried along beside the staged file would be renamed into the live database\'s neighborhood.',
        );
    }

    // ---------------------------------------------------------------------
    // The backup list describes the files, not the table's memory of them
    // ---------------------------------------------------------------------

    /**
     * Reported in production on 2026-08-12, right after a successful restore: the backup
     * that had just been restored showed 0 B and "creating" while sitting on disk at its
     * full size.
     *
     * It is a self-snapshot artifact. A backup inserts its row (`creating`, 0 B) and only
     * updates it to `created` once VACUUM INTO has finished. So the file VACUUM produces
     * contains its own row frozen mid-birth, forever. Restore that backup and the frozen
     * row becomes the live one. The row is what is wrong, so the row is what is corrected.
     */
    public function testABackupRowStuckAtCreatingIsHealedFromTheFileOnDisk(): void
    {
        mkdir($this->backupDir, 0777, true);
        $path = $this->writeBackupFile('backup_v0.1.0_20260101_101500.db');
        // Older than the scratch TTL. The writer is long gone.
        touch($path, time() - SettingsRegistry::BACKUP_SCRATCH_TTL_SECONDS - 60);

        $stmt = $this->db->prepare(
            "INSERT INTO system_backups (backup_name, backup_path, backup_size_bytes, status, created_at)
             VALUES ('frozen', :path, 0, 'creating', '2026-01-01 10:15:00')",
        );
        self::assertNotFalse($stmt);
        $stmt->bindValue(':path', $path, SQLITE3_TEXT);
        $stmt->execute();

        $result = $this->createService($this->backupDir)->listBackups(50);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $backups = $result->getValue();
        self::assertCount(1, $backups);
        self::assertSame('created', $backups[0]->status);
        self::assertSame((int) filesize($path), $backups[0]->backupSizeBytes);
        self::assertGreaterThan(0, $backups[0]->backupSizeBytes);
    }

    /**
     * The compressed face of the same self-snapshot, found while verifying the fix
     * above against a running app.
     *
     * VACUUM writes `<name>.db` and compression then renames it to `<name>.db.gz`, so the
     * row frozen inside the archive names a file that no longer exists. Restored, it is
     * hidden rather than shown wrongly. And the archive beside it, which no findable row
     * points at, is adopted as a *second* row. One dead row per restore, and the real
     * config snapshot is inside the dead one.
     */
    public function testARestoredRowNamingItsPreCompressionFileIsRepointedAtTheArchive(): void
    {
        mkdir($this->backupDir, 0777, true);
        $archive = $this->writeCompressedBackupFile('backup_v0.1.0_20260101_101500.db', null);
        // The row as the archive's own snapshot froze it: uncompressed path, mid-birth.
        $stmt = $this->db->prepare(
            "INSERT INTO system_backups (backup_name, backup_path, backup_size_bytes, status, created_at)
             VALUES ('frozen', :path, 0, 'creating', '2026-01-01 10:15:00')",
        );
        self::assertNotFalse($stmt);
        $stmt->bindValue(':path', substr($archive, 0, -strlen(\App\Core\Utils\GzipFile::SUFFIX)), SQLITE3_TEXT);
        $stmt->execute();

        $result = $this->createService($this->backupDir)->listBackups(50);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $backups = $result->getValue();
        self::assertCount(1, $backups, 'The archive must not also be adopted as a second row.');
        self::assertSame('frozen', $backups[0]->backupName, 'The row carrying the config snapshot is the one kept.');
        self::assertSame($archive, $backups[0]->backupPath);
        self::assertSame('created', $backups[0]->status);
        self::assertSame((int) filesize($archive), $backups[0]->backupSizeBytes);
    }

    /**
     * A backup whose file is genuinely gone. An unmounted share, a disconnected drive.
     * is hidden, never deleted. Its row is the only copy of that backup's config snapshot.
     */
    public function testARowWhoseFileIsSimplyGoneIsHiddenRatherThanDeleted(): void
    {
        mkdir($this->backupDir, 0777, true);
        $this->insertBackup('on-a-drive-that-is-not-here', $this->backupDir . '/vanished.db');

        $result = $this->createService($this->backupDir)->listBackups(50);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([], $result->getValue(), 'Hidden…');
        self::assertSame(
            1,
            (int) $this->db->querySingle('SELECT COUNT(*) FROM system_backups'),
            '…but still on the table, so it comes back when the drive does.',
        );
    }

    /**
     * A row whose backup still runs keeps `creating`, and Restore refuses it. The run holds
     * the backup lock from its row's insert to its last update, which is how a list in
     * another process tells a run in flight from one that stopped.
     */
    public function testABackupThatIsStillBeingWrittenIsNotHealed(): void
    {
        mkdir($this->backupDir, 0777, true);
        $path = $this->writeBackupFile('backup_v0.1.0_20260101_101500.db');
        touch($path, time() - SettingsRegistry::BACKUP_SCRATCH_TTL_SECONDS + 60);
        $id = $this->insertRowAt('in_flight', $path, 'creating');
        $service = $this->createService($this->backupDir);

        $backups = $this->runLock->whileRunning(static fn(): array => $service->listBackups(50)->getValue());
        $restore = $this->runLock->whileRunning(static fn(): Result => $service->restoreBackup($id));

        self::assertCount(1, $backups);
        self::assertSame('creating', $backups[0]->status);
        self::assertTrue($restore->isFailure(), 'A backup still being written is not restored.');
        self::assertStringContainsString('still being written', $restore->getMessage());
    }

    /**
     * Reported on 2026-12-05: while Back Up Database ran, Backup History showed the previous
     * backup on top, because the running backup's row names a file that reaches the backup
     * folder only when the copy is done, and the list hid every row whose file was not there.
     * The row of a backup that runs is listed at `creating`, and once no backup runs it is
     * settled as stopped, which Backup History lists for a day with no file.
     */
    public function testTheRowOfABackupThatRunsIsListedBeforeItsFileArrives(): void
    {
        mkdir($this->backupDir, 0777, true);
        $this->insertBackup('previous', $this->presentFile1);
        $this->insertRowAt('running', $this->backupDir . '/backup_v0.1.0_20261205_205221.db', 'creating');
        $service = $this->createService($this->backupDir);

        $whileItRuns = $this->runLock->whileRunning(static fn(): array => $service->listBackups(50)->getValue());
        $afterItStopped = $service->listBackups(50)->getValue();

        self::assertSame(['running', 'previous'], array_map(static fn(SystemBackup $backup): string => $backup->backupName, $whileItRuns));
        self::assertSame('creating', $whileItRuns[0]->status);
        self::assertFalse($whileItRuns[0]->isRestorable());
        self::assertSame(['running', 'previous'], array_map(static fn(SystemBackup $backup): string => $backup->backupName, $afterItStopped));
        self::assertSame('stopped', $afterItStopped[0]->status, 'A run that is gone leaves a stopped row with no file, which is listed for a day.');
        self::assertFalse($afterItStopped[0]->isRestorable());
    }

    /**
     * Reported on 2026-11-26: an upgrade of the package stopped a backup, the task showed
     * canceled, and Backup History kept the row at "creating" with Restore. A row at
     * `creating` whose run is gone is settled, and its half file says it stopped.
     */
    public function testARowAtCreatingWhoseRunIsGoneAndWhoseFileIsHalfWrittenSaysStopped(): void
    {
        mkdir($this->backupDir, 0777, true);
        $path = $this->writeHalfBackupFile('backup_v0.1.0_20260101_101500.db');
        $id = $this->insertRowAt('stopped-by-an-upgrade', $path, 'creating');

        $backups = $this->createService($this->backupDir)->listBackups(50)->getValue();

        self::assertCount(1, $backups);
        self::assertSame('stopped', $backups[0]->status);
        self::assertSame($id, $backups[0]->id);
    }

    /** A row whose run is gone and whose file is whole is settled at once, whatever the file's age. */
    public function testARowAtCreatingWhoseRunIsGoneAndWhoseFileIsWholeIsCreatedAtOnce(): void
    {
        mkdir($this->backupDir, 0777, true);
        $path = $this->writeBackupFile('backup_v0.1.0_20260101_101500.db');
        touch($path, time());
        $this->insertRowAt('finished-before-the-stop', $path, 'creating');

        $backups = $this->createService($this->backupDir)->listBackups(50)->getValue();

        self::assertCount(1, $backups);
        self::assertSame('created', $backups[0]->status);
        self::assertSame((int) filesize($path), $backups[0]->backupSizeBytes);
    }

    /**
     * A whole header is not enough: the file must pass the integrity check before its row
     * says created, because Restore takes only a checked backup.
     */
    public function testARowWhoseRunIsGoneAndWhoseWholeFileIsDamagedSaysStopped(): void
    {
        mkdir($this->backupDir, 0777, true);
        $path = $this->writeBackupFile('backup_v0.1.0_20260101_101500.db');
        $file = new SqliteConnection($path);
        $page = $file->querySingle("SELECT rootpage FROM sqlite_master WHERE name = 'media_files'");
        $pageSize = $file->querySingle('PRAGMA page_size');
        $file->close();
        self::assertIsInt($page);
        self::assertIsInt($pageSize);
        $bytes = (string) file_get_contents($path);
        $bytes[($page - 1) * $pageSize] = "\xff";
        file_put_contents($path, $bytes);
        self::assertTrue(StoppedBackups::hasCompleteHeader($path, strlen($bytes)), 'The header still says whole.');
        $this->insertRowAt('whole-but-damaged', $path, 'creating');

        $backups = $this->createService($this->backupDir)->listBackups(50)->getValue();

        self::assertCount(1, $backups);
        self::assertSame('stopped', $backups[0]->status);
    }

    /** A row whose run is gone and left no file says it stopped, and is listed for a day with why. */
    public function testARowAtCreatingWhoseRunLeftNoFileSaysStopped(): void
    {
        mkdir($this->backupDir, 0777, true);
        $this->insertRowAt('stopped-in-the-working-folder', $this->backupDir . '/never-placed.db', 'creating');

        $backups = $this->createService($this->backupDir)->listBackups(50)->getValue();

        self::assertCount(1, $backups);
        self::assertSame(BackupEnd::BY_TABULARR, BackupEnd::reason($backups[0]));
        self::assertSame('stopped', $this->db->querySingle("SELECT status FROM system_backups WHERE backup_name = 'stopped-in-the-working-folder'"));
    }

    /**
     * Restore refuses a row that is not a created backup, whatever the page showed. A page
     * drawn before the row was settled still posts its id.
     *
     * @return iterable<string, array{string, bool, string}>
     */
    public static function rowsRestoreRefuses(): iterable
    {
        yield 'stopped, half file' => ['stopped', false, 'stopped before it finished'];
        yield 'stopped, whole file' => ['stopped', true, 'stopped before it finished'];
        yield 'creating, run gone, half file' => ['creating', false, 'stopped before it finished'];
        yield 'a failed backup' => ['failed', true, 'This backup failed, so it has no file to restore.'];
        yield 'an unknown status' => ['broken', true, 'is not a finished backup'];
    }

    #[DataProvider('rowsRestoreRefuses')]
    public function testRestoreRefusesARowThatIsNotACreatedBackup(string $status, bool $whole, string $reason): void
    {
        mkdir($this->backupDir, 0777, true);
        $livePath = $this->liveDir . '/tabularr.db';
        file_put_contents($livePath, 'the live database');
        $path = $whole
            ? $this->writeBackupFile('backup_v0.1.0_20260101_101500.db')
            : $this->writeHalfBackupFile('backup_v0.1.0_20260101_101500.db');
        $id = $this->insertRowAt('not-a-backup', $path, $status);

        $result = $this->createService($this->backupDir, $livePath)->restoreBackup($id);

        self::assertTrue($result->isFailure(), 'Restore took a row at ' . $status . '.');
        self::assertStringContainsString($reason, $result->getMessage());
        self::assertSame('the live database', file_get_contents($livePath));
    }

    /** Restore Latest and the Status page take the newest backup Restore takes. */
    public function testTheLatestRestorableBackupPassesOverAStoppedOne(): void
    {
        mkdir($this->backupDir, 0777, true);
        $older = $this->writeBackupFile('backup_v0.1.0_20260101_090000.db');
        $this->insertRowAt('older-and-whole', $older, 'created', '2026-01-01 09:00:00');
        $newer = $this->writeHalfBackupFile('backup_v0.1.0_20260101_100000.db');
        $this->insertRowAt('newer-and-stopped', $newer, 'creating', '2026-01-01 10:00:00');

        $latest = $this->createService($this->backupDir)->latestRestorable();

        self::assertTrue($latest->isSuccess(), $latest->getMessage());
        self::assertNotNull($latest->getValue());
        self::assertSame('older-and-whole', $latest->getValue()->backupName);
    }

    public function testThereIsNoLatestRestorableBackupWhenNoneFinished(): void
    {
        mkdir($this->backupDir, 0777, true);
        $this->insertRowAt('stopped', $this->writeHalfBackupFile('backup_v0.1.0_20260101_100000.db'), 'stopped');

        $latest = $this->createService($this->backupDir)->latestRestorable();

        self::assertTrue($latest->isSuccess(), $latest->getMessage());
        self::assertNull($latest->getValue());
    }

    /** A stopped backup is not one of the backups retention keeps, so it pushes no whole one out. */
    public function testAStoppedBackupTakesNoPlaceInRetention(): void
    {
        mkdir($this->backupDir, 0777, true);
        $whole = $this->writeBackupFile('backup_v0.1.0_20260101_090000.db');
        $this->insertRowAt('whole', $whole, 'created', '2026-01-01 09:00:00');
        $half = $this->writeHalfBackupFile('backup_v0.1.0_20260101_100000.db');
        $this->insertRowAt('stopped', $half, 'stopped', '2026-01-01 10:00:00');

        $created = $this->createServiceWithRetention($this->backupDir, 2)->createBackup('new');

        self::assertTrue($created->isSuccess(), $created->getMessage());
        self::assertFileExists($whole, 'The older whole backup is one of the two kept.');
    }

    /** Retention never removes the row of a backup another process is still writing. */
    public function testRetentionLeavesTheRowOfABackupStillBeingWritten(): void
    {
        mkdir($this->backupDir, 0777, true);
        $this->insertRowAt('in-flight', $this->backupDir . '/backup_v0.1.0_20260101_090000.db', 'creating', '2026-01-01 09:00:00');
        $service = $this->createServiceWithRetention($this->backupDir, 1);

        $created = $this->runLock->whileRunning(static fn(): Result => $service->createBackup('new'));

        self::assertTrue($created->isSuccess(), $created->getMessage());
        self::assertSame(1, (int) $this->db->querySingle("SELECT COUNT(*) FROM system_backups WHERE backup_name = 'in-flight'"));
    }

    /**
     * A stopped backup's row names the file its copy would have become, and a later backup of
     * the same name takes no file another row names. Two rows on one file made retention delete
     * a backup it counted as kept when it pruned the stopped row, with Compress Backups off.
     */
    public function testABackupNamedLikeAStoppedOneKeepsItsFileThroughRetention(): void
    {
        $service = $this->createServiceWithSettings(['backups.compress' => '0', 'backups.retention_count' => '2'], $this->backupDir);
        $first = $service->createBackup('before-upgrade');
        self::assertTrue($first->isSuccess(), $first->getMessage());
        $stoppedPath = Cast::toString($first->getValue()['backup_path'] ?? '');
        // Stopped before its copy landed: its row names the file, and no file is there.
        unlink($stoppedPath);
        $this->db->exec("UPDATE system_backups SET status = 'stopped', backup_size_bytes = 0, created_at = '2026-01-01 09:00:00' WHERE id = " . Cast::toInt($first->getValue()['backup_id'] ?? 0));

        $again = $service->createBackup('before-upgrade');
        self::assertTrue($again->isSuccess(), $again->getMessage());
        $kept = Cast::toString($again->getValue()['backup_path'] ?? '');
        $later = $service->createBackup('later');
        self::assertTrue($later->isSuccess(), $later->getMessage());

        self::assertFileExists($kept, 'Retention kept two backups and deleted the file of one of them.');
        self::assertSame(1, (int) $this->db->querySingle('SELECT COUNT(*) FROM system_backups WHERE backup_path = ' . "'" . \SQLite3::escapeString($kept) . "'"));
    }

    /**
     * A stopped run whose row names a file another backup landed under is not that backup.
     * Two backups of one name in one second, one of them stopped, left a row the settle called
     * Created on the other's file.
     */
    public function testAStoppedRunWhoseRowNamesAnotherBackupsFileSaysStopped(): void
    {
        mkdir($this->backupDir, 0777, true);
        $path = $this->writeBackupFile('weekly_v0.1.0.db');
        $this->insertRowAt('weekly', $path, 'created', '2026-01-01 09:00:00');
        $stopped = $this->insertRowAt('weekly', $path, 'creating', '2026-01-01 09:00:00');

        $listed = $this->createService($this->backupDir)->listBackups(50);

        self::assertTrue($listed->isSuccess(), $listed->getMessage());
        self::assertSame('stopped', $this->db->querySingle('SELECT status FROM system_backups WHERE id = ' . $stopped));
        self::assertSame(0, $this->db->querySingle('SELECT backup_size_bytes FROM system_backups WHERE id = ' . $stopped));
    }

    /**
     * Retention deletes a file only when no row it keeps names it. Rows that share one came from
     * a restored database or a version before the names were kept apart.
     */
    public function testRetentionNeverDeletesAFileARowItKeepsNames(): void
    {
        mkdir($this->backupDir, 0777, true);
        $shared = $this->writeBackupFile('backup_v0.1.0_20260101_090000.db');
        $this->insertRowAt('kept', $shared, 'created', '2026-01-01 09:00:00');
        $this->insertRowAt('older-twin', $shared, 'stopped', '2026-01-01 08:00:00');

        $created = $this->createServiceWithRetention($this->backupDir, 2)->createBackup('new');

        self::assertTrue($created->isSuccess(), $created->getMessage());
        self::assertFileExists($shared, 'The file of a backup retention keeps was deleted with another row.');
        self::assertSame(0, (int) $this->db->querySingle("SELECT COUNT(*) FROM system_backups WHERE backup_name = 'older-twin'"));
    }

    /** A backup that finishes leaves its row created and the run lock free. */
    public function testAFinishedBackupLeavesTheRunLockFree(): void
    {
        $created = $this->createService($this->backupDir)->createBackup('done');

        self::assertTrue($created->isSuccess(), $created->getMessage());
        self::assertSame('created', $this->db->querySingle('SELECT status FROM system_backups WHERE id = ' . Cast::toInt($created->getValue()['backup_id'] ?? 0)));
        self::assertTrue($this->runLock->whenNoneRuns(static fn(): bool => true));
    }

    // ---------------------------------------------------------------------
    // Reconciliation walks every row
    // ---------------------------------------------------------------------

    /**
     * Reconciliation must SKIP an entry it cannot use, not stop on it.
     *
     * `healIndexedBackupRows()` walks every row and `continue`s past four kinds of entry it
     * has nothing to do with. A row with no id or path, a row whose file is genuinely gone,
     * a row already superseded by its own archive, and a row it has just repaired. Each of
     * those `continue`s is one keystroke from `break`, and a `break` would end the sweep at
     * the first such row: on a directory whose rows are ordered by id, one unusable early row
     * would leave every later one unhealed, permanently, with nothing logged. The listing
     * still succeeds, so the only symptom is a backup stuck at "creating" forever.
     *
     * This drives all four skips in one pass, each ahead of a row that must still be healed.
     */
    public function testReconciliationSkipsPastEveryUnusableRowAndStillHealsTheOnesBehindThem(): void
    {
        $suffix = \App\Core\Utils\GzipFile::SUFFIX;
        mkdir($this->backupDir, 0777, true);

        // 1. A row with no path at all. Dropped before the walk even starts.
        $this->insertBackup('no-path', '');
        // 2. A row whose file is simply gone, with no archive beside it.
        $this->insertBackup('vanished', $this->backupDir . '/vanished.db');
        // 3. A pre-compression path whose archive is ALREADY indexed under its own row:
        //    superseded, so the stale row is retired rather than repaired.
        $archive = $this->writeBackupFile('backup_v0.1.0_20260101_010000.db');
        $compressed = $archive . $suffix;
        rename($archive, $compressed);
        $this->insertBackup('superseded-stale', $archive);
        $this->insertBackup('superseded-archive', $compressed);
        // 4. A pre-compression path whose archive is NOT indexed: repaired onto the archive.
        $second = $this->writeBackupFile('backup_v0.1.0_20260101_020000.db');
        $secondArchive = $second . $suffix;
        rename($second, $secondArchive);
        $this->insertBackup('repointable', $second);
        // 5. Behind all of them, the row this test exists to prove still gets reached: a
        //    file that is present on disk and stuck at 'creating'.
        $stuck = $this->writeBackupFile('backup_v0.1.0_20260101_030000.db');
        touch($stuck, time() - 86_400);
        $statement = $this->db->prepare(
            "INSERT INTO system_backups (backup_name, backup_path, backup_size_bytes, status, created_at)
             VALUES ('stuck-at-creating', :path, 0, 'creating', '2026-01-01 03:00:00')",
        );
        self::assertNotFalse($statement);
        $statement->bindValue(':path', $stuck, SQLITE3_TEXT);
        $statement->execute();

        $result = $this->createService($this->backupDir)->listBackups(50);
        self::assertTrue($result->isSuccess(), $result->getMessage());

        $byName = [];
        foreach ($result->getValue() as $backup) {
            $byName[$backup->backupName] = $backup;
        }

        // The row behind all four skips was reached and healed.
        self::assertArrayHasKey('stuck-at-creating', $byName, 'the walk stopped before the last row');
        self::assertSame('created', $byName['stuck-at-creating']->status);
        self::assertGreaterThan(0, $byName['stuck-at-creating']->backupSizeBytes, 'the size was read off disk');

        // And the fourth entry was repointed at its archive rather than left broken.
        self::assertArrayHasKey('repointable', $byName);
        self::assertSame($secondArchive, $byName['repointable']->backupPath);

        // The unusable ones behaved as documented: hidden, not deleted; superseded, retired.
        self::assertArrayNotHasKey('vanished', $byName, 'a genuinely missing file is hidden');
        self::assertSame(
            1,
            (int) $this->db->querySingle("SELECT COUNT(*) FROM system_backups WHERE backup_name = 'vanished'"),
            'hidden is not deleted — the drive may come back',
        );
        self::assertArrayNotHasKey('superseded-stale', $byName, 'the stale pre-compression row is retired');
        self::assertArrayHasKey('superseded-archive', $byName, 'its archive keeps its own row');
    }

    /**
     * A row whose own path already ends in the archive suffix is never repaired by
     * appending a second suffix. The guard is a disjunction and each half is asserted on
     * its own: without the first, a missing `x.db.gz` would be "repaired" onto
     * `x.db.gz.gz`, a path that has never existed.
     */
    public function testAMissingArchiveIsNotRepairedOntoADoubleSuffix(): void
    {
        mkdir($this->backupDir, 0777, true);
        $missingArchive = $this->backupDir . '/gone.db' . \App\Core\Utils\GzipFile::SUFFIX;
        $this->insertBackup('archive-gone', $missingArchive);

        $result = $this->createService($this->backupDir)->listBackups(50);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([], $result->getValue(), 'a missing archive is hidden, not repointed');
        self::assertSame(
            $missingArchive,
            Cast::toString($this->db->querySingle("SELECT backup_path FROM system_backups WHERE backup_name = 'archive-gone'")),
            'the stored path must not gain a second suffix',
        );
    }

    /**
     * The scratch sweep's age guard is `mtime > cutoff to keep`, so a file whose mtime lands
     * exactly ON the cutoff is old enough to remove. `>=` there would leave one file behind
     * per second of clock resolution. Invisible until a directory fills with them.
     */
    public function testTheScratchSweepRemovesAFileWhoseAgeIsExactlyTheTtl(): void
    {
        mkdir($this->backupDir, 0777, true);
        $atTheBoundary = $this->backupDir . '/at_boundary.db.gz.restore-aaaa.tmp';
        file_put_contents($atTheBoundary, 'scratch');
        touch($atTheBoundary, time() - SettingsRegistry::BACKUP_SCRATCH_TTL_SECONDS);

        $justInside = $this->backupDir . '/just_inside.db.gz.restore-bbbb.tmp';
        file_put_contents($justInside, 'scratch');
        touch($justInside, time() - SettingsRegistry::BACKUP_SCRATCH_TTL_SECONDS + 60);

        $result = $this->createService($this->backupDir)->createBackup('sweep-boundary');
        self::assertTrue($result->isSuccess(), $result->getMessage());

        self::assertFileDoesNotExist($atTheBoundary, 'a file exactly at the TTL is abandoned');
        self::assertFileExists($justInside, 'a file inside the TTL may still be in use');
    }

    /**
     * A restore stopped while it staged leaves a copy the size of the database beside it. Only a
     * later restore swept it, which may never come, so the scheduled backup sweeps it too. No
     * restore holds the staging lock for such a copy, so the backup deletes it however new it is,
     * and {@see testABackupKeepsTheStagingCopyOfARestoreThatIsStillRunning} holds the other half.
     */
    public function testABackupRemovesTheCopyAStoppedRestoreLeftBesideTheDatabase(): void
    {
        mkdir($this->backupDir, 0777, true);
        $livePath = $this->liveDir . '/tabularr.db';
        file_put_contents($livePath, '');
        $old = $livePath . '.restore-aaaaaaaaaaaa.tmp';
        file_put_contents($old, 'a whole database');
        touch($old, time() - SettingsRegistry::BACKUP_SCRATCH_TTL_SECONDS - 60);
        $new = $livePath . '.restore-bbbbbbbbbbbb.tmp';
        file_put_contents($new, 'a copy a restore stopped a moment ago left');

        $result = $this->createServiceWithSettings([], $this->backupDir, $livePath)->createBackup('sweeps-restore-staging');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertFileDoesNotExist($old);
        self::assertFileDoesNotExist($new, 'A copy no restore holds is left by a stopped restore, whatever its age.');
    }

    // ---------------------------------------------------------------------
    // The settings half of a restore
    // ---------------------------------------------------------------------

    /**
     * The settings of a backup reach the section only after the database has been swapped.
     * Applying them earlier would write the `libraries` and `connections` tables into the file
     * that is about to be thrown away. {@see \Tests\Integration\Backup\ConfigRestoreSectionTest}
     * covers what applying them does.
     */
    public function testTheBackupsSettingsAreAppliedAfterTheDatabaseIsSwapped(): void
    {
        $livePath = $this->liveDir . '/live.db';
        $seenAtApplyTime = null;

        $this->configRestoreSection = $this->createMock(ConfigRestoreSection::class);
        $this->configRestoreSection->expects(self::once())
            ->method('apply')
            ->willReturnCallback(
                /** @param list<string> $notes */
                function (string $snapshot, array $before, array &$notes) use ($livePath, &$seenAtApplyTime): Result {
                    self::assertSame(self::CONFIG_JSON, $snapshot, 'the backup\'s own snapshot must be what is applied');
                    $seenAtApplyTime = substr((string) file_get_contents($livePath), 0, 15);
                    $notes[] = 'a note from the config restore';

                    return Result::successWithArray(
                        ['libraries' => 4, 'connections' => 2, 'global' => 3, 'keys' => 2],
                        'applied',
                    )->withCategory('test');
                },
            );

        $iniPath = $this->liveDir . '/config.json';
        file_put_contents($iniPath, self::CONFIG_JSON);
        $result = $this->restoreArchiveCarrying(self::CONFIG_JSON, $iniPath);
        $value = $this->restoreValue($result);

        self::assertSame(
            'SQLite format 3',
            $seenAtApplyTime,
            'The settings were applied while the live path still held the pre-restore database.',
        );
        self::assertSame(4, $value['libraries']);
        self::assertSame(2, $value['connections']);
        self::assertSame(['a note from the config restore'], $value['notes']);
    }

    // ---------------------------------------------------------------------
    // "The first thing it does after restoring is take a backup"
    // ---------------------------------------------------------------------

    /**
     * The reported bug. `schedules.next_due_at` rides along in the restored database, so
     * every row lands overdue and the scheduler's catch-up-once rule fires all of them
     * within one 30-second tick. Most visibly `database-backup`, whose output appears in
     * the very list the restore was started from.
     *
     * Asserted here is only that the restore asks for the realign, and that it asks AFTER
     * the swap: run before it, the new due times would be written into the database that is
     * about to be thrown away, which is the same bug with an extra step.
     * {@see \Tests\Unit\Scheduling\ScheduleRealignerTest} covers what realigning does.
     */
    public function testARestoreRealignsTheOverdueSchedulesItLandedInsteadOfLettingThemFire(): void
    {
        $livePath = $this->liveDir . '/live.db';
        $liveBytesAtRealignTime = null;

        $this->scheduleRealigner = $this->createMock(ScheduleRealigner::class);
        $this->scheduleRealigner->expects(self::once())
            ->method('realignOverdue')
            ->willReturnCallback(function () use ($livePath, &$liveBytesAtRealignTime): Result {
                $liveBytesAtRealignTime = substr((string) file_get_contents($livePath), 0, 15);

                return Result::successWithArray(['Back Up Database'], 'realign')->withCategory('test');
            });

        $iniPath = $this->liveDir . '/config.json';
        file_put_contents($iniPath, self::CONFIG_JSON);
        $result = $this->restoreArchiveCarrying(self::CONFIG_JSON, $iniPath);
        $this->restoreValue($result);

        self::assertSame(
            'SQLite format 3',
            $liveBytesAtRealignTime,
            'The realign must run on the RESTORED database — before the swap it would write '
            . 'the new due times into the file that is about to be discarded.',
        );
    }

    /**
     * The realign has to be finished before ANY other process can see the restored
     * ledger, and the epoch bump is what lets them see it.
     *
     * Realigning after the bump narrows the window but does not close it: the bump is the
     * signal every other holder reopens on, so a scheduler tick landing between the two
     * reads `schedules.next_due_at` in exactly the all-overdue state the realign exists to
     * repair, and fires the catch-up storm anyway. A full library scan and a full backup,
     * on a box that is one minute past a restore. The tick is at most 30 seconds away, so
     * this is a real race and not a theoretical one.
     *
     * The ordering that closes it is: swap to close/reopen THIS process only to realign to
     * bump. Asserted here by reading the epoch file at realign time: it must still hold
     * the pre-restore token, which is only true if nothing else has been told yet.
     */
    public function testARestoreRealignsTheLedgerBeforeAnyOtherProcessCanSeeIt(): void
    {
        mkdir($this->backupDir, 0777, true);
        $backupFile = $this->writeBackupFile('realign_before_bump.db');
        $this->insertBackup('realign_before_bump', $backupFile);
        $backupId = (int) $this->db->lastInsertRowID();

        $livePath = $this->liveDir . '/live.db';
        file_put_contents($livePath, 'outgoing database');
        $iniPath = $this->liveDir . '/config.ini';
        file_put_contents($iniPath, "key = value\n");
        putenv('CONFIG_INI_PATH=' . $iniPath);

        $epoch = new DatabaseEpoch($this->liveDir . '/database-epoch');
        $epochBefore = $epoch->current();
        $epochAtRealignTime = null;
        $liveBytesAtRealignTime = null;

        $this->scheduleRealigner = $this->createMock(ScheduleRealigner::class);
        $this->scheduleRealigner->expects(self::once())
            ->method('realignOverdue')
            ->willReturnCallback(
                function () use ($epoch, $livePath, &$epochAtRealignTime, &$liveBytesAtRealignTime): Result {
                    $epochAtRealignTime = $epoch->current();
                    $liveBytesAtRealignTime = substr((string) file_get_contents($livePath), 0, 15);

                    return Result::successWithArray(['Back Up Database'], 'realign')->withCategory('test');
                },
            );

        try {
            $result = $this->createService($this->backupDir, $livePath)->restoreBackup($backupId);

            self::assertTrue($result->isSuccess(), $result->getMessage());
            self::assertSame(
                'SQLite format 3',
                $liveBytesAtRealignTime,
                'The realign must run on the restored file, not the one about to be discarded.',
            );
            self::assertSame(
                $epochBefore,
                $epochAtRealignTime,
                'The epoch was bumped before the realign — every other holder can already see '
                . 'the overdue ledger, which is the storm this ordering exists to prevent.',
            );
            self::assertNotSame(
                $epochBefore,
                $epoch->current(),
                'The epoch must still be bumped by the end of the restore.',
            );
        } finally {
            putenv('CONFIG_INI_PATH');
        }
    }

    /**
     * The restore reads what each connection serves from the outgoing database, before the
     * swap, and closes the first-fill bracket after its settings are applied. The restored
     * tables already agree with the restored settings, so a snapshot taken after the swap
     * would never see a connection the restore turns on.
     */
    public function testARestoreTakesTheServingSnapshotBeforeTheSwapAndClosesItAfterTheSettings(): void
    {
        [$events, $liveBytesAtSwap, $serving] = $this->restoreRecordingTheServingBracket(self::CONFIG_JSON);

        self::assertSame(['SQLite format 3'], $liveBytesAtSwap, 'the swap lands between the snapshot and the settings');
        self::assertSame(['before', 'swapped', 'apply', 'after'], $events);
        self::assertEquals([RecordingConnectionServingSave::snapshot()], $serving->handedAfter);
    }

    /**
     * The restored tables are the connections now, whatever settings the backup carried, so a
     * restore of a backup with no settings it can apply still compares what each connection
     * served before it with what it serves after.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('snapshotsWithNoSettings')]
    public function testARestoreOfABackupWithNoSettingsStillComparesTheConnections(string $snapshot): void
    {
        [$events, $liveBytesAtSwap, $serving] = $this->restoreRecordingTheServingBracket($snapshot);

        self::assertSame(['SQLite format 3'], $liveBytesAtSwap);
        self::assertSame(['before', 'swapped', 'apply', 'after'], $events);
        self::assertEquals([RecordingConnectionServingSave::snapshot()], $serving->handedAfter);
    }

    /** @return array<string, array{string}> */
    public static function snapshotsWithNoSettings(): array
    {
        return [
            'no snapshot' => [''],
            'only white space' => [" \n"],
            'damaged' => ['{"libraries":['],
            'a newer version' => ['{"schema_version":99999,"libraries":[]}'],
        ];
    }

    /**
     * Restores a backup carrying `$snapshot` with the serving bracket, the settings and the
     * swap recorded in one event list.
     *
     * @return array{list<string>, list<string>, RecordingConnectionServingSave}
     */
    private function restoreRecordingTheServingBracket(string $snapshot): array
    {
        $livePath = $this->liveDir . '/live.db';
        $configPath = $this->liveDir . '/config.json';
        file_put_contents($configPath, self::CONFIG_JSON);

        $events = [];
        $liveBytesAtSwap = [];
        $serving = new RecordingConnectionServingSave($events);
        $this->connectionServing = $serving;
        $this->configRestoreSection = $this->createMock(ConfigRestoreSection::class);
        $this->configRestoreSection->expects(self::once())->method('apply')
            ->willReturnCallback(function () use (&$events): Result {
                $events[] = 'apply';

                return Result::successWithArray(['libraries' => 0, 'connections' => 0, 'global' => 0, 'keys' => 0], 'config restore')->withCategory('test');
            });
        $this->scheduleRealigner = $this->createMock(ScheduleRealigner::class);
        $this->scheduleRealigner->method('realignOverdue')
            ->willReturnCallback(function () use (&$events, &$liveBytesAtSwap, $livePath): Result {
                $events[] = 'swapped';
                $liveBytesAtSwap[] = substr((string) file_get_contents($livePath), 0, 15);

                return Result::successWithArray([], 'realign')->withCategory('test');
            });

        $this->restoreValue($this->restoreArchiveCarrying($snapshot, $configPath));

        return [$events, $liveBytesAtSwap, $serving];
    }

    /**
     * The report the reload shows. It has to be written by the restore, because the
     * response carrying these facts is discarded by `HX-Refresh` before anyone reads it.
     */
    public function testASuccessfulRestoreStoresAReportNamingTheBackupAndTheSafetySnapshot(): void
    {
        $this->scheduleRealigner = $this->createMock(ScheduleRealigner::class);
        $this->scheduleRealigner->method('realignOverdue')
            ->willReturn(Result::successWithArray(['Back Up Database'], 'realign')->withCategory('test'));

        $stored = null;
        $this->restoreReportService = $this->createMock(RestoreReportService::class);
        $this->restoreReportService->expects(self::once())->method('store')->willReturnCallback(
            static function (RestoreOutcome $outcome) use (&$stored): Result {
                $stored = $outcome;

                return Result::success('stored')->withCategory('test');
            },
        );

        $iniPath = $this->liveDir . '/config.json';
        file_put_contents($iniPath, self::CONFIG_JSON);
        $this->restoreValue($this->restoreArchiveCarrying(self::CONFIG_JSON, $iniPath, [
            'backups.auto_backup_before_restore' => '1',
        ]));

        self::assertInstanceOf(RestoreOutcome::class, $stored);
        self::assertSame('carries_config', $stored->backupName);
        self::assertFalse($stored->deferred);
        self::assertSame(['Back Up Database'], $stored->schedulesRealigned);
        // The pre-restore snapshot is the thing users see appear and cannot explain. Naming
        // it in the report is what turns it from a mystery backup into a rollback point.
        self::assertStringStartsWith('pre_restore_', $stored->safetyBackupName);
    }

    /** With the setting off there is no safety snapshot, and the report must not invent one. */
    public function testTheReportNamesNoSafetySnapshotWhenAutoBackupBeforeRestoreIsOff(): void
    {
        $stored = null;
        $this->restoreReportService = $this->createMock(RestoreReportService::class);
        $this->restoreReportService->method('store')->willReturnCallback(
            static function (RestoreOutcome $outcome) use (&$stored): Result {
                $stored = $outcome;

                return Result::success('stored')->withCategory('test');
            },
        );

        $iniPath = $this->liveDir . '/config.json';
        file_put_contents($iniPath, self::CONFIG_JSON);
        $this->restoreValue($this->restoreArchiveCarrying(self::CONFIG_JSON, $iniPath));

        self::assertInstanceOf(RestoreOutcome::class, $stored);
        self::assertSame('', $stored->safetyBackupName);
    }

    /** A name a folder holds is passed over, and the backup lands whole under the next one. */
    public function testANameAFolderHoldsIsPassedOver(): void
    {
        mkdir($this->backupDir, 0777, true);
        $blocked = $this->backupDir . '/blocked_' . AppVersion::display() . '.db';
        mkdir($blocked . '.gz');

        $result = $this->createServiceWithSettings(['backups.compress' => '1'], $this->backupDir)->createBackup('blocked')
            ->log(self::createStub(ResultHandler::class), 'test');

        $value = $result->isSuccess() && is_array($result->getValue()) ? $result->getValue() : [];
        $landed = $this->backupDir . '/blocked_' . AppVersion::display() . '_1.db.gz';
        self::assertSame([true, $landed, true, [], $landed], [
            $result->isSuccess(), $value['backup_path'] ?? null, $value['compressed'] ?? null,
            glob($this->backupDir . '/*.tmp'), $this->db->querySingle('SELECT backup_path FROM system_backups'),
        ]);
        self::assertDirectoryExists($blocked . '.gz');
    }

    /**
     * The copy is made beside the database and moved into the backup folder whole, because SQLite
     * cannot lock a file on a CIFS share. Nothing is left in the working folder.
     */
    public function testTheCopyIsMadeBesideTheDatabaseAndMovedIn(): void
    {
        $live = $this->liveDir . '/library.db';
        touch($live);
        $moves = [];
        $service = $this->createServiceWithSettings(['backups.compress' => '1'], $this->backupDir, $live, fileTransfer: \Tests\Support\FileTransferFactory::recordingMoves(
            static function (string $from, string $to) use (&$moves): void {
                $moves[] = [$from, $to];
            },
        ));

        $result = $service->createBackup('placed');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $value = $result->getValue();
        self::assertIsArray($value);
        self::assertCount(1, $moves);
        self::assertStringStartsWith(\App\Backup\BackupWorkingFolder::besideDatabase($live) . '/', $moves[0][0]);
        self::assertSame($value['backup_path'], $moves[0][1]);
        self::assertFileExists($moves[0][1]);
        self::assertSame([], glob(\App\Backup\BackupWorkingFolder::besideDatabase($live) . '/*') ?: [], 'the run folder is gone');
        self::assertDirectoryDoesNotExist(\App\Backup\BackupWorkingFolder::besideDatabase($live), 'the working folder goes with its last run');
    }

    /** A backup whose move into the backup folder fails leaves a failed row with its reason, no file, and no run folder. */
    public function testAFailedMoveLeavesNoBackup(): void
    {
        $live = $this->liveDir . '/library.db';
        touch($live);
        $service = $this->createServiceWithSettings(['backups.compress' => '0'], $this->backupDir, $live, fileTransfer: \Tests\Support\FileTransferFactory::readOnlyUnder($this->backupDir));

        $result = $service->createBackup('refused');

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('could not be moved into the backup folder', $result->getMessage());
        self::assertSame('failed', $this->db->querySingle('SELECT status FROM system_backups'));
        self::assertSame('Tabularr could not move the copy into the backup folder.', $this->db->querySingle("SELECT json_extract(metadata_json, '$.end_reason') FROM system_backups"));
        self::assertSame([], glob($this->backupDir . '/*.db*') ?: []);
        self::assertSame([], glob(\App\Backup\BackupWorkingFolder::besideDatabase($live) . '/*') ?: []);
    }

    /** A copy a start left beside the database moves into the backup folder at the next listing, and is listed. */
    public function testACopyAStartLeftIsMovedInAndListed(): void
    {
        $live = $this->liveDir . '/library.db';
        touch($live);
        $waiting = \App\Backup\BackupWorkingFolder::besideDatabase($live);
        mkdir($waiting, 0777, true);
        $copy = $waiting . '/pre_restore_' . AppVersion::display() . '_20261126_120000.db';
        $this->db->exec('VACUUM INTO ' . "'" . str_replace("'", "''", $copy) . "'");

        $listed = $this->createServiceWithSettings([], $this->backupDir, $live)->listBackups();

        self::assertTrue($listed->isSuccess());
        self::assertFileDoesNotExist($copy);
        self::assertFileExists($this->backupDir . '/' . basename($copy));
        self::assertContains($this->backupDir . '/' . basename($copy), array_map(static fn(\App\Backup\SystemBackup $backup): string => $backup->backupPath, $listed->getValue()));
        self::assertDirectoryDoesNotExist($waiting, 'the working folder goes once its last copy moved out');
    }

    /**
     * While another backup runs, the next backup removes a run folder a stop left once it is
     * an hour old, and a fresh one stays, because it may be the other run's.
     */
    /**
     * A backup that starts while another runs leaves every run folder, however old. One untouched
     * for an hour can be the source of a backup still copying to a slow share, and the settle
     * removes the stopped ones once no backup runs.
     */
    public function testABackupBesideAnotherLeavesEveryRunFolderHoweverOld(): void
    {
        $live = $this->liveDir . '/library.db';
        touch($live);
        $waiting = \App\Backup\BackupWorkingFolder::besideDatabase($live);
        mkdir($waiting . '/0123456789ab', 0777, true);
        file_put_contents($waiting . '/0123456789ab/copying-to-a-share.db', 'a copy still moving');
        $old = time() - \App\Config\SettingsRegistry::BACKUP_SCRATCH_TTL_SECONDS - 60;
        touch($waiting . '/0123456789ab/copying-to-a-share.db', $old);
        touch($waiting . '/0123456789ab', $old);

        $service = $this->createServiceWithSettings([], $this->backupDir, $live);

        self::assertTrue($this->runLock->whileRunning(static fn(): bool => $service->createBackup('beside-a-slow-one')->isSuccess()));

        self::assertFileExists($waiting . '/0123456789ab/copying-to-a-share.db');
    }

    /**
     * When no backup runs, every run folder is a stopped backup's, and the next list removes it
     * at once. Each holds a copy the size of the database, and on 2026-11-26 three stops in a
     * row filled a lab guest's disk before the hour was up.
     */
    public function testARunFolderAStopLeftGoesAsSoonAsNoBackupRuns(): void
    {
        $live = $this->liveDir . '/library.db';
        touch($live);
        $waiting = \App\Backup\BackupWorkingFolder::besideDatabase($live);
        mkdir($waiting . '/0123456789ab', 0777, true);
        file_put_contents($waiting . '/0123456789ab/stopped-a-minute-ago.db', 'a copy the size of the database');
        file_put_contents($waiting . '/waiting-for-the-backup-folder.db', 'a whole copy a start left');

        self::assertTrue($this->createServiceWithSettings([], $this->backupDir, $live)->listBackups(50)->isSuccess());

        self::assertDirectoryDoesNotExist($waiting . '/0123456789ab');
        self::assertDirectoryDoesNotExist($waiting, 'the working folder goes once nothing is left in it');
    }

    /** Refused compressed restores identify the archive problem and leave no staging files. */
    #[\PHPUnit\Framework\Attributes\DataProvider('compressedRefusals')]
    public function testCompressedRestoreRefusalMessages(string $problem): void
    {
        mkdir($this->backupDir, 0777, true);
        $version = $problem === 'old' ? SchemaMigrator::MIN_SUPPORTED_VERSION - 1 : 9999;
        $archive = $this->writeCompressedBackupFile('refused.db', $version);
        if ($problem === 'checksum') {
            $bytes = (string) file_get_contents($archive);
            file_put_contents($archive, substr($bytes, 0, -8) . pack('V', 0xDEADBEEF) . substr($bytes, -4));
        }
        $this->insertBackup('refused', $archive);
        $livePath = $this->liveDir . '/live.db';
        file_put_contents($livePath, 'original');
        $result = $this->createServiceWithSettings(['backups.auto_backup_before_restore' => '1'], $this->backupDir, $livePath)
            ->restoreBackup((int) $this->db->lastInsertRowID())->log(self::createStub(ResultHandler::class), 'test');
        $message = match ($problem) {
            'old' => 'The backup is at schema v80, and this version of Tabularr updates databases from schema v81 onward. Choose a backup taken at v81 or newer.',
            'new' => 'The backup was made by a newer version of Tabularr, at schema v9999, and this version reads schemas up to v' . SchemaMigrator::SCHEMA_VERSION . '. Update Tabularr before you restore it.',
            default => basename($archive) . ' was not restored, because it could not be unpacked. The file may be damaged or incomplete. Nothing was changed.',
        };
        self::assertSame([true, $message, 'original', true, [], 1], [
            $result->isFailure(), $result->getMessage(), file_get_contents($livePath), is_file($archive),
            glob(SqliteFileSwap::stagingGlob($livePath)), $this->db->querySingle('SELECT COUNT(*) FROM system_backups'),
        ]);
    }

    /** @return array<string, array{string}> */
    public static function compressedRefusals(): array
    {
        return ['old' => ['old'], 'new' => ['new'], 'checksum' => ['checksum']];
    }

    /** Equal backup timestamps keep the higher ID at the retention boundary. */
    public function testRetentionBreaksTimestampTiesWithTheNewestId(): void
    {
        mkdir($this->backupDir, 0777, true);
        $older = $this->writeBackupFile('older.db');
        $newer = $this->writeCompressedBackupFile('newer.db', null);
        $this->insertBackup('older', $older);
        $this->insertBackup('newer', $newer);
        $this->db->exec("UPDATE system_backups SET created_at = '2000-01-01 00:00:00'");
        $result = $this->createServiceWithRetention($this->backupDir, 2)->createBackup('latest')
            ->log(self::createStub(ResultHandler::class), 'test');
        $rows = $this->db->querySingle('SELECT COUNT(*) FROM system_backups');
        self::assertSame([true, false, true, 2], [$result->isSuccess(), is_file($older), is_file($newer), $rows]);
    }

    /**
     * The database is parked after everything that lands with it, so a boot that finds it finds
     * the whole restore. A park that is refused leaves nothing of it and keeps an older one.
     */
    public function testADeferredRestoreParksTheDatabaseLast(): void
    {
        $livePath = $this->liveDir . '/live.db';
        $defer = new \ReflectionMethod(BackupService::class, 'deferToNextBoot');
        $service = $this->createService($this->backupDir, $livePath);
        file_put_contents(SqliteFileSwap::pendingPath($livePath), 'an older parked database');
        file_put_contents(SqliteFileSwap::pendingReportPath($livePath), 'an older report');

        $refused = $defer->invoke($service, $this->liveDir . '/missing.db', $livePath, '{"report":1}');

        self::assertInstanceOf(Result::class, $refused);
        self::assertTrue($refused->isFailure());
        self::assertStringContainsString('An earlier restore still waits for the next start.', $refused->getMessage());
        self::assertSame(
            ['an older parked database', 'an older report'],
            [
                file_get_contents(SqliteFileSwap::pendingPath($livePath)),
                file_get_contents(SqliteFileSwap::pendingReportPath($livePath)),
            ],
        );
        $refused->log(self::createStub(ResultHandler::class), __METHOD__);

        file_put_contents($this->liveDir . '/incoming.db', 'restored database');
        $parked = $defer->invoke($service, $this->liveDir . '/incoming.db', $livePath, '{"report":1}');
        self::assertInstanceOf(Result::class, $parked);
        $parked->log(self::createStub(ResultHandler::class), __METHOD__);
        self::assertSame(['restored database', '{"report":1}'], [
            file_get_contents(SqliteFileSwap::pendingPath($livePath)),
            file_get_contents(SqliteFileSwap::pendingReportPath($livePath)),
        ]);
    }

    /** A restore that lands supersedes one still parked for the next start, which would land over it. */
    public function testARestoreInPlaceDropsARestoreStillParked(): void
    {
        $livePath = $this->liveDir . '/live.db';
        file_put_contents(SqliteFileSwap::pendingPath($livePath), 'an older parked database');
        file_put_contents(SqliteFileSwap::pendingReportPath($livePath), 'its report');

        $this->restoreRecordingTheServingBracket(self::CONFIG_JSON);

        self::assertSame([], glob($livePath . '.pending-restore*'));
    }

    /** A locked database defers both the database and its report until the next boot. */
    #[\PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily('Windows')]
    #[\PHPUnit\Framework\Attributes\DataProvider('supervisionStates')]
    public function testLockedDatabaseStagesTheInstallation(bool $supervised): void
    {
        mkdir($this->backupDir, 0777, true);
        $backupPath = $this->writeBackupFile('locked.db');
        $this->insertBackup('locked', $backupPath);
        $id = (int) $this->db->lastInsertRowID();
        $livePath = $this->liveDir . '/live.db';
        $holder = new SqliteConnection($livePath);
        $holder->exec('CREATE TABLE sentinel (value TEXT)');
        $holder->exec("INSERT INTO sentinel VALUES ('original')");
        $prior = getenv(\App\Core\Lifecycle\LifecycleSupervision::SUPERVISED_ENV);
        putenv(\App\Core\Lifecycle\LifecycleSupervision::SUPERVISED_ENV . ($supervised ? '=1' : ''));
        try {
            $logger = new \Tests\Support\Logging\SpyLogger();
            $result = $this->createService($this->backupDir, $livePath, logger: $logger)->restoreBackup($id)->log(self::createStub(ResultHandler::class), 'test');
            self::assertSame(\App\Core\Models\LogLevel::Info, $result->getLogLevel());
            $reportPath = SqliteFileSwap::pendingReportPath($livePath);
            $report = is_file($reportPath) ? \App\Core\Utils\Json::decodeArrayOrEmpty((string) file_get_contents($reportPath)) : [];
            $deferred = (new \ReflectionMethod(BackupService::class, 'deferToNextBoot'))->invoke($this->createService($this->backupDir, $livePath), $backupPath, $livePath, '', '', '');
            self::assertInstanceOf(Result::class, $deferred);
            $this->assertNormalResult($deferred, $supervised ? 'The restore waits for the next start, and Tabularr is restarting now to apply it.' : 'The restore waits for the next start of Tabularr.');
            $value = $result->isSuccess() && is_array($result->getValue()) ? $result->getValue() : [];
            $tables = null;
            if (is_file(SqliteFileSwap::pendingPath($livePath))) {
                $parked = new SqliteConnection(SqliteFileSwap::pendingPath($livePath), SQLITE3_OPEN_READONLY);
                try {
                    $tables = $parked->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE name IN ('media_files', 'app_settings')");
                } finally {
                    $parked->close();
                }
            }
            self::assertSame([
                true, $id, $livePath, true, $supervised, 'original', 2,
                $id, 'locked', true, false, [], [], '', '',
                $supervised, [],
            ], [
                $result->isSuccess(), ($value['restored_backup_id'] ?? null), ($value['database_path'] ?? null), ($value['deferred'] ?? null), ($value['restarting'] ?? null),
                $holder->querySingle('SELECT value FROM sentinel'), $tables,
                ($report['backup_id'] ?? null), ($report['backup_name'] ?? null), ($report['deferred'] ?? null), ($report['migrating'] ?? null),
                ($report['notes'] ?? null), ($report['schedules_realigned'] ?? null), ($report['safety_backup_name'] ?? null), ($report['config_recovered_path'] ?? null),
                is_file($this->liveDir . '/power-intent'), glob(SqliteFileSwap::stagingGlob($livePath)),
            ]);
        } finally {
            $holder->close();
            putenv(\App\Core\Lifecycle\LifecycleSupervision::SUPERVISED_ENV . ($prior === false ? '' : '=' . $prior));
        }
    }

    public function testAStagedRestoreRemainsInformationalWhenRestartDeclarationFails(): void
    {
        mkdir($this->backupDir, 0777, true);
        $backupPath = $this->writeBackupFile('staged-no-restart.db');
        $livePath = $this->liveDir . '/live.db';
        mkdir($this->liveDir . '/power-intent', 0777, true);
        $prior = getenv(\App\Core\Lifecycle\LifecycleSupervision::SUPERVISED_ENV);
        putenv(\App\Core\Lifecycle\LifecycleSupervision::SUPERVISED_ENV . '=1');
        try {
            $service = $this->createService($this->backupDir, $livePath);
            $result = (new \ReflectionMethod(BackupService::class, 'deferToNextBoot'))->invoke($service, $backupPath, $livePath, '', '', '');
            self::assertInstanceOf(Result::class, $result);
            self::assertTrue($result->isSuccess());
            self::assertFalse($result->getValue());
            $this->assertNormalResult($result, 'The restore waits for the next start of Tabularr.');
        } finally {
            putenv(\App\Core\Lifecycle\LifecycleSupervision::SUPERVISED_ENV . ($prior === false ? '' : '=' . $prior));
        }
    }

    /** @return array<string, array{bool}> */
    public static function supervisionStates(): array
    {
        return ['manual restart' => [false], 'supervised restart' => [true]];
    }

    /** Invalid IDs and missing files refuse restore before writing a safety backup. */
    #[\PHPUnit\Framework\Attributes\DataProvider('unavailableBackups')]
    public function testUnavailableBackupRefusals(int $id, string $path, string $message): void
    {
        if ($id > 0) {
            $path = $path === '' ? '' : $this->missingFile;
            $this->insertBackup('missing', $path);
            $message .= PathNormalizer::forDisplay($path);
        }
        $result = $this->createServiceWithSettings(['backups.auto_backup_before_restore' => '1'], $this->backupDir)->restoreBackup($id)
            ->log(self::createStub(ResultHandler::class), 'test');
        self::assertSame([true, $message, false], [$result->isFailure(), $result->getMessage(), is_dir($this->backupDir)]);
    }

    /** @return array<string, array{int, string, string}> */
    public static function unavailableBackups(): array
    {
        return [
            'zero' => [0, '', 'Invalid backup ID.'],
            'negative' => [-1, '', 'Invalid backup ID.'],
            'empty path' => [1, '', 'Backup file missing: '],
            'missing file' => [1, 'missing', 'Backup file missing: '],
        ];
    }

    /** Name collisions reserve both compressed and plain filenames. */
    public function testBackupNameCollisionsKeepBothExistingArchives(): void
    {
        mkdir($this->backupDir, 0777, true);
        $base = 'nightly_' . AppVersion::display();
        $plain = $this->writeBackupFile($base . '.db');
        $compressed = $this->writeCompressedBackupFile($base . '_1.db', null);
        $plainBytes = file_get_contents($plain);
        $compressedBytes = file_get_contents($compressed);
        $result = $this->createService()->createBackup('nightly')->log(self::createStub(ResultHandler::class), 'test');
        $value = $result->isSuccess() && is_array($result->getValue()) ? $result->getValue() : [];
        self::assertSame(
            [true, $this->backupDir . '/' . $base . '_2.db', $plainBytes, $compressedBytes],
            [$result->isSuccess(), $value['backup_path'], file_get_contents($plain), file_get_contents($compressed)],
        );
    }

    /** A refused safety backup leaves the live file and the restore archive unchanged. */
    public function testRestoreStopsWhenItsSafetyBackupCannotBeCreated(): void
    {
        mkdir($this->backupDir, 0777, true);
        $backupPath = $this->writeBackupFile('safety.db');
        $this->insertBackup('safety', $backupPath);
        $livePath = $this->liveDir . '/live.db';
        file_put_contents($livePath, 'original');
        $service = $this->createServiceWithSettings(
            ['backups.auto_backup_before_restore' => '1'],
            $this->backupDir,
            $livePath,
            FixedDirectoryWriteAccess::refusing([$this->backupDir => 'Disk full']),
        );
        $result = $service->restoreBackup((int) $this->db->lastInsertRowID())->log(self::createStub(ResultHandler::class), 'test');
        self::assertSame(
            [true, 'original', true, []],
            [$result->isFailure(), file_get_contents($livePath), is_file($backupPath), glob(SqliteFileSwap::stagingGlob($livePath))],
        );
        // The backup's own reason reaches the reader, between what happened and the way on.
        self::assertSame(
            'The backup before the restore failed, so nothing was restored. The backup folder cannot be written: '
            . PathNormalizer::forDisplay($this->backupDir) . ': Disk full. No backup can be created until that is fixed. Check ownership and permissions on it, or set a '
            . 'different backup folder in ' . NameMark::of(SettingsPath::Backups->value) . NameMark::fromStars('. To restore without that backup, turn off *Backup Before Restore* in ') . NameMark::of(SettingsPath::Backups->value) . '.',
            $result->getMessage(),
        );
    }

    /** A refused VACUUM preparation keeps a failed row without creating a file. */
    public function testFailedVacuumPreparationLeavesNoBackup(): void
    {
        $schema = $this->db->querySingle("SELECT sql FROM sqlite_master WHERE name = 'system_backups'");
        self::assertIsString($schema);
        $this->db->close();
        $this->db = new class (':memory:') extends SqliteConnection {
            public function prepare(string $query): SqliteStatement|false
            {
                if ($query === 'VACUUM INTO :target') {
                    return false;
                }

                return parent::prepare($query);
            }

            public function lastErrorMsg(): string
            {
                return 'VACUUM preparation refused';
            }
        };
        self::assertTrue($this->db->exec($schema));
        self::makeItLookLikeOurDatabase($this->db);
        $this->insertBackup('existing', $this->presentFile1);

        $result = $this->createService()->createBackup('failed')
            ->log(self::createStub(ResultHandler::class), 'test');

        self::assertTrue($result->isFailure());
        self::assertSame('Failed to prepare the database backup: VACUUM preparation refused', $result->getMessage());
        self::assertTrue($result->isSubtype(ResultSubtype::DatabaseFailure));
        self::assertFileDoesNotExist($this->backupDir . '/failed_' . AppVersion::display() . '.db');
        self::assertSame([], glob($this->backupDir . '/*'));
        self::assertSame(1, $this->db->querySingle("SELECT COUNT(*) FROM system_backups WHERE status <> 'failed'"));
        self::assertSame(
            ['backup_name' => 'existing', 'backup_path' => $this->presentFile1, 'status' => 'created'],
            $this->db->querySingle("SELECT backup_name, backup_path, status FROM system_backups WHERE status <> 'failed'", true),
        );
        self::assertSame(BackupEnd::COPY_FAILED, $this->db->querySingle("SELECT json_extract(metadata_json, '$.end_reason') FROM system_backups WHERE status = 'failed'"));
    }

    /** A refused VACUUM execution keeps a failed row and leaves no output file. */
    public function testFailedVacuumExecutionLeavesNoBackup(): void
    {
        self::assertTrue($this->db->exec('BEGIN'));
        try {
            $result = $this->createService()->createBackup('failed')
                ->log(self::createStub(ResultHandler::class), 'test');

            self::assertTrue($result->isFailure());
            self::assertSame('Failed to create database backup: cannot VACUUM from within a transaction', $result->getMessage());
            self::assertTrue($result->isSubtype(ResultSubtype::DatabaseFailure));
            self::assertFileDoesNotExist($this->backupDir . '/failed_' . AppVersion::display() . '.db');
            self::assertSame([], glob($this->backupDir . '/*'));
            self::assertSame(0, $this->db->querySingle("SELECT COUNT(*) FROM system_backups WHERE status <> 'failed'"));
        } finally {
            $this->db->exec('ROLLBACK');
        }
    }

    /** A malformed source leaves no partial VACUUM output, and its row says it failed. */
    public function testFailedVacuumWithMalformedSourceLeavesNoBackup(): void
    {
        $schema = $this->db->querySingle("SELECT sql FROM sqlite_master WHERE name = 'system_backups'");
        self::assertIsString($schema);
        $this->db->close();
        $source = $this->liveDir . '/malformed.db';
        $this->db = new SqliteConnection($source);
        self::assertTrue($this->db->exec($schema));
        self::makeItLookLikeOurDatabase($this->db);
        self::assertTrue($this->db->exec('CREATE TABLE damaged (value TEXT)'));
        $page = $this->db->querySingle("SELECT rootpage FROM sqlite_master WHERE name = 'damaged'");
        $pageSize = $this->db->querySingle('PRAGMA page_size');
        self::assertIsInt($page);
        self::assertIsInt($pageSize);
        $this->db->close();
        $bytes = file_get_contents($source);
        self::assertIsString($bytes);
        $bytes[($page - 1) * $pageSize] = "\xff";
        file_put_contents($source, $bytes);
        $this->db = new SqliteConnection($source);

        $result = $this->createService()->createBackup('failed')
            ->log(self::createStub(ResultHandler::class), 'test');

        self::assertTrue($result->isFailure());
        self::assertSame('Failed to create database backup: database disk image is malformed', $result->getMessage());
        self::assertTrue($result->isSubtype(ResultSubtype::DatabaseFailure));
        self::assertFileDoesNotExist($this->backupDir . '/failed_' . AppVersion::display() . '.db');
        self::assertSame([], glob($this->backupDir . '/*'));
        self::assertSame('failed', $this->db->querySingle('SELECT status FROM system_backups'));
    }

    /** A settled file needs a complete SQLite header before its row is promoted. */
    #[DataProvider('settledBackupFiles')]
    public function testSettledBackupHeaderValidation(string $kind, string $expectedStatus): void
    {
        mkdir($this->backupDir, 0777, true);
        $path = $this->writeBackupFile('settled.db');
        $bytes = file_get_contents($path);
        self::assertIsString($bytes);
        $bytes = match ($kind) {
            'truncated-page' => substr($bytes, 0, -4096),
            'truncated-byte' => substr($bytes, 0, -1),
            'non-sqlite' => str_repeat('x', 100),
            'wrong-signature' => substr_replace($bytes, str_repeat('x', 16), 0, 16),
            'short-header' => substr($bytes, 0, 99),
            'zero-header' => str_repeat("\0", 4096),
            'invalid-page-size' => substr_replace($bytes, pack('n', 513), 16, 2),
            'zero-page-count' => substr_replace($bytes, pack('N', 0), 28, 4),
            'stale-page-count' => substr_replace($bytes, pack('N', 99), 92, 4),
            default => $bytes,
        };
        if (in_array($kind, ['large-pages', 'small-pages'], true)) {
            $file = new SqliteConnection($path);
            $file->exec('PRAGMA page_size = ' . ($kind === 'small-pages' ? 512 : 65536));
            $file->exec('VACUUM');
            $file->close();
            $bytes = file_get_contents($path);
            self::assertIsString($bytes);
        }
        self::assertSame(strlen($bytes), file_put_contents($path, $bytes));
        touch($path, time() - SettingsRegistry::BACKUP_SCRATCH_TTL_SECONDS - 60);
        clearstatcache(true, $path);
        $this->insertBackup('settled', $path);
        $this->db->exec("UPDATE system_backups SET status = 'creating', backup_size_bytes = 0");
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::exactly($expectedStatus === 'creating' ? 2 : 0))->method('notice');
        $logger->expects(self::never())->method('warning');
        $service = $this->createService(logger: $logger);

        for ($list = 0; $list < 2; $list++) {
            // Another backup runs, so the row's own run may too, and only an hour-old file
            // with a whole header is promoted.
            $result = $this->runLock->whileRunning(static fn(): Result => $service->listBackups())->log(self::createStub(ResultHandler::class), 'test');
            self::assertTrue($result->isSuccess());
            self::assertCount(1, $result->getValue());
            $backup = $result->getValue()[0];
            self::assertSame($expectedStatus, $backup->status);
            self::assertSame(strlen($bytes), $backup->backupSizeBytes);
            self::assertSame($path, $backup->backupPath);
            self::assertSame($bytes, file_get_contents($path));
        }
    }

    /** When no backup runs, a header that does not prove the file whole makes the row stopped. */
    #[DataProvider('settledBackupFiles')]
    public function testAStoppedRunsFileIsJudgedByItsHeader(string $kind, string $whileARunRuns): void
    {
        mkdir($this->backupDir, 0777, true);
        $path = $this->writeBackupFile('settled.db');
        $bytes = (string) file_get_contents($path);
        $bytes = match ($kind) {
            'truncated-page' => substr($bytes, 0, -4096),
            'truncated-byte' => substr($bytes, 0, -1),
            'non-sqlite' => str_repeat('x', 100),
            'wrong-signature' => substr_replace($bytes, str_repeat('x', 16), 0, 16),
            'short-header' => substr($bytes, 0, 99),
            'zero-header' => str_repeat("\0", 4096),
            'invalid-page-size' => substr_replace($bytes, pack('n', 513), 16, 2),
            'zero-page-count' => substr_replace($bytes, pack('N', 0), 28, 4),
            'stale-page-count' => substr_replace($bytes, pack('N', 99), 92, 4),
            default => $bytes,
        };
        if (in_array($kind, ['large-pages', 'small-pages'], true)) {
            $file = new SqliteConnection($path);
            $file->exec('PRAGMA page_size = ' . ($kind === 'small-pages' ? 512 : 65536));
            $file->exec('VACUUM');
            $file->close();
            $bytes = (string) file_get_contents($path);
        }
        file_put_contents($path, $bytes);
        clearstatcache(true, $path);
        $this->insertRowAt('settled', $path, 'creating');

        $backups = $this->createService()->listBackups()->getValue();

        self::assertCount(1, $backups);
        self::assertSame($whileARunRuns === 'creating' ? 'stopped' : 'created', $backups[0]->status);
        self::assertSame(strlen($bytes), $backups[0]->backupSizeBytes);
        self::assertSame($bytes, file_get_contents($path), 'Settling never changes the file.');
    }

    /** @return iterable<string, array{string, string}> */
    public static function settledBackupFiles(): iterable
    {
        foreach (['truncated-page', 'truncated-byte', 'non-sqlite', 'short-header', 'zero-header',
            'invalid-page-size', 'zero-page-count', 'stale-page-count', 'wrong-signature'] as $kind) {
            yield $kind => [$kind, 'creating'];
        }
        yield 'complete' => ['complete', 'created'];
        yield 'large-pages' => ['large-pages', 'created'];
        yield 'small-pages' => ['small-pages', 'created'];
    }

    /** While a backup runs, a recent file stays creating whether its copy is complete or truncated. */
    #[DataProvider('unsettledBackupFiles')]
    public function testUnsettledBackupStatusIsPreserved(bool $truncate): void
    {
        mkdir($this->backupDir, 0777, true);
        $path = $this->writeBackupFile('unsettled.db');
        if ($truncate) {
            $handle = fopen($path, 'r+b');
            self::assertNotFalse($handle);
            self::assertTrue(ftruncate($handle, 4096));
            fclose($handle);
        }
        touch($path, time());
        clearstatcache(true, $path);
        $this->insertBackup('unsettled', $path);
        $this->db->exec("UPDATE system_backups SET status = 'creating'");
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('notice');
        $service = $this->createService(logger: $logger);
        $result = $this->runLock->whileRunning(static fn(): Result => $service->listBackups())
            ->log(self::createStub(ResultHandler::class), 'test');

        self::assertTrue($result->isSuccess());
        self::assertCount(1, $result->getValue());
        self::assertSame('creating', $result->getValue()[0]->status);
        self::assertSame(filesize($path), $result->getValue()[0]->backupSizeBytes);
        self::assertFileExists($path);
    }

    /** @return iterable<string, array{bool}> */
    public static function unsettledBackupFiles(): iterable
    {
        yield 'complete' => [false];
        yield 'truncated' => [true];
    }

    /** A failed final UPDATE preparation leaves a complete backup for later healing. */
    public function testFailedFinalizePreparationLogsAndKeepsCompleteBackup(): void
    {
        $schema = $this->db->querySingle("SELECT sql FROM sqlite_master WHERE name = 'system_backups'");
        self::assertIsString($schema);
        $this->db->close();
        $this->db = new class (':memory:') extends SqliteConnection {
            public function prepare(string $query): SqliteStatement|false
            {
                if (str_starts_with($query, 'UPDATE system_backups SET backup_path = :path')) {
                    return false;
                }
                return parent::prepare($query);
            }

            public function lastErrorMsg(): string
            {
                return 'Final UPDATE preparation refused';
            }
        };
        self::assertTrue($this->db->exec($schema));
        self::makeItLookLikeOurDatabase($this->db);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->with(
            self::stringContains('Final UPDATE preparation refused'),
            'BackupService',
        );
        $service = $this->createService(logger: $logger);
        $result = $service->createBackup('finalize')->log(self::createStub(ResultHandler::class), 'test');

        self::assertTrue($result->isSuccess());
        $path = $result->getValue()['backup_path'];
        self::assertIsString($path);
        self::assertFileExists($path);
        self::assertSame('creating', $this->db->querySingle('SELECT status FROM system_backups'));
        $file = new SqliteConnection($path, SQLITE3_OPEN_READONLY);
        self::assertSame('ok', $file->querySingle('PRAGMA quick_check'));
        $file->close();
        touch($path, time() - SettingsRegistry::BACKUP_SCRATCH_TTL_SECONDS - 60);
        clearstatcache(true, $path);
        $listed = $service->listBackups()->log(self::createStub(ResultHandler::class), 'test');
        self::assertTrue($listed->isSuccess());
        self::assertSame('created', $listed->getValue()[0]->status);
    }

    public function testDuplicatePreCompressionRowsAreRemovedWithoutLosingTheArchiveSnapshot(): void
    {
        mkdir($this->backupDir, 0777, true);
        $plain = $this->backupDir . '/duplicate.db';
        $archive = $plain . '.gz';
        file_put_contents($archive, 'complete archive');
        $this->insertBackup('frozen', $plain);
        $this->insertBackup('archive', $archive);
        $archiveId = (int) $this->db->lastInsertRowID();
        $this->db->exec("UPDATE system_backups SET config_json = 'retained snapshot' WHERE backup_name = 'archive'");

        $listed = $this->createService()->listBackups();

        self::assertTrue($listed->isSuccess());
        self::assertCount(1, $listed->getValue());
        self::assertSame($archiveId, $listed->getValue()[0]->id);
        self::assertSame(1, $this->db->querySingle('SELECT COUNT(*) FROM system_backups'));
        self::assertSame('retained snapshot', $this->db->querySingle('SELECT config_json FROM system_backups'));
        self::assertSame('complete archive', file_get_contents($archive));
    }

    private static function probe(): BackupFileProbe
    {
        return new BackupFileProbe(new DatabaseFileInspector(self::createStub(LoggerInterface::class)));
    }

    /** A SQLite file that holds another program's table. */
    private function writeForeignFile(string $fileName, bool $compressed = false): string
    {
        $path = $this->backupDir . '/' . $fileName;
        $file = new SqliteConnection($path);
        $file->exec('CREATE TABLE app_settings (id INTEGER PRIMARY KEY)');
        $file->exec('CREATE TABLE songs (title TEXT)');
        $file->close();
        touch($path, (int) strtotime('2020-01-01'));
        if (!$compressed) {
            return $path;
        }
        self::assertTrue(\App\Core\Utils\GzipFile::compress($path, $path . '.gz', SettingsRegistry::ARCHIVE_COMPRESSION_LEVEL));
        unlink($path);

        return $path . '.gz';
    }

    private function writeBackupFile(string $fileName): string
    {
        $path = $this->backupDir . '/' . $fileName;
        $file = new SqliteConnection($path);
        self::makeItLookLikeOurDatabase($file);
        $file->close();

        return $path;
    }

    /**
     * Give a fixture the two tables a restore checks for before it will replace the
     * live database with it.
     *
     * Not decoration. A restore refuses a SQLite file that is not this app's, because
     * users drop hand-made copies into the backup directory and a foreign database
     * reports `user_version` 0. Which sails straight through the schema gate. Fixtures
     * that stand in for a backup therefore have to look like one; a `CREATE TABLE t`
     * would be testing the refusal path while claiming to test the restore.
     */
    /**
     * A backup file shaped like schema 81 to 88, whose `system_backups` row keeps its
     * snapshot in `config_ini`. It stays at `user_version` 0 because the live test
     * database does, and the reader goes by the column rather than the version.
     */
    private function writePreV89BackupFile(string $fileName, string $configText): string
    {
        $backupFile = $this->backupDir . '/' . $fileName;
        $file = new SqliteConnection($backupFile);
        self::makeItLookLikeOurDatabase($file);
        $file->exec(
            "CREATE TABLE system_backups (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                backup_name TEXT NOT NULL,
                backup_path TEXT NOT NULL,
                backup_size_bytes INTEGER NOT NULL DEFAULT 0,
                status TEXT NOT NULL DEFAULT 'created',
                metadata_json TEXT,
                config_source_path TEXT,
                config_ini TEXT,
                config_settings_json TEXT,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )",
        );
        $insert = $file->prepare(
            "INSERT INTO system_backups (backup_name, backup_path, config_source_path, config_ini, config_settings_json)
             VALUES (:name, '', '/old/config.json', :config, '[]')",
        );
        self::assertNotFalse($insert);
        $insert->bindValue(':name', $fileName, SQLITE3_TEXT);
        $insert->bindValue(':config', $configText, SQLITE3_TEXT);
        self::assertNotFalse($insert->execute());
        $insert->close();
        $file->close();

        return $backupFile;
    }

    /**
     * The settings a restore leaves waiting in the database it brings, applied by the configured
     * section once that database is the live one, as {@see RestoredSettings::applyIfWaiting()} does
     * at that point. {@see \Tests\Integration\Backup\RestoredSettingsTest} covers the real one.
     */
    private function restoredSettings(?string $livePath): RestoredSettings
    {
        $restored = self::createStub(RestoredSettings::class);
        $restored->method('applyIfWaiting')->willReturnCallback(function () use ($livePath): Result {
            $waiting = null;
            if ($livePath !== null && is_file($livePath)) {
                $db = new SqliteConnection($livePath);
                try {
                    $waiting = @$db->querySingle("SELECT setting_value FROM app_settings WHERE setting_key = '" . RestoredSettings::KEY . "' AND deleted_at IS NULL");
                    @$db->exec("UPDATE app_settings SET deleted_at = CURRENT_TIMESTAMP WHERE setting_key = '" . RestoredSettings::KEY . "'");
                } finally {
                    $db->close();
                }
            }
            if (!is_string($waiting) || $waiting === '') {
                return Result::successWithArray([], 'No restored settings wait.', LogLevel::Debug);
            }
            $record = json_decode($waiting, true);
            self::assertIsArray($record);
            $notes = [];
            $applied = $this->configRestoreSection->apply(Cast::toString($record['snapshot'] ?? ''), [], $notes);
            $served = is_array($record['serving_before'] ?? null)
                ? array_values(array_filter(array_map(\App\Library\Libraries\ServedConnection::fromArray(...), $record['serving_before'])))
                : null;
            $this->connectionServing->afterSave($served);

            return Result::successWithArray([
                'notes'   => $notes,
                'summary' => $applied->isSuccess() ? $applied->getValue() : ['libraries' => 0, 'connections' => 0, 'global' => 0, 'keys' => 0],
            ], 'applied', LogLevel::Debug);
        });

        return $restored;
    }

    private function connectionRegistry(): ConnectionRegistry
    {
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getConnections')->willReturn([]);

        return $registry;
    }

    private function stoppedBackups(MainDatabase $libraryDb): StoppedBackups
    {
        return new StoppedBackups($libraryDb, new SqliteRunnerFactory(), $this->runLock, self::createStub(LoggerInterface::class), new SqliteIntegrityCheck(new SqliteRunnerFactory(), self::createStub(LoggerInterface::class)), self::createStub(\App\Library\Scanner\Parallel\JobCancelRequests::class));
    }

    private function runningTasks(): RunningTaskInspector
    {
        $queue = self::createStub(TaskQueueRepository::class);
        $queue->method('summarizeRunningByTaskKey')->willReturnCallback(
            fn(): Result => $this->runningNow === null
                ? Result::databaseFailure('jobs unreadable')
                : Result::successWithArray($this->runningNow, 'running')->withCategory('test'),
        );

        return new RunningTaskInspector($queue, new TaskRegistry(), self::createStub(ResultHandler::class));
    }

    private static function makeItLookLikeOurDatabase(SqliteConnection $file): void
    {
        $file->exec('CREATE TABLE IF NOT EXISTS media_files (id INTEGER PRIMARY KEY, file_path TEXT)');
        $file->exec('CREATE TABLE IF NOT EXISTS app_settings (id INTEGER PRIMARY KEY AUTOINCREMENT, setting_key TEXT NOT NULL, setting_value TEXT NOT NULL, deleted_at TEXT, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)');
        if ((int) $file->querySingle('PRAGMA user_version') === 0) {
            $file->exec('PRAGMA user_version = ' . SchemaMigrator::SCHEMA_VERSION);
        }
    }

    private function countBackupRows(int $backupId): int
    {
        $stmt = $this->db->prepare('SELECT COUNT(*) AS c FROM system_backups WHERE id = :id');
        self::assertNotFalse($stmt, 'Failed to prepare backup count');
        $stmt->bindValue(':id', $backupId, SQLITE3_INTEGER);
        $query = $stmt->execute();
        self::assertNotFalse($query);
        $row = $query->fetchArray(SQLITE3_ASSOC);
        $query->finalize();

        return is_array($row) ? RowCast::int($row['c'] ?? null) : 0;
    }

    /** A row as a backup run writes it, at `$status`. */
    private function insertRowAt(string $name, string $path, string $status, ?string $createdAt = null): int
    {
        $stmt = $this->db->prepare(
            'INSERT INTO system_backups (backup_name, backup_path, backup_size_bytes, status, created_at)
             VALUES (:name, :path, 0, :status, :created_at)',
        );
        self::assertNotFalse($stmt);
        $stmt->bindValue(':name', $name, SQLITE3_TEXT);
        $stmt->bindValue(':path', $path, SQLITE3_TEXT);
        $stmt->bindValue(':status', $status, SQLITE3_TEXT);
        $stmt->bindValue(':created_at', $createdAt ?? gmdate('Y-m-d H:i:s'), SQLITE3_TEXT);
        $stmt->execute();

        return (int) $this->db->lastInsertRowID();
    }

    /**
     * The first pages of a backup file, as a run stopped while `VACUUM INTO` wrote it leaves
     * one: a header whose page count names more pages than the file holds.
     */
    private function writeHalfBackupFile(string $fileName): string
    {
        $whole = $this->writeBackupFile($fileName);
        $bytes = (string) file_get_contents($whole);
        file_put_contents($whole, substr($bytes, 0, intdiv(strlen($bytes), 2)));

        return $whole;
    }

    private function insertBackup(string $name, string $path): void
    {
        $stmt = $this->db->prepare(
            'INSERT INTO system_backups (backup_name, backup_path, backup_size_bytes, status, created_at)
             VALUES (:name, :path, 1024, :status, :created_at)',
        );
        self::assertNotFalse($stmt, 'Failed to prepare backup insert');
        $stmt->bindValue(':name', $name, SQLITE3_TEXT);
        $stmt->bindValue(':path', $path, SQLITE3_TEXT);
        $stmt->bindValue(':status', 'created', SQLITE3_TEXT);
        $stmt->bindValue(':created_at', gmdate('Y-m-d H:i:s'), SQLITE3_TEXT);
        $stmt->execute();
    }

    private function createServiceWithRetention(string $backupDir, int $retention): BackupService
    {
        return $this->createServiceWithSettings(['backups.retention_count' => (string) $retention], $backupDir);
    }

    /** A service whose every settings read comes back a database failure. */
    private function createServiceWhoseSettingsCannotBeRead(string $backupDir): BackupService
    {
        $libraryDb = self::createStub(MainDatabase::class);
        $libraryDb->method('reopen')->willReturn(true);
        $libraryDb->method('getDb')->willReturn($this->db);

        $settingsRepo = self::createStub(AppSettingsRepository::class);
        $settingsRepo->method('listRaw')->willReturn(Result::successWithArray([], 'settings list')->withCategory('test'));
        $settingsRepo->method('getByKey')->willReturn(Result::databaseFailure('app_settings unreadable'));

        $config = self::createStub(Config::class);
        $config->method('getDbBackupDir')->willReturn($backupDir);

        return new BackupService(
            $libraryDb,
            $settingsRepo,
            self::createStub(LoggerInterface::class),
            new SqliteRunnerFactory(),
            self::createStub(ResultHandler::class),
            $config,
            new DatabaseEpoch($this->liveDir . '/database-epoch'),
            $this->pendingMigration,
            self::createStub(VersionedCache::class),
            new PowerIntentFile($this->liveDir . '/power-intent'),
            $this->restoredSettings(null),
            $this->scheduleRealigner,
            $this->restoreReportService,
            FixedDirectoryWriteAccess::allWritable(),
            new BackupStaging(self::createStub(LoggerInterface::class)),
            new SqliteIntegrityCheck(new SqliteRunnerFactory(), self::createStub(LoggerInterface::class)),
            DatabaseDamageMarker::in($this->liveDir),
            $this->connectionServing,
            $this->connectionRegistry(),
            RestoreLock::in($this->liveDir),
            self::probe(),
            $this->runningTasks(),
            \Tests\Support\FileTransferFactory::sameDevice(),
            $this->runLock,
            $this->stoppedBackups($libraryDb),
        );
    }

    /**
     * @param array<string, string|bool> $settings app_settings values by key; any key not
     *                                        listed reads as "0" (retention unlimited,
     *                                        auto-backup-before-restore off).
     */
    private function createServiceWithSettings(
        array                 $settings,
        string                $backupDir,
        ?string               $livePath = null,
        ?DirectoryWriteAccess $directoryWriteAccess = null,
        ?SqliteIntegrityCheck $integrityCheck = null,
        ?PrivateDataFile      $privateFiles = null,
        ?BackupFileProbe      $probe = null,
        ?\App\Core\Files\FileTransfer $fileTransfer = null,
        ?BackupRoom           $room = null,
    ): BackupService {
        $libraryDb = self::createStub(MainDatabase::class);
        $libraryDb->method('reopen')->willReturn(true);
        $libraryDb->method('getDb')->willReturn($this->db);
        if ($livePath !== null) {
            $libraryDb->method('getDatabasePath')->willReturn($livePath);
        }

        $settingsRepo = self::createStub(AppSettingsRepository::class);
        $settingsRepo->method('listRaw')->willReturn(Result::successWithArray([], 'settings list')->withCategory('test'));
        $settingsRepo->method('getByKey')->willReturnCallback(
            static fn(string $key): Result => Result::successWithArray(
                ['value' => $settings[$key] ?? '0'],
                'setting',
            )->withCategory('test'),
        );

        $config = self::createStub(Config::class);
        $config->method('getDbBackupDir')->willReturn($backupDir);

        return new BackupService(
            $libraryDb,
            $settingsRepo,
            self::createStub(LoggerInterface::class),
            new SqliteRunnerFactory(),
            self::createStub(ResultHandler::class),
            $config,
            new DatabaseEpoch($this->liveDir . '/database-epoch'),
            $this->pendingMigration,
            self::createStub(VersionedCache::class),
            new PowerIntentFile($this->liveDir . '/power-intent'),
            $this->restoredSettings($livePath),
            $this->scheduleRealigner,
            $this->restoreReportService,
            $directoryWriteAccess ?? FixedDirectoryWriteAccess::allWritable(),
            new BackupStaging(self::createStub(LoggerInterface::class)),
            $integrityCheck ?? new SqliteIntegrityCheck(new SqliteRunnerFactory(), self::createStub(LoggerInterface::class)),
            DatabaseDamageMarker::in($this->liveDir),
            $this->connectionServing,
            $this->connectionRegistry(),
            RestoreLock::in($this->liveDir),
            $probe ?? self::probe(),
            $this->runningTasks(),
            $fileTransfer ?? \Tests\Support\FileTransferFactory::sameDevice(),
            $this->runLock,
            $this->stoppedBackups($libraryDb),
            $privateFiles ?? new PrivateDataFile(),
            $room ?? new BackupRoom(),
        );
    }

    /**
     * @param string|null $backupDir null is this test's own (unmkdir'd) temp path, never the
     *   service's `<app>/archive/backups` fallback. `listBackups()` indexes whatever is in
     *   the backup directory, and that fallback is a REAL directory in a normal checkout.
     *   the main one here holds an 895 MB `backup_20260714_080012.db`, which duly appeared
     *   in two listing assertions the moment adoption landed. It passed in a fresh worktree
     *   purely because nothing had created `archive/` there yet: the classic failure of letting the host
     *   decide what the test covers.
     */
    private function createService(
        ?string               $backupDir = null,
        ?string               $livePath = null,
        ?DirectoryWriteAccess $directoryWriteAccess = null,
        ?LoggerInterface $logger = null,
    ): BackupService {
        $libraryDb = self::createStub(MainDatabase::class);
        $libraryDb->method('reopen')->willReturn(true);
        $libraryDb->method('getDb')->willReturn($this->db);
        if ($livePath !== null) {
            $libraryDb->method('getDatabasePath')->willReturn($livePath);
        }

        // Settings reads must return real Results (Result is final. PHPUnit
        // cannot auto-stub it): empty settings list, and "0" for every key.
        // retention 0 = unlimited, auto-backup-before-restore "0" = off.
        $settingsRepo = self::createStub(AppSettingsRepository::class);
        $settingsRepo->method('listRaw')->willReturn(Result::successWithArray([], 'settings list')->withCategory('test'));
        $settingsRepo->method('getByKey')->willReturn(Result::successWithArray(['value' => '0'], 'setting')->withCategory('test'));

        $config = self::createStub(Config::class);
        $config->method('getDbBackupDir')->willReturn($backupDir ?? $this->backupDir);

        return new BackupService(
            $libraryDb,
            $settingsRepo,
            $logger ?? self::createStub(LoggerInterface::class),
            new SqliteRunnerFactory(),
            $logger !== null ? new ResultHandler($logger) : self::createStub(ResultHandler::class),
            $config,
            new DatabaseEpoch($this->liveDir . '/database-epoch'),
            $this->pendingMigration,
            self::createStub(VersionedCache::class),
            new PowerIntentFile($this->liveDir . '/power-intent'),
            $this->restoredSettings($livePath),
            $this->scheduleRealigner,
            $this->restoreReportService,
            $directoryWriteAccess ?? FixedDirectoryWriteAccess::allWritable(),
            new BackupStaging(self::createStub(LoggerInterface::class)),
            new SqliteIntegrityCheck(new SqliteRunnerFactory(), self::createStub(LoggerInterface::class)),
            DatabaseDamageMarker::in($this->liveDir),
            $this->connectionServing,
            $this->connectionRegistry(),
            RestoreLock::in($this->liveDir),
            self::probe(),
            $this->runningTasks(),
            \Tests\Support\FileTransferFactory::sameDevice(),
            $this->runLock,
            $this->stoppedBackups($libraryDb),
        );
    }

    /**
     * Assemble a service around a MainDatabase the caller built, for the tests whose
     * subject IS what the service does to that collaborator (see
     * {@see testRestoreNeverLeavesTheLiveConnectionClosedAndNeverClosesItBeforeTheSwap}).
     *
     * @param MainDatabase&Stub $libraryDb
     * @param array<string, string>      $settings app_settings values by key; anything not
     *                                             listed reads as "0".
     */
    private function makeService(
        MainDatabase $libraryDb,
        array $settings,
        string $backupDir,
        ?DatabaseEpoch $epoch = null,
    ): BackupService {
        $settingsRepo = self::createStub(AppSettingsRepository::class);
        $settingsRepo->method('listRaw')->willReturn(Result::successWithArray([], 'settings list')->withCategory('test'));
        $settingsRepo->method('getByKey')->willReturnCallback(
            static fn(string $key): Result => Result::successWithArray(
                ['value' => $settings[$key] ?? '0'],
                'setting',
            )->withCategory('test'),
        );

        $config = self::createStub(Config::class);
        $config->method('getDbBackupDir')->willReturn($backupDir);

        return new BackupService(
            $libraryDb,
            $settingsRepo,
            self::createStub(LoggerInterface::class),
            new SqliteRunnerFactory(),
            self::createStub(ResultHandler::class),
            $config,
            $epoch ?? new DatabaseEpoch($this->liveDir . '/database-epoch'),
            $this->pendingMigration,
            self::createStub(VersionedCache::class),
            new PowerIntentFile($this->liveDir . '/power-intent'),
            $this->restoredSettings(null),
            $this->scheduleRealigner,
            $this->restoreReportService,
            FixedDirectoryWriteAccess::allWritable(),
            new BackupStaging(self::createStub(LoggerInterface::class)),
            new SqliteIntegrityCheck(new SqliteRunnerFactory(), self::createStub(LoggerInterface::class)),
            DatabaseDamageMarker::in($this->liveDir),
            $this->connectionServing,
            $this->connectionRegistry(),
            RestoreLock::in($this->liveDir),
            self::probe(),
            $this->runningTasks(),
            \Tests\Support\FileTransferFactory::sameDevice(),
            $this->runLock,
            $this->stoppedBackups($libraryDb),
        );
    }

    public function testMalformedSnapshotIsRecoveredBesideAnAbsentConfig(): void
    {
        $configPath = $this->liveDir . '/config.json';
        $result = $this->restoreArchiveCarrying('{broken', $configPath);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertFileDoesNotExist($configPath);
        $sidecar = $this->liveDir . '/config.restored-from-backup.json';
        self::assertSame('{broken', file_get_contents($sidecar));
        self::assertSame($sidecar, $this->restoreValue($result)['config_recovered_path']);
    }

}
