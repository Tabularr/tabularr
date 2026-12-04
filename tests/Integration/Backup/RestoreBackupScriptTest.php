<?php

declare(strict_types=1);

namespace Tests\Integration\Backup;

use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\NewDatabaseConsent;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteFileSwap;
use App\Core\Process\ProcessEnvironment;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Database\DatabaseFileFixtures;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A command stops at a database it cannot use, and bin/restore-backup.php brings the install back.
 *
 * Each step is a real process on a scratch data root, because the refusal and the repair both
 * happen in Bootstrap before any container service exists.
 */
final class RestoreBackupScriptTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $dataRoot;
    private string $databasePath;

    protected function setUp(): void
    {
        $this->dataRoot = $this->createTemporaryDirectory('restore-script');
        mkdir($this->dataRoot . '/databases');
        $this->databasePath = $this->dataRoot . '/databases/tabularr.db';
        $this->writeConfig([]);
    }

    public function testADamagedDatabaseStopsACommandAndARestoreBringsItBack(): void
    {
        [$built] = $this->runScript('bin/run.php', '--list');
        self::assertSame(0, $built, 'A first start builds the database.');
        if (!is_dir($this->dataRoot . '/backups')) {
            mkdir($this->dataRoot . '/backups');
        }
        foreach (['', '-wal'] as $suffix) {
            if (is_file($this->databasePath . $suffix)) {
                copy($this->databasePath . $suffix, $this->dataRoot . '/backups/backup_good.db' . $suffix);
            }
        }
        $this->damagePageOne();

        [$refused, $refusal] = $this->runScript('bin/run.php', '--list');
        self::assertSame(1, $refused, $refusal);
        self::assertStringContainsString('The database file is damaged', $refusal);
        self::assertStringContainsString('run bin/restore-backup.php', $refusal);

        [$listed, $listing] = $this->runScript('bin/restore-backup.php', '--list');
        self::assertSame(0, $listed, $listing);
        self::assertStringContainsString('The database file is damaged', $listing);
        self::assertStringContainsString('backup_good.db', $listing);

        [$restored, $report] = $this->runScript('bin/restore-backup.php', '--backup=backup_good.db');
        self::assertSame(0, $restored, $report);
        self::assertStringContainsString('Restored backup_good.db. The previous file is kept at ', $report);
        self::assertStringContainsString('Open Tabularr or start it again. If Tabularr is running, it picks up the change on its next page load.', $report);
        $kept = array_filter(
            glob($this->databasePath . SqliteFileSwap::SET_ASIDE_INFIX . '*') ?: [],
            static fn(string $path): bool => !str_ends_with($path, '-wal') && !str_ends_with($path, '-shm'),
        );
        self::assertCount(1, $kept);

        [$after, $output] = $this->runScript('bin/run.php', '--list');
        self::assertSame(0, $after, $output);
    }

    /** A database is never built over a used install unasked, and Start New Database still works. */
    public function testALostDatabaseWithNoLibrariesAndNoRecordStops(): void
    {
        [$built, $first] = $this->runScript('bin/run.php', '--list');
        self::assertSame(0, $built, $first);
        foreach (['', '-wal', '-shm'] as $suffix) {
            if (is_file($this->databasePath . $suffix)) {
                unlink($this->databasePath . $suffix);
            }
        }

        [$withRecord, $refusal] = $this->runScript('bin/run.php', '--list');
        self::assertSame(1, $withRecord, 'config.json lists no libraries, and the record says a database was here. ' . $refusal);
        unlink($this->dataRoot . '/runtime/database-opened');
        [$withoutRecord, $refusal] = $this->runScript('bin/run.php', '--list');
        self::assertSame(1, $withoutRecord, 'runtime.db holds tables. ' . $refusal);
        self::assertFileDoesNotExist($this->databasePath);

        [$chosen, $report] = $this->runScript('bin/restore-backup.php', '--new-database');
        self::assertSame(0, $chosen, $report);
        [$rebuilt, $output] = $this->runScript('bin/run.php', '--list');
        self::assertSame(0, $rebuilt, $output);
        self::assertFileExists($this->databasePath);
    }

    public function testALostDatabaseWithLibrariesStopsUntilANewOneIsChosen(): void
    {
        $this->writeConfig([['id' => 'movies', 'name' => 'Movies', 'paths' => []]]);
        [$built, $firstStart] = $this->runScript('bin/run.php', '--list');
        self::assertSame(0, $built, 'A first start with libraries in config.json builds its database. ' . $firstStart);
        foreach (['', '-wal', '-shm'] as $suffix) {
            if (is_file($this->databasePath . $suffix)) {
                unlink($this->databasePath . $suffix);
            }
        }

        [$refused, $refusal] = $this->runScript('bin/run.php', '--list');
        self::assertSame(1, $refused, $refusal);
        self::assertStringContainsString('The database file is missing', $refusal);
        self::assertFileDoesNotExist($this->databasePath);

        [$chosen, $report] = $this->runScript('bin/restore-backup.php', '--new-database');
        self::assertSame(0, $chosen, $report);
        self::assertStringContainsString('Started a new database. There was no database file to keep.', $report);
        self::assertStringNotContainsString('Sign-in is turned on', $report);

        [$after, $output] = $this->runScript('bin/run.php', '--list');
        self::assertSame(0, $after, $output);
        self::assertFileExists($this->databasePath);
        self::assertFileDoesNotExist($this->dataRoot . '/runtime/' . NewDatabaseConsent::FILE_NAME, 'The consent ends once the database opens.');
    }

    /** @return iterable<string, array{\Closure(string): mixed, string}> */
    public static function databases(): iterable
    {
        yield 'missing' => [static fn(string $path) => unlink($path), 'The database file is missing'];
        yield 'no bytes' => [static fn(string $path) => file_put_contents($path, ''), 'The database file is empty'];
        yield 'no tables' => [static function (string $path): void {
            unlink($path);
            DatabaseFileFixtures::headerOnly($path);
        }, 'The database file is empty'];
        yield 'not a database' => [static fn(string $path) => DatabaseFileFixtures::garbage($path), 'is not a SQLite database'];
        yield 'too new' => [static fn(string $path) => self::setSchemaVersion($path, 99999), 'A newer release of Tabularr made the database'];
        yield 'older' => [static fn(string $path) => self::setSchemaVersion($path, SchemaMigrator::SCHEMA_VERSION - 1), 'The database opens normally'];
        yield 'too old' => [static fn(string $path) => self::setSchemaVersion($path, 3), 'too old for this release'];
        yield 'sound' => [static fn(string $path) => null, 'The database opens normally'];
        yield 'runtime.db damaged' => [static fn(string $path) => DatabaseFileFixtures::garbage(dirname($path) . '/runtime.db'), 'The database opens normally'];
        yield 'a restore parked' => [static function (string $path): void {
            copy($path, SqliteFileSwap::pendingPath($path));
            unlink($path);
        }, 'A restore waits for the next start'];
    }

    /**
     * Looking at the backups, asking for help, and every choice that is refused leave the
     * databases as they are, so the next start still finds what was wrong.
     *
     * @param \Closure(string): mixed $break
     */
    #[DataProvider('databases')]
    public function testLookingAndARefusedChoiceWriteNothingToTheDatabases(\Closure $break, string $expected): void
    {
        $this->writeConfig([['id' => 'movies', 'name' => 'Movies', 'paths' => []]]);
        [$built, $firstStart] = $this->runScript('bin/run.php', '--list');
        self::assertSame(0, $built, $firstStart);
        self::assertFileDoesNotExist($this->databasePath . '-wal', 'The first start closed its database.');
        $break($this->databasePath);
        $before = $this->databaseFiles();

        [$listed, $listing] = $this->runScript('bin/restore-backup.php', '--list');

        self::assertSame(0, $listed, $listing);
        self::assertStringContainsString($expected, $listing);
        self::assertStringContainsString('No backups were found in ', $listing);
        self::assertStringNotContainsString('runtime.events', $listing);
        self::assertSame($before, $this->databaseFiles());

        foreach ([['--help'], ['--backup=none.db'], ['--backup='], ['--list', '--new-database'], ['--list', '--bogus'], ['--bogus']] as $arguments) {
            $this->runScript('bin/restore-backup.php', ...$arguments);
            self::assertSame($before, $this->databaseFiles(), implode(' ', $arguments));
        }
    }

    public function testAParkedRestoreIsWhatTheNextStartPutsInPlace(): void
    {
        $this->runScript('bin/run.php', '--list');
        rename($this->databasePath, SqliteFileSwap::pendingPath($this->databasePath));

        [, $listing] = $this->runScript('bin/restore-backup.php', '--list');

        self::assertStringContainsString('A restore waits for the next start', $listing);
        self::assertStringNotContainsString('builds a new one', $listing);
    }

    public function testAnInterruptedSwapIsLeftToTheNextStart(): void
    {
        $this->writeConfig([['id' => 'movies', 'name' => 'Movies', 'paths' => []]]);
        $this->runScript('bin/run.php', '--list');
        rename($this->databasePath, SqliteFileSwap::pendingPath($this->databasePath));
        file_put_contents(SqliteFileSwap::journalPath($this->databasePath), '{}');
        $before = $this->databaseFiles();

        [, $listing] = $this->runScript('bin/restore-backup.php', '--list');
        self::assertStringContainsString('A restore was interrupted while it was put in place.', $listing);
        foreach (['--new-database', '--backup=any.db'] as $choice) {
            [$code, $output] = $this->runScript('bin/restore-backup.php', $choice);
            self::assertSame(1, $code, $output);
            self::assertStringContainsString('so nothing was changed. Start Tabularr', $output);
        }

        self::assertSame($before, $this->databaseFiles());
    }

    public function testAStartAfterLookingAtALostDatabaseStillStops(): void
    {
        $this->writeConfig([['id' => 'movies', 'name' => 'Movies', 'paths' => []]]);
        $this->runScript('bin/run.php', '--list');
        unlink($this->databasePath);

        $this->runScript('bin/restore-backup.php', '--list');
        [$refused, $refusal] = $this->runScript('bin/run.php', '--list');

        self::assertSame(1, $refused, $refusal);
        self::assertStringContainsString('The database file is missing', $refusal);
        self::assertFileDoesNotExist($this->databasePath);
    }

    public function testStartingNewLeavesTheBuildToTheNextStart(): void
    {
        $this->writeConfig([['id' => 'movies', 'name' => 'Movies', 'paths' => []]]);
        $this->runScript('bin/run.php', '--list');
        unlink($this->databasePath);

        [$chosen, $report] = $this->runScript('bin/restore-backup.php', '--new-database');

        self::assertSame(0, $chosen, $report);
        self::assertFileDoesNotExist($this->databasePath, 'The choice is saved, and the next start builds the file.');
        [$after, $output] = $this->runScript('bin/run.php', '--list');
        self::assertSame(0, $after, $output);
        self::assertFileExists($this->databasePath);
        self::assertFileDoesNotExist($this->dataRoot . '/runtime/' . NewDatabaseConsent::FILE_NAME, 'The start that builds the database uses the choice up.');
    }

    public function testTheScriptChangesNothingWhileTheDatabaseOpens(): void
    {
        $this->runScript('bin/run.php', '--list');

        [$code, $output] = $this->runScript('bin/restore-backup.php', '--new-database');

        self::assertSame(1, $code, $output);
        self::assertStringContainsString('The database opens normally, so nothing was changed.', $output);
        self::assertFileExists($this->databasePath);
    }

    public function testAnUnknownChoicePrintsTheUsage(): void
    {
        [$code, $output] = $this->runScript('bin/restore-backup.php', '--list', '--new-database');

        self::assertSame(2, $code);
        self::assertStringContainsString('Usage: restore-backup.php --list', $output);
    }

    private static function setSchemaVersion(string $path, int $version): void
    {
        $db = new SqliteConnection($path);
        $db->exec('PRAGMA user_version = ' . $version);
        $db->close();
    }

    /** @return array<string, string> The hash of each file in the database folder, by name. */
    private function databaseFiles(): array
    {
        $files = [];
        foreach (glob(dirname($this->databasePath) . '/*') ?: [] as $path) {
            $files[basename($path)] = (string) md5_file($path);
        }

        return $files;
    }

    /** @param list<array<string, mixed>> $libraries */
    private function writeConfig(array $libraries): void
    {
        $template = (string) file_get_contents(dirname(__DIR__, 3) . '/src/Config/.config.json.template');
        $config = json_decode(
            str_starts_with($template, "\xEF\xBB\xBF") ? substr($template, 3) : $template,
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        self::assertIsArray($config);
        self::assertIsArray($config['global_config']);
        $config['global_config']['db_dir'] = $this->dataRoot . '/databases';
        $config['libraries'] = $libraries;
        file_put_contents($this->dataRoot . '/config.json', json_encode($config, JSON_THROW_ON_ERROR));
    }

    /** Overwrites the database's first page past the header, so reading the schema fails. */
    private function damagePageOne(): void
    {
        foreach (['-wal', '-shm'] as $suffix) {
            if (is_file($this->databasePath . $suffix)) {
                unlink($this->databasePath . $suffix);
            }
        }
        $handle = fopen($this->databasePath, 'r+b');
        self::assertIsResource($handle);
        fseek($handle, 100);
        fwrite($handle, str_repeat("\xFF", 4096 - 100));
        fclose($handle);
    }

    /** @return array{int, string} The exit code and stdout followed by stderr. */
    private function runScript(string $script, string ...$arguments): array
    {
        $environment = ProcessEnvironment::forChild(['TABULARR_DATA_DIR' => $this->dataRoot, 'TABULARR_DB_PATH' => '']);
        self::assertTrue($environment->isSuccess(), $environment->getMessage());
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__, 3) . '/' . $script, ...array_values($arguments)],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            $environment->getValue(),
        );
        self::assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $output];
    }
}
