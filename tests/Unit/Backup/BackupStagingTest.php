<?php

declare(strict_types=1);

namespace Tests\Unit\Backup;

use App\Backup\BackupRoom;
use App\Backup\BackupStaging;
use App\Config\SettingsRegistry;
use App\Core\Database\SqliteConnection;
use App\Core\Files\PrivateDataFile;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Utils\GzipFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class BackupStagingTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = $this->createTemporaryDirectory('backup-staging');
    }

    /** @return iterable<string, array{bool}> */
    public static function shapes(): iterable
    {
        yield 'a compressed backup' => [true];
        yield 'a plain backup' => [false];
    }

    /**
     * A restore copies the backup beside the database before anything else, so a disk without
     * room for that copy is the reason the restore stops, and the person reads that the disk is
     * full and that nothing was changed, rather than that the backup could not be expanded.
     */
    #[DataProvider('shapes')]
    public function testARestoreWhoseDiskHasNoRoomForTheCopySaysTheDiskIsFull(bool $compressed): void
    {
        $backup = $this->backupFile($compressed);
        $staging = $this->dir . '/tabularr.db.restore-staging';
        $staged = new BackupStaging(self::createStub(LoggerInterface::class), new PrivateDataFile(), room: new BackupRoom(static fn(string $folder): float => 12_288.0));

        $result = $staged->materialiseSource($backup, $staging);

        self::assertTrue($result->isFailure());
        self::assertStringStartsWith(basename($backup) . ' was not restored, because the disk that holds the database is full.', $result->getMessage());
        self::assertStringContainsString(' has 12.00 KB free. Nothing was changed. Free up space on that disk and restore again.', $result->getMessage());
        self::assertFileDoesNotExist($staging);
    }

    /** The control: a disk with room stages the backup. */
    #[DataProvider('shapes')]
    public function testARestoreWhoseDiskHasRoomStagesTheBackup(bool $compressed): void
    {
        $backup = $this->backupFile($compressed);
        $staging = $this->dir . '/tabularr.db.restore-staging';
        $staged = new BackupStaging(self::createStub(LoggerInterface::class), new PrivateDataFile(), room: new BackupRoom(static fn(string $folder): float => 1e12));

        self::assertTrue($staged->materialiseSource($backup, $staging)->isSuccess());
        self::assertFileExists($staging);
    }

    /**
     * A restore cannot leave out one row, so a backup that holds a path with a NUL byte, which no
     * file name can hold, is refused whole before it is swapped in, and the refusal names where the
     * paths are. A JSON column counts the byte as JSON writes it, `\u0000`.
     */
    public function testABackupWithAPathThatHoldsANulByteIsRefused(): void
    {
        $staging = $this->stagedDatabase(["/media/a\0b.mkv", '/media/c.mkv'], '{"folder":"/m\u0000"}');
        $staged = new BackupStaging(self::createStub(LoggerInterface::class), new PrivateDataFile());

        $refusal = $staged->contentRefusal($this->dir . '/backup_v0.1.0_20261204_120000.db', $staging);

        self::assertNotNull($refusal);
        self::assertTrue($refusal->isFailure());
        self::assertSame(LogLevel::Warning, $refusal->getLogLevel());
        self::assertSame(
            'backup_v0.1.0_20261204_120000.db holds 2 paths or settings with a NUL byte, which no file name can hold: 1 in media_files.file_path and 1 in app_settings.setting_value.'
            . ' It was not restored, so choose another backup. Nothing was changed.',
            $refusal->getMessage(),
        );
    }

    /** @return iterable<string, array{string, string, string, string}> */
    public static function pathsOutsideTheMoveColumns(): iterable
    {
        // The libraries a restore writes into config.json come from the backup's settings snapshot.
        yield 'a library in the settings snapshot' => ['system_backups', 'config_json', '{"libraries":[{"path":"/media/tv\u0000x"}]}', 'system_backups.config_json'];
        yield 'the paths of a queued job' => ['jobs', 'target_paths_json', '["/media/a\u0000.mkv"]', 'jobs.target_paths_json'];
        yield 'the path mappings of a token' => ['api_tokens', 'path_mappings_json', '[{"from":"/data\u0000","to":"/media"}]', 'api_tokens.path_mappings_json'];
        yield 'a script task\'s file' => ['script_tasks', 'file_name', "clean\0.sh", 'script_tasks.file_name'];
        yield 'a backup\'s own file' => ['system_backups', 'backup_path', "/backups/b\0.db", 'system_backups.backup_path'];
        yield 'a held path lock' => ['job_path_locks', 'path', "/media/a\0", 'job_path_locks.path'];
    }

    /**
     * The check reads every column of tabularr.db that holds a path or a file name, and the
     * settings snapshot a restore applies, not only the columns a library move rewrites, because a
     * restore takes the whole database in and the path then reaches the disk, a script, or
     * config.json from any of them.
     */
    #[DataProvider('pathsOutsideTheMoveColumns')]
    public function testABackupWithANulByteInAnyPathColumnIsRefused(string $table, string $column, string $value, string $named): void
    {
        $staging = $this->stagedDatabase(['/media/c.mkv'], '{"folder":"/m"}');
        $db = new SqliteConnection($staging);
        $db->exec(sprintf('CREATE TABLE "%s" (id INTEGER PRIMARY KEY, "%s" TEXT)', $table, $column));
        $statement = $db->prepare(sprintf('INSERT INTO "%s" ("%s") VALUES (:value)', $table, $column));
        self::assertNotFalse($statement);
        $statement->bindValue(':value', $value, SQLITE3_TEXT);
        self::assertNotFalse($statement->execute());
        $db->close();
        $staged = new BackupStaging(self::createStub(LoggerInterface::class), new PrivateDataFile());

        $refusal = $staged->contentRefusal($this->dir . '/backup_v0.1.0_20261204_120000.db', $staging);

        self::assertNotNull($refusal, 'A backup with a NUL byte in ' . $named . ' was let in.');
        self::assertStringContainsString('1 in ' . $named . '.', $refusal->getMessage());
    }

    /**
     * Each value is the JSON text itself, written in PHP's single quotes, where two backslashes
     * stand for one.
     *
     * @return iterable<string, array{string, bool}>
     */
    public static function backslashesBeforeTheEscape(): iterable
    {
        yield 'the escape alone' => ['{"folder":"/m\\u0000"}', true];
        yield 'a literal backslash, then the text u0000' => ['{"folder":"/m\\\\u0000"}', false];
        yield 'a literal backslash, then the escape' => ['{"folder":"/m\\\\\\u0000"}', true];
        yield 'two literal backslashes, then the text u0000' => ['{"folder":"/m\\\\\\\\u0000"}', false];
        yield 'the text u0000 in a key after a literal backslash' => ['{"a\\\\u0000b":"/m"}', false];
        yield 'the text first, then the escape later in the value' => ['{"a":"\\\\u0000","b":"/m\\u0000"}', true];
    }

    /**
     * A JSON column holds the byte as the escape `\u0000`, whose backslash starts an escape only
     * when an even number of backslashes stands before it. A path with a literal backslash followed
     * by the text u0000 is written by JSON as `\u0000`, holds no NUL byte, and is restored.
     */
    #[DataProvider('backslashesBeforeTheEscape')]
    public function testAJsonColumnIsRefusedOnlyForTheEscapeOfANulByte(string $json, bool $refused): void
    {
        $staging = $this->stagedDatabase(['/media/c.mkv'], $json);
        $staged = new BackupStaging(self::createStub(LoggerInterface::class), new PrivateDataFile());

        $refusal = $staged->contentRefusal($this->dir . '/backup_v0.1.0_20261204_120000.db', $staging);

        if ($refused) {
            self::assertNotNull($refusal, 'The JSON ' . $json . ' holds a NUL byte and was let in.');
            self::assertStringContainsString('1 in app_settings.setting_value.', $refusal->getMessage());
        } else {
            self::assertNull($refusal, 'The JSON ' . $json . ' holds no NUL byte and was refused.');
        }
    }

    /** The control: the same backup without the byte may be restored. */
    public function testABackupWithNoNulByteIsNotRefused(): void
    {
        $staging = $this->stagedDatabase(['/media/a.mkv', '/media/c.mkv'], '{"folder":"/m"}');
        $staged = new BackupStaging(self::createStub(LoggerInterface::class), new PrivateDataFile());

        self::assertNull($staged->contentRefusal($this->dir . '/backup_v0.1.0_20261204_120000.db', $staging));
    }

    /**
     * A staged copy that holds the tables the restore asks about, at a schema version, with the
     * file paths and the one setting given, bound as text so a NUL byte is stored as it is.
     *
     * @param list<string> $paths
     */
    private function stagedDatabase(array $paths, string $setting): string
    {
        $path = $this->dir . '/tabularr.db.restore-staging';
        $db = new SqliteConnection($path);
        $db->exec('CREATE TABLE media_files (id INTEGER PRIMARY KEY, file_path TEXT)');
        $db->exec('CREATE TABLE app_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT)');
        $db->exec('PRAGMA user_version = 300');
        foreach ($paths as $filePath) {
            $statement = $db->prepare('INSERT INTO media_files (file_path) VALUES (:path)');
            self::assertNotFalse($statement);
            $statement->bindValue(':path', $filePath, SQLITE3_TEXT);
            self::assertNotFalse($statement->execute());
        }
        $statement = $db->prepare("INSERT INTO app_settings (setting_key, setting_value) VALUES ('ui.folder', :value)");
        self::assertNotFalse($statement);
        $statement->bindValue(':value', $setting, SQLITE3_TEXT);
        self::assertNotFalse($statement->execute());
        $db->close();

        return $path;
    }

    private function backupFile(bool $compressed): string
    {
        $path = $this->dir . '/backup_v0.1.0_20261127_120000.db';
        $db = new SqliteConnection($path);
        $db->exec('CREATE TABLE media_files (id INTEGER PRIMARY KEY, file_path TEXT)');
        $db->exec("WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < 2000) INSERT INTO media_files (file_path) SELECT printf('/media/%d.mkv', i) FROM n");
        $db->close();
        if (!$compressed) {
            return $path;
        }
        self::assertTrue(GzipFile::compress($path, $path . GzipFile::SUFFIX, SettingsRegistry::ARCHIVE_COMPRESSION_LEVEL));
        unlink($path);

        return $path . GzipFile::SUFFIX;
    }
}
