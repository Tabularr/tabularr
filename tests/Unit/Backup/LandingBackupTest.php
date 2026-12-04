<?php

declare(strict_types=1);

namespace Tests\Unit\Backup;

use App\Backup\BackupRunLock;
use App\Backup\LandingBackup;
use App\Backup\WaitingCopy;
use App\Config\Config;
use App\Core\Database\DatabaseFileInspector;
use App\Core\Database\OutgoingBackup;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteIntegrityCheck;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\GzipFile;
use PHPUnit\Framework\TestCase;
use Tests\Support\Database\DatabaseFileFixtures;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** The backup of the outgoing database at the start a waiting restore lands. */
final class LandingBackupTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $database;
    private string $backups;
    private string $configPath;

    protected function setUp(): void
    {
        $root = $this->createTemporaryDirectory('landing-backup');
        $this->database = $root . '/live.db';
        $this->backups = $root . '/backups';
        $this->configPath = $root . '/config.json';
        file_put_contents($this->configPath, '{"libraries":["current"]}');
    }

    public function testTheBackupHoldsTheLastCommittedRowAndTheCurrentSettings(): void
    {
        $this->outgoing();

        $taken = $this->take();

        self::assertFalse($taken->keepsDatabase);
        // It waits beside the database, whole, for the app to move it into the backup folder.
        self::assertSame([$taken->path], glob(\App\Backup\BackupWorkingFolder::besideDatabase($this->database) . '/*'));
        self::assertDirectoryDoesNotExist($this->backups);
        self::assertMatchesRegularExpression('~/pre_restore_[^/]+_\d{8}_\d{6}\.db\.gz$~', $taken->path);
        $copy = dirname($this->database) . '/copy.db';
        self::assertTrue(GzipFile::decompress($taken->path, $copy));
        self::assertSame('committed in the wal', $this->read($copy, 'SELECT value FROM marker'));
        self::assertSame('{"libraries":["current"]}', $this->read($copy, 'SELECT config_json FROM system_backups ORDER BY id DESC LIMIT 1'));
        self::assertSame(basename($taken->path, '.db.gz'), $this->read($copy, 'SELECT backup_name FROM system_backups ORDER BY id DESC LIMIT 1'));
        self::assertSame(basename($taken->path, '.db.gz'), $taken->name());
        self::assertSame('committed in the wal', $this->read($this->database, 'SELECT value FROM marker'));
    }

    public function testASettingThatTurnsCompressionOffKeepsThePlainFile(): void
    {
        $this->outgoing(['backups.compress' => '0']);

        self::assertStringEndsWith('.db', $this->take()->path);
    }

    public function testTheSettingThatTurnsTheBackupOffTakesNone(): void
    {
        $this->outgoing(['backups.auto_backup_before_restore' => '0']);

        $taken = $this->take();

        self::assertSame(['', false], [$taken->path, $taken->keepsDatabase]);
        self::assertDirectoryDoesNotExist($this->backups);
    }

    /** A restore does not land under another process, whatever the platform's renames allow. */
    public function testADatabaseAnotherConnectionHoldsMakesTheRestoreWait(): void
    {
        $this->outgoing();
        $other = new SqliteConnection($this->database);
        $other->exec('PRAGMA journal_mode = WAL');
        $other->querySingle('SELECT value FROM marker');

        $refused = $this->landing()->take($this->database);

        self::assertTrue($refused->isFailure());
        self::assertSame('Another process has the database open.', $refused->getMessage());
        self::assertDirectoryDoesNotExist($this->backups);
        $other->close();
        self::assertTrue($this->landing()->take($this->database)->isSuccess());
    }

    public function testAWorkingFolderThatCannotBeMadeMakesTheRestoreWait(): void
    {
        $this->outgoing();
        file_put_contents(\App\Backup\BackupWorkingFolder::besideDatabase($this->database), 'a file is in the way');

        $refused = $this->landing()->take($this->database);

        self::assertTrue($refused->isFailure());
        self::assertStringContainsString('could not be backed up before the restore', $refused->getMessage());
    }

    /**
     * A disk with less free space than the copy makes the restore wait, and says which disk, how
     * much the copy needs, and how much there is, before any byte of the copy is written.
     */
    public function testADiskWithoutRoomForTheCopyMakesTheRestoreWait(): void
    {
        $this->outgoing();
        $room = new \App\Backup\BackupRoom(static fn(string $folder): float => 1000.0);

        $refused = $this->landing($room)->take($this->database);

        self::assertTrue($refused->isFailure());
        self::assertMatchesRegularExpression(
            '~^The database could not be backed up before the restore, because the disk that holds the database is too full '
            . 'for its copy: it needs [0-9.,]+ [KMG]?B free on .+, which has 1,000 B free\.$~',
            $refused->getMessage(),
        );
        self::assertSame([], glob(\App\Backup\BackupWorkingFolder::besideDatabase($this->database) . '/*') ?: []);
        self::assertSame('committed in the wal', $this->read($this->database, 'SELECT value FROM marker'));
    }

    /**
     * A backup that was killed leaves its half copy in the working folder, and the backup before
     * a restore removes it before it measures the room, so the restore does not wait for space
     * that Tabularr's own stopped copy holds.
     */
    public function testTheHalfCopyOfAStoppedBackupIsRemovedBeforeTheRoomIsMeasured(): void
    {
        $this->outgoing();
        $stopped = \App\Backup\BackupWorkingFolder::besideDatabase($this->database) . '/0a1b2c3d4e5f';
        mkdir($stopped, 0700, true);
        file_put_contents($stopped . '/backup_half.db', str_repeat('x', 4096));
        $room = new \App\Backup\BackupRoom(static fn(string $folder): float => is_dir($stopped) ? 1000.0 : 1.0e12);

        $taken = $this->landing($room)->take($this->database);

        self::assertTrue($taken->isSuccess(), $taken->getMessage());
        self::assertDirectoryDoesNotExist($stopped);
        self::assertFileExists($taken->getValue()->path);
    }

    public function testADatabaseSqliteRefusesIsKeptAsAFile(): void
    {
        DatabaseFileFixtures::garbage($this->database);

        $taken = $this->take();

        self::assertSame(['', true], [$taken->path, $taken->keepsDatabase]);
    }

    /** The damage is in a page, which only the copy reads. Nothing of the copy stays. */
    public function testADatabaseThatCannotBeCopiedIsKeptAsAFile(): void
    {
        $this->outgoing([], wal: false);
        $db = new SqliteConnection($this->database);
        $db->exec('CREATE TABLE filler (value TEXT)');
        $db->exec('BEGIN');
        for ($row = 0; $row < 400; $row++) {
            $db->exec("INSERT INTO filler VALUES (hex(randomblob(400)))");
        }
        $db->exec('COMMIT');
        $db->close();
        $handle = fopen($this->database, 'r+b');
        self::assertIsResource($handle);
        fseek($handle, 4096 * 12);
        fwrite($handle, str_repeat("\xFF", 4096 * 8));
        fclose($handle);

        $taken = $this->take();

        self::assertSame(['', true], [$taken->path, $taken->keepsDatabase]);
        self::assertSame([], glob($this->backups . '/*') ?: []);
    }

    public function testNoDatabaseNeedsNoBackup(): void
    {
        $taken = $this->take();
        self::assertSame(['', false], [$taken->path, $taken->keepsDatabase]);

        DatabaseFileFixtures::headerOnly($this->database);
        self::assertFalse($this->take()->keepsDatabase);
    }

    private function take(): OutgoingBackup
    {
        $taken = $this->landing()->take($this->database);
        self::assertTrue($taken->isSuccess(), $taken->getMessage());

        return $taken->getValue();
    }

    private function landing(?\App\Backup\BackupRoom $room = null): LandingBackup
    {
        $logger = self::createStub(LoggerInterface::class);
        $config = self::createStub(Config::class);
        $config->method('getDbBackupDir')->willReturn($this->backups);
        $config->method('getConfigJsonPath')->willReturn($this->configPath);

        return new LandingBackup(new DatabaseFileInspector($logger), $logger, BackupRunLock::in(dirname($this->database) . '/runtime'), new WaitingCopy($config, new SqliteIntegrityCheck(new SqliteRunnerFactory(), $logger), new SqliteRunnerFactory(), $logger, room: $room ?? new \App\Backup\BackupRoom()));
    }

    /**
     * A database as the app leaves it, with its last row in the `-wal` unless told otherwise.
     *
     * @param array<string, string> $settings
     */
    private function outgoing(array $settings = [], bool $wal = true): void
    {
        $source = $this->database . '.source';
        $db = new SqliteConnection($source);
        $db->exec('CREATE TABLE marker (value TEXT)');
        $db->exec("INSERT INTO marker VALUES ('original')");
        $db->exec('CREATE TABLE app_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT)');
        $db->exec("CREATE TABLE system_backups (id INTEGER PRIMARY KEY AUTOINCREMENT, backup_name TEXT NOT NULL, backup_path TEXT NOT NULL, backup_size_bytes INTEGER NOT NULL DEFAULT 0, status TEXT NOT NULL DEFAULT 'created', metadata_json TEXT, config_source_path TEXT, config_json TEXT, config_settings_json TEXT, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)");
        $db->exec("INSERT INTO system_backups (backup_name, backup_path, config_json) VALUES ('older', '/older.db', '{\"libraries\":[\"older\"]}')");
        foreach ($settings as $key => $value) {
            $insert = $db->prepare('INSERT INTO app_settings VALUES (:key, :value)');
            self::assertNotFalse($insert);
            $insert->bindValue(':key', $key, SQLITE3_TEXT);
            $insert->bindValue(':value', $value, SQLITE3_TEXT);
            $insert->execute();
            $insert->close();
        }
        if ($wal) {
            $db->exec('PRAGMA journal_mode = WAL');
            $db->exec('PRAGMA wal_autocheckpoint = 0');
        }
        $db->exec("UPDATE marker SET value = 'committed in the wal'");
        copy($source, $this->database);
        if ($wal) {
            copy($source . '-wal', $this->database . '-wal');
        }
        $db->close();
        unlink($source);
    }

    private function read(string $path, string $sql): mixed
    {
        $db = new SqliteConnection($path, SQLITE3_OPEN_READONLY);
        try {
            return $db->querySingle($sql);
        } finally {
            $db->close();
        }
    }
}
