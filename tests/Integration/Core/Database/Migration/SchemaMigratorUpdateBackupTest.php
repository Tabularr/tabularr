<?php

declare(strict_types=1);

namespace Tests\Integration\Core\Database\Migration;

use App\Backup\BackupRoom;
use App\Backup\BackupRunLock;
use App\Backup\BackupWorkingFolder;
use App\Backup\PreUpdateBackup;
use App\Backup\PreUpdateBackupCompression;
use App\Backup\Recovery\PreUpdateBackupName;
use App\Backup\WaitingCopy;
use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\MigrationState;
use App\Core\Database\Migration\MigrationStatus;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\Migration\UpdateBackup;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteIntegrityCheck;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\GzipFile;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\MigrationStates;
use Tests\Support\MigrationV81Fixture;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * An update backs the database up before its first step changes it, and an update that gets no
 * backup changes nothing. One update makes one backup, however often it is tried.
 */
final class SchemaMigratorUpdateBackupTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tempDir;
    private MainDatabase $library;
    private SqliteConnection $db;
    private MigrationState $state;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('update-backup');
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->tempDir);
        $this->library = new MainDatabase(new \App\Core\Utils\SystemMonotonicClock(), $config, self::createStub(LoggerInterface::class));
        $this->db = $this->library->getDb();
        $this->state = MigrationStates::temporary();
        MigrationV81Fixture::load($this->db);
    }

    protected function tearDown(): void
    {
        $this->library->close();
    }

    public function testAnUpdateWhoseBackupIsRefusedChangesNothing(): void
    {
        $before = $this->shape();
        $backup = $this->createMock(UpdateBackup::class);
        $backup->expects(self::once())->method('take')->willReturn(
            Result::fileSystemFailure('The disk is full.'),
        );
        $migrator = $this->migrator($backup);

        $migrator->migrate();

        self::assertSame($before, $this->shape(), 'No step ran and nothing was created.');
        $snapshot = $this->state->read();
        self::assertSame(MigrationStatus::NotBackedUp, $snapshot->status);
        self::assertSame(MigrationV81Fixture::VERSION, $snapshot->currentVersion);
        self::assertSame('The disk is full.', $snapshot->error, 'The page shows the reason under its own heading.');
        self::assertTrue($snapshot->status->needsAction());
        self::assertStringStartsWith('Tabularr backs up the database before an update changes it, and the backup could not be made. The disk is full. Nothing was changed.', (string) $migrator->refusal());
    }

    public function testAnUpdateBacksUpOnceBeforeItsFirstStepChangesTheDatabase(): void
    {
        $backup = $this->createMock(UpdateBackup::class);
        $backup->expects(self::once())->method('take')
            ->with(self::anything(), self::anything(), MigrationV81Fixture::VERSION)
            ->willReturnCallback(function (SqliteConnection $db): Result {
                self::assertSame(MigrationV81Fixture::VERSION, (int) $db->querySingle('PRAGMA user_version'), 'The backup is of the database before any step.');
                self::assertSame(SchemaMigrator::BACKUP_STEP_LABEL, $this->state->read()->stepLabel, 'The progress page says what runs.');

                return Result::successWithString('/backups/pre_update.db.gz', 'backed up', LogLevel::Debug);
            });

        $this->migrator($backup)->migrate();

        self::assertSame(SchemaMigrator::SCHEMA_VERSION, (int) $this->db->querySingle('PRAGMA user_version'));
    }

    /**
     * The backup is the first step the Updating the Database page counts, from the announcement
     * before the hand-off to the walk, so the first schema step is step 2.
     */
    public function testTheBackupIsStepOneFromTheAnnouncementOn(): void
    {
        $steps = SchemaMigrator::SCHEMA_VERSION - MigrationV81Fixture::VERSION;
        $seen = [];
        $backup = $this->createMock(UpdateBackup::class);
        $backup->expects(self::once())->method('take')->willReturnCallback(function () use (&$seen): Result {
            $seen[] = $this->state->read()->stepLine() . ': ' . $this->state->read()->stepLabel;

            return Result::successWithString('/backups/pre_update.db.gz', 'backed up', LogLevel::Debug);
        });
        $migrator = $this->migrator($backup);

        $migrator->announcePending();
        $announced = $this->state->read();
        $migrator->migrate();

        $total = $steps + 1;
        self::assertSame('Step 1 of ' . $total . ': ' . SchemaMigrator::BACKUP_STEP_LABEL, $announced->stepLine() . ': ' . $announced->stepLabel);
        self::assertSame(['Step 1 of ' . $total . ': ' . SchemaMigrator::BACKUP_STEP_LABEL], $seen);
    }

    /** A run that starts from a restored backup makes no backup, so its first schema step is step 1. */
    public function testARunAfterARestoreCountsNoBackupStep(): void
    {
        $backup = $this->createMock(UpdateBackup::class);
        $backup->expects(self::never())->method('take');

        $this->migrator($backup)->announcePending('/backups/backup_v0.1.0_20260101_120000.db.gz');

        self::assertSame('Step 1 of ' . (SchemaMigrator::SCHEMA_VERSION - MigrationV81Fixture::VERSION), $this->state->read()->stepLine());
    }

    /** A retry of a walk that stopped at a step goes on from where it was, with the backup it made. */
    public function testARetryOfAFailedUpdateMakesNoSecondBackup(): void
    {
        self::assertTrue($this->state->markFailed(MigrationV81Fixture::VERSION, MigrationV81Fixture::VERSION, SchemaMigrator::SCHEMA_VERSION, 'a step', 'boom', $this->keptBackup())->isSuccess());
        $backup = $this->createMock(UpdateBackup::class);
        $backup->expects(self::never())->method('take');

        $this->migrator($backup)->migrate();

        self::assertSame(SchemaMigrator::SCHEMA_VERSION, (int) $this->db->querySingle('PRAGMA user_version'));
    }

    /**
     * A retry hands back the backup the failed run made and counted, so the retry keeps counting
     * it, and a step keeps the number the failed page showed for it from the announcement to the
     * last step.
     */
    public function testARetryKeepsCountingTheBackupTheFailedRunMade(): void
    {
        $total = SchemaMigrator::SCHEMA_VERSION - MigrationV81Fixture::VERSION + 1;
        self::assertTrue($this->state->markFailed(MigrationV81Fixture::VERSION, MigrationV81Fixture::VERSION, SchemaMigrator::SCHEMA_VERSION, 'a step', 'boom', $this->keptBackup(), true)->isSuccess());
        self::assertSame('Step 2 of ' . $total, $this->state->read()->stepLine());
        $backup = $this->createMock(UpdateBackup::class);
        $backup->expects(self::never())->method('take');
        $lines = [];
        $logger = self::createStub(LoggerInterface::class);
        $record = function () use (&$lines): void {
            $snapshot = $this->state->read();
            if ($snapshot->status === MigrationStatus::Running) {
                $lines[$snapshot->stepLine()] = true;
            }
        };
        foreach (['debug', 'verbose', 'info', 'notice', 'warning', 'log'] as $level) {
            $logger->method($level)->willReturnCallback($record);
        }
        $migrator = $this->migrator($backup, $logger);

        $migrator->announcePending($this->keptBackup());
        $announced = $this->state->read()->stepLine();
        $migrator->migrate();

        self::assertSame('Step 2 of ' . $total, $announced);
        self::assertNotSame([], $lines, 'The walk logs while it runs, which is where the test reads the line.');
        foreach (array_keys($lines) as $line) {
            self::assertStringEndsWith(' of ' . $total, (string) $line);
        }
        self::assertSame(SchemaMigrator::SCHEMA_VERSION, (int) $this->db->querySingle('PRAGMA user_version'));
    }

    /**
     * A backup made straight into the backup folder says so, however the folder's path is written
     * in a line: a Windows path with backslashes, and a folder name in a right-to-left script
     * between its direction marks.
     */
    public function testABackupMadeStraightIntoItsFolderSaysNoMoveIsLeft(): void
    {
        $backups = $this->tempDir . '/גיבויים';
        mkdir($backups);
        $logger = new SpyLogger();

        $made = $this->preUpdateBackup($backups, logger: $logger)->take($this->db, $this->tempDir . '/tabularr.db', MigrationV81Fixture::VERSION);

        self::assertTrue($made->isSuccess(), $made->getMessage());
        $lines = array_values(array_filter($logger->messagesAt(LogLevel::Info), static fn(string $line): bool => str_contains($line, 'Backed up the database before the update')));
        self::assertCount(1, $lines);
        self::assertStringNotContainsString('once the update finishes', $lines[0], 'The copy is in the backup folder already.');
    }

    /** A restore names the file it restored, which is the backup of what the update changes. */
    public function testAnUpdateAfterARestoreMakesNoCopyOfTheRestoredBackup(): void
    {
        $backup = $this->createMock(UpdateBackup::class);
        $backup->expects(self::never())->method('take');
        $migrator = $this->migrator($backup);
        $migrator->announcePending($this->keptBackup());

        $migrator->migrate();

        self::assertSame(SchemaMigrator::SCHEMA_VERSION, (int) $this->db->querySingle('PRAGMA user_version'));
    }

    /**
     * A restore from a gate page records the backup it restored, as the start that follows it
     * finds the record before it hands the update to its runner, so the update makes no copy of
     * the restored backup and counts its first try.
     */
    public function testAnUpdateAfterAGateRestoreMakesNoCopyOfTheRestoredBackup(): void
    {
        self::assertTrue($this->state->startFromRestoredBackup(MigrationV81Fixture::VERSION, SchemaMigrator::SCHEMA_VERSION, $this->keptBackup())->isSuccess());
        $backup = $this->createMock(UpdateBackup::class);
        $backup->expects(self::never())->method('take');

        $this->migrator($backup)->migrate();

        self::assertSame(SchemaMigrator::SCHEMA_VERSION, (int) $this->db->querySingle('PRAGMA user_version'));
    }

    /**
     * An update that was stopped before its first step, whose state names a backup that is no
     * longer on disk, backs the database up again, because otherwise it would change a database
     * that has no backup.
     */
    public function testAnUpdateWhoseBackupIsGoneBeforeItsFirstStepBacksUpAgain(): void
    {
        $gone = $this->tempDir . '/pre_update_gone.db.gz';
        self::assertTrue($this->state->markRunning(MigrationV81Fixture::VERSION, SchemaMigrator::SCHEMA_VERSION, 'a step', $gone)->isSuccess());
        $backup = $this->createMock(UpdateBackup::class);
        $backup->expects(self::once())->method('take')
            ->with(self::anything(), self::anything(), MigrationV81Fixture::VERSION)
            ->willReturnCallback(function (SqliteConnection $db): Result {
                self::assertSame(MigrationV81Fixture::VERSION, (int) $db->querySingle('PRAGMA user_version'), 'The backup is of the database before any step.');

                return Result::successWithString($this->keptBackup(), 'backed up', LogLevel::Debug);
            });

        $this->migrator($backup)->migrate();

        self::assertSame(SchemaMigrator::SCHEMA_VERSION, (int) $this->db->querySingle('PRAGMA user_version'));
    }

    /**
     * A database that a failed step left partly updated goes on without a second backup even when
     * the first is gone, because a copy of it now would not be a backup of what the update began with.
     */
    public function testAPartlyUpdatedDatabaseWhoseBackupIsGoneGoesOnWithoutASecondBackup(): void
    {
        self::assertTrue($this->state->markFailed(MigrationV81Fixture::VERSION - 1, MigrationV81Fixture::VERSION, SchemaMigrator::SCHEMA_VERSION, 'a step', 'boom', $this->tempDir . '/pre_update_gone.db.gz')->isSuccess());
        $backup = $this->createMock(UpdateBackup::class);
        $backup->expects(self::never())->method('take');

        $this->migrator($backup)->migrate();

        self::assertSame(SchemaMigrator::SCHEMA_VERSION, (int) $this->db->querySingle('PRAGMA user_version'));
    }

    /** A backup that was not made is tried again, because nothing was backed up. */
    public function testAnUpdateWhoseBackupWasNotMadeTriesTheBackupAgain(): void
    {
        self::assertTrue($this->state->markNotBackedUp(MigrationV81Fixture::VERSION, SchemaMigrator::SCHEMA_VERSION, SchemaMigrator::BACKUP_STEP_LABEL, 'full')->isSuccess());
        $backup = $this->createMock(UpdateBackup::class);
        $backup->expects(self::once())->method('take')->willReturn(Result::successWithString('/backups/pre_update.db', 'backed up', LogLevel::Debug));

        $this->migrator($backup)->migrate();

        self::assertSame(SchemaMigrator::SCHEMA_VERSION, (int) $this->db->querySingle('PRAGMA user_version'));
    }

    /**
     * The real backup lands in the backup folder on the database's disk, under a name that says
     * an update made it, and holds the database as it was before the update.
     */
    /**
     * The update waits only for the copy and its check, and the copy is compressed after the update
     * has finished, because compressing a large database kept Tabularr on its update page for 97 s
     * more. The copy holds the old schema either way.
     */
    public function testThePreUpdateBackupIsInTheBackupFolderAndHoldsTheOldSchema(): void
    {
        $backups = $this->tempDir . '/backups';
        mkdir($backups);
        $backup = $this->preUpdateBackup($backups);

        $this->migrator($backup)->migrate();

        self::assertSame(SchemaMigrator::SCHEMA_VERSION, (int) $this->db->querySingle('PRAGMA user_version'));
        $plainCopies = glob($backups . '/pre_update_*_from_v' . MigrationV81Fixture::VERSION . '_*.db') ?: [];
        self::assertCount(1, $plainCopies, 'The update compressed its backup before it went on: ' . implode(', ', glob($backups . '/*') ?: []));
        $copy = new SqliteConnection($plainCopies[0]);
        self::assertSame(MigrationV81Fixture::VERSION, (int) $copy->querySingle('PRAGMA user_version'));
        $copy->close();

        $compressed = $this->compression($backups)->compressWaiting();

        self::assertTrue($compressed->isSuccess(), $compressed->getMessage());
        self::assertSame(1, $compressed->getValue()->compressed);
        self::assertFileDoesNotExist($plainCopies[0]);
        $files = glob($backups . '/pre_update_*_from_v' . MigrationV81Fixture::VERSION . '_*.db' . GzipFile::SUFFIX) ?: [];
        self::assertCount(1, $files, 'One compressed backup in the backup folder: ' . implode(', ', glob($backups . '/*') ?: []));
        self::assertSame(0, $this->compression($backups)->compressWaiting()->getValue()->compressed, 'A compressed backup is compressed once.');
        $plain = $this->tempDir . '/inflated.db';
        self::assertTrue(GzipFile::decompress($files[0], $plain));
        $copy = new SqliteConnection($plain);
        self::assertSame(MigrationV81Fixture::VERSION, (int) $copy->querySingle('PRAGMA user_version'));
        $copy->close();
    }

    /**
     * The settings file goes back with the database: a released version refuses to install over a
     * config.json a newer version wrote, so the update keeps config.json as it was before the
     * update beside the backup of the database, under the same name, for a person who goes back.
     */
    public function testThePreUpdateBackupKeepsTheSettingsFileAsItWasBesideIt(): void
    {
        $backups = $this->tempDir . '/backups';
        mkdir($backups);
        $settings = "{\n    \"schema_version\": 4,\n    \"global_config\": {\"server_port\": 7676}\n}\n";
        file_put_contents($this->tempDir . '/config.json', $settings);

        $this->migrator($this->preUpdateBackup($backups))->migrate();

        $databases = glob($backups . '/pre_update_*_from_v' . MigrationV81Fixture::VERSION . '_*.db') ?: [];
        self::assertCount(1, $databases);
        $copy = substr($databases[0], 0, -strlen('.db')) . PreUpdateBackupName::SETTINGS_SUFFIX;
        self::assertFileExists($copy, 'Files in the backup folder: ' . implode(', ', glob($backups . '/*') ?: []));
        self::assertSame($settings, file_get_contents($copy));
        self::assertSame($copy, PreUpdateBackupName::settingsBeside($databases[0]));
        self::assertSame($copy, PreUpdateBackupName::settingsBeside($databases[0] . GzipFile::SUFFIX), 'The compressed backup names the same copy.');
    }

    /**
     * A copy that waits beside the database is left as it is until a list of the backups delivers
     * it to the backup folder, because that delivery holds no backup lock, and a compression of the
     * waiting copy while it was delivered left the plain copy and the archive of one backup listed
     * twice. Once delivered, it is compressed in the backup folder.
     */
    public function testAWaitingCopyIsCompressedOnlyOnceItIsInTheBackupFolder(): void
    {
        $backups = $this->tempDir . '/backups';
        mkdir($backups);
        $this->migrator($this->preUpdateBackup($backups))->migrate();
        $plainCopies = glob($backups . '/pre_update_*.db') ?: [];
        self::assertCount(1, $plainCopies);
        $waitingFolder = BackupWorkingFolder::besideDatabase($this->library->getDatabasePath());
        @mkdir($waitingFolder, 0777, true);
        $waiting = $waitingFolder . '/' . basename($plainCopies[0]);
        self::assertTrue(rename($plainCopies[0], $waiting));

        $whileWaiting = $this->compression($backups)->compressWaiting();

        self::assertTrue($whileWaiting->isSuccess(), 'The compression of the waiting copies did not run.');
        self::assertSame(0, $whileWaiting->getValue()->compressed, 'The waiting copy was compressed before it was delivered.');
        self::assertFileExists($waiting);
        self::assertFileDoesNotExist($waiting . GzipFile::SUFFIX);

        self::assertTrue(rename($waiting, $plainCopies[0]));
        self::assertSame(1, $this->compression($backups)->compressWaiting()->getValue()->compressed, 'The delivered copy is compressed.');
        self::assertFileExists($plainCopies[0] . GzipFile::SUFFIX);
    }

    /**
     * On throwaway data, where `skip_update_backup` and `development_mode` are both on in
     * config.json, an update makes no backup and finishes. It writes one line that says why, never
     * a warning, and the state the Updating the Database page reads says that no backup was made,
     * and counts no backup step.
     */
    public function testAnUpdateOnThrowawayDataMakesNoBackupAndFinishes(): void
    {
        $backups = $this->tempDir . '/backups';
        mkdir($backups);
        $logger = new SpyLogger();
        $migrator = $this->migrator($this->preUpdateBackup($backups, skip: true, development: true), $logger);

        $migrator->announcePending();
        $announced = $this->state->read();
        $migrator->migrate();

        self::assertTrue($announced->backupSkipped, 'The page says that no backup is made.');
        self::assertFalse($announced->backupStep, 'No backup step is counted.');
        self::assertTrue($announced->toArray()['backupSkipped']);
        self::assertSame(SchemaMigrator::SCHEMA_VERSION, (int) $this->db->querySingle('PRAGMA user_version'));
        self::assertSame([], glob($backups . '/*') ?: [], 'No backup is made.');
        self::assertSame([], $logger->messagesAt(LogLevel::Warning));
        $why = array_values(array_filter($logger->messagesAt(LogLevel::Info), static fn(string $line): bool => str_contains($line, 'skip_update_backup')));
        self::assertSame(['No backup was made before the update, because skip_update_backup and development_mode are both on in config.json.'], $why);
    }

    /**
     * `skip_update_backup` counts only while `development_mode` is on, so it can never cost a
     * person's install its backup, and with either one off the update backs up as before.
     */
    public function testAnUpdateBacksUpUnlessBothSkipAndDevelopmentModeAreOn(): void
    {
        foreach (['skip on, development mode off' => [true, false], 'skip off, development mode on' => [false, true]] as $case => [$skip, $development]) {
            $this->setUp();
            $backups = $this->tempDir . '/backups';
            mkdir($backups);
            $migrator = $this->migrator($this->preUpdateBackup($backups, skip: $skip, development: $development));

            $migrator->announcePending();
            $announced = $this->state->read();
            $migrator->migrate();

            self::assertFalse($announced->backupSkipped, $case);
            self::assertTrue($announced->backupStep, $case);
            self::assertSame(SchemaMigrator::SCHEMA_VERSION, (int) $this->db->querySingle('PRAGMA user_version'), $case);
            self::assertCount(1, glob($backups . '/pre_update_*_from_v' . MigrationV81Fixture::VERSION . '_*.db') ?: [], $case);
            $this->tearDown();
        }
        $this->setUp();
    }

    /** A disk without room for the copy stops the update before it changes anything, with the reason a person reads. */
    public function testThePreUpdateBackupOnAFullDiskStopsTheUpdate(): void
    {
        $backups = $this->tempDir . '/backups';
        mkdir($backups);
        $before = $this->shape();

        $migrator = $this->migrator($this->preUpdateBackup($backups, new BackupRoom(static fn(string $folder): float => 12_288.0)));
        $migrator->migrate();

        self::assertSame($before, $this->shape());
        $snapshot = $this->state->read();
        self::assertSame(MigrationStatus::NotBackedUp, $snapshot->status);
        self::assertStringStartsWith('The disk that holds the database is too full for its copy: it needs ', $snapshot->error);
        self::assertStringContainsString(', which has 12.00 KB free. The copy is made in ', $snapshot->error);
        self::assertSame([], glob($backups . '/*') ?: []);
    }

    /**
     * A try of the update that was killed while it copied the database leaves its half copy in
     * the working folder, as large as it had got. The next try removes it before it measures the
     * room, so a disk with room for one copy and not for two still gets the update.
     */
    public function testThePreUpdateBackupRemovesTheHalfCopyOfAStoppedTryBeforeItMeasuresTheRoom(): void
    {
        $backups = $this->tempDir . '/backups';
        mkdir($backups);
        $stopped = $this->halfCopyOfAStoppedTry();
        $room = new BackupRoom(static fn(string $folder): float => is_dir($stopped) ? 12_288.0 : 1.0e12);

        $this->migrator($this->preUpdateBackup($backups, $room))->migrate();

        self::assertSame('', $this->state->read()->error);
        self::assertSame(SchemaMigrator::SCHEMA_VERSION, (int) $this->db->querySingle('PRAGMA user_version'));
        self::assertDirectoryDoesNotExist($stopped);
        self::assertCount(1, glob($backups . '/pre_update_*.db') ?: []);
    }

    /** A backup that still runs in another process holds the lock, so its working copy is left alone. */
    public function testThePreUpdateBackupLeavesTheWorkingCopyOfABackupThatStillRuns(): void
    {
        $backups = $this->tempDir . '/backups';
        mkdir($backups);
        $running = $this->halfCopyOfAStoppedTry();
        mkdir($this->tempDir . '/runtime');
        $held = fopen($this->tempDir . '/runtime/' . BackupRunLock::FILE_NAME, 'c');
        self::assertIsResource($held);
        self::assertTrue(flock($held, LOCK_SH));

        try {
            $this->migrator($this->preUpdateBackup($backups))->migrate();
        } finally {
            flock($held, LOCK_UN);
            fclose($held);
        }

        self::assertSame(SchemaMigrator::SCHEMA_VERSION, (int) $this->db->querySingle('PRAGMA user_version'));
        self::assertFileExists($running . '/pre_update_half.db');
    }

    /** The run folder a killed backup leaves in the working folder beside the database, with its half copy. */
    private function halfCopyOfAStoppedTry(): string
    {
        $run = BackupWorkingFolder::besideDatabase($this->library->getDatabasePath()) . '/0a1b2c3d4e5f';
        mkdir($run, 0700, true);
        file_put_contents($run . '/pre_update_half.db', str_repeat('x', 4096));

        return $run;
    }

    /** A backup file that is on disk, as the one an earlier run of the update made. */
    private function keptBackup(): string
    {
        $path = $this->tempDir . '/pre_update_kept.db.gz';
        file_put_contents($path, 'a backup');

        return $path;
    }

    private function preUpdateBackup(string $backups, ?BackupRoom $room = null, bool $skip = false, bool $development = false, ?LoggerInterface $logger = null): PreUpdateBackup
    {
        $logger ??= self::createStub(LoggerInterface::class);

        return new PreUpdateBackup(
            $this->waitingCopy($backups, $room),
            BackupRunLock::in($this->tempDir . '/runtime'),
            $this->config($backups, ['skip_update_backup' => $skip, 'development_mode' => $development]),
            $logger,
        );
    }

    private function compression(string $backups): PreUpdateBackupCompression
    {
        return new PreUpdateBackupCompression(
            $this->config($backups),
            BackupRunLock::in($this->tempDir . '/runtime'),
            self::createStub(LoggerInterface::class),
        );
    }

    private function waitingCopy(string $backups, ?BackupRoom $room = null): WaitingCopy
    {
        $logger = self::createStub(LoggerInterface::class);

        return new WaitingCopy($this->config($backups), new SqliteIntegrityCheck(new SqliteRunnerFactory(), $logger), new SqliteRunnerFactory(), $logger, room: $room ?? new BackupRoom());
    }

    /** @param array<string, bool> $fileSettings */
    private function config(string $backups, array $fileSettings = []): Config
    {
        $config = self::createStub(Config::class);
        $config->method('getDbBackupDir')->willReturn($backups);
        $config->method('getConfigJsonPath')->willReturn($this->tempDir . '/config.json');
        $config->method('fileSettingBool')->willReturnCallback(static fn(string $key): bool => $fileSettings[$key] ?? false);

        return $config;
    }

    /** Every schema row and the header, which a step or the walk's own tables would change. */
    private function shape(): string
    {
        $rows = [];
        $query = $this->db->query("SELECT type, name, sql FROM sqlite_master ORDER BY type, name");
        self::assertNotFalse($query);
        while ($row = $query->fetchArray(SQLITE3_ASSOC)) {
            $rows[] = implode('|', array_map(static fn(mixed $v): string => Cast::toString($v), $row));
        }
        $query->finalize();

        return Cast::toInt($this->db->querySingle('PRAGMA user_version')) . "\n" . implode("\n", $rows);
    }

    private function migrator(UpdateBackup $backup, ?LoggerInterface $logger = null): SchemaMigrator
    {
        $runtimeDatabase = self::createStub(RuntimeDatabase::class);
        $runtimeDatabase->method('ensureAttached')->willReturn(Result::success('attached.', LogLevel::Debug)->withCategory('RuntimeDatabase'));
        $cacheSchema = self::createStub(CacheSchema::class);
        $cacheSchema->method('ensure')->willReturn(Result::success('ensured.', LogLevel::Debug)->withCategory('CacheSchema'));

        return new SchemaMigrator(
            new \App\Core\Utils\SystemMonotonicClock(),
            $this->library,
            $logger ?? self::createStub(LoggerInterface::class),
            $runtimeDatabase,
            $cacheSchema,
            $this->state,
            MigrationStates::temporaryLock(),
            $backup,
        );
    }
}
