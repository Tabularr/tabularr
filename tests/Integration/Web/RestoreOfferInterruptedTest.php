<?php

declare(strict_types=1);

namespace Tests\Integration\Web;

use App\Backup\Recovery\BackgroundRestoreKind;
use App\Backup\Recovery\BackgroundRestoreLauncher;
use App\Config\AppDataRoot;
use App\Config\ConfigSchema;
use App\Config\Loading\ConfigDocumentLoader;
use App\Core\Background\BackgroundSupervisor;
use App\Core\Database\DatabaseOpenedRecord;
use App\Core\Database\Migration\MigrationRunnerStartClaim;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteFileSwap;
use App\Core\Logging\BootError;
use App\Kernel\Bootstrap;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Services\RestoreOfferGate;
use App\Web\WebKernel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Tests\Support\Backup\BackgroundRestoreWait;
use Tests\Support\MigrationV81Fixture;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A restore from the restore offer that stopped partway, as a power cut or a killed process
 * leaves it, and the start that follows, through the real kernel.
 *
 * The restore writes the swap's journal, moves the newer `runtime.db` aside, puts the backup in
 * `tabularr.db`'s place and keeps the newer one aside, and then puts the settings file back. A
 * restore runs in a process of its own, `bin/restore-in-background.php`, which a test stops after
 * each of those renames, and the next start must finish it or take it back, keep the newer files,
 * and never find the database missing. The states an older restore could leave are built by hand,
 * and a restore confirmed on the page runs in the process the page starts, which the test waits for.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class RestoreOfferInterruptedTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string BACKUP = 'pre_update_v0.3.0.20000-beta_from_v81_20261204_101500.db';

    private string $root;

    protected function setUp(): void
    {
        $this->root = $this->createTemporaryDirectory('restore-interrupted');
        foreach (['log', 'db', 'runtime', 'backups'] as $directory) {
            mkdir($this->root . '/' . $directory);
        }
        putenv('TABULARR_DB_PATH');
        putenv(BackgroundSupervisor::DISABLED_ENV . '=1');
        putenv(AppDataRoot::ENV_VAR . '=' . $this->root);
        AppDataRoot::resetForTests();
        BootError::setStderrSink(static function (string $line): void {});
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $db = new SqliteConnection($this->root . '/db/tabularr.db');
        MigrationV81Fixture::load($db);
        self::assertTrue($db->exec('PRAGMA user_version = ' . (SchemaMigrator::SCHEMA_VERSION + 1)));
        $db->close();
        $runtime = new SqliteConnection($this->root . '/db/runtime.db');
        $runtime->exec('CREATE TABLE job_logs (id INTEGER PRIMARY KEY)');
        $runtime->close();
        $backup = new SqliteConnection($this->root . '/backups/' . self::BACKUP);
        MigrationV81Fixture::load($backup);
        $backup->close();
        // A used install, as every install the newer version ran on is.
        DatabaseOpenedRecord::in($this->root . '/runtime')->record($this->root . '/db/tabularr.db');
    }

    protected function tearDown(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
        BootError::setStderrSink(null);
        putenv(BackgroundSupervisor::DISABLED_ENV);
        putenv(AppDataRoot::ENV_VAR);
        AppDataRoot::resetForTests();
    }

    /** @return iterable<string, array{int, bool}> The renames before the stop, and whether the restore landed. */
    public static function stops(): iterable
    {
        yield 'after the journal was written' => [1, false];
        yield 'after runtime.db moved aside' => [2, false];
        yield 'after the backup took the place of tabularr.db' => [3, true];
        yield 'after the newer tabularr.db moved to its set-aside name' => [4, true];
    }

    /**
     * A restore killed after any rename of its swap is finished by the next start, which brings the
     * backup up to this version with both newer databases kept aside, or taken back, with both in
     * their places and the offer shown again. No start finds the database missing.
     */
    #[DataProvider('stops')]
    public function testARestoreStoppedAfterAnyRenameIsFinishedOrTakenBack(int $renames, bool $landed): void
    {
        $this->writeConfig();
        $this->restoreInAProcessThatStops($renames);

        // A runner counts as started, so the start shows the update without running one that outlives the test.
        file_put_contents($this->root . '/runtime/' . MigrationRunnerStartClaim::FILE_NAME, json_encode(['started_at' => time()], JSON_THROW_ON_ERROR));
        $page = (new WebKernel(new Bootstrap()))->handle(new Request('GET', '/'));

        $text = $this->text($page);
        self::assertStringNotContainsString('The database is missing', $text);
        self::assertSame([], glob($this->root . '/db/tabularr.db.swap-*') ?: [], 'Nothing of the swap is left.');
        self::assertFileDoesNotExist(SqliteFileSwap::journalPath($this->root . '/db/tabularr.db'));
        $keptDatabases = glob($this->root . '/db/tabularr.db.set-aside-*') ?: [];
        $keptRuntimes = glob($this->root . '/db/runtime.db.set-aside-*') ?: [];
        if ($landed) {
            self::assertStringContainsString('Updating the Database', $text, 'The start brings the restored backup up to this version.');
            self::assertSame(81, $this->schemaOf($this->root . '/db/tabularr.db'), 'The backup is in place.');
            self::assertCount(1, $keptDatabases);
            self::assertSame(SchemaMigrator::SCHEMA_VERSION + 1, $this->schemaOf($keptDatabases[0]), 'The newer database is kept.');
            self::assertCount(1, $keptRuntimes, 'The newer runtime database is kept.');
            self::assertSame(['job_logs'], $this->tablesOf($keptRuntimes[0]));

            return;
        }
        self::assertSame(422, $page->getStatusCode(), 'The page says the restore did not finish.');
        self::assertStringContainsString('This Data Comes from a Newer Version', $text);
        self::assertStringContainsString('The restore stopped without a word', $text);
        self::assertSame(SchemaMigrator::SCHEMA_VERSION + 1, $this->schemaOf($this->root . '/db/tabularr.db'), 'The newer database is back.');
        self::assertSame(['job_logs'], $this->tablesOf($this->root . '/db/runtime.db'), 'The newer runtime database is back.');
        self::assertSame([], [...$keptDatabases, ...$keptRuntimes]);
    }

    /**
     * Stopped after `runtime.db` moved aside, the first move. The newer `tabularr.db` is still in
     * place, so the next start offers the backup again, and the restore finishes.
     */
    public function testAStopAfterTheRuntimeDatabaseMovedAsideOffersTheBackupAgain(): void
    {
        $this->writeConfig();
        self::assertTrue(SqliteFileSwap::setAside($this->root . '/db/runtime.db')->isSuccess());
        $kernel = new WebKernel(new Bootstrap());

        $page = $kernel->handle(new Request('GET', '/'));
        self::assertSame(503, $page->getStatusCode());
        self::assertStringContainsString('This Data Comes from a Newer Version', $this->text($page));
        $restored = $kernel->handle($this->confirm($page));

        self::assertSame(303, $restored->getStatusCode(), $this->text($restored));
        $this->assertTheRestoreEnded();
        self::assertSame(81, $this->schemaOf($this->root . '/db/tabularr.db'));
        self::assertCount(1, glob($this->root . '/db/tabularr.db.set-aside-*') ?: [], 'The newer database is kept.');
        self::assertCount(1, glob($this->root . '/db/runtime.db.set-aside-*') ?: [], 'The newer runtime database is kept.');
    }

    /**
     * The newer database moved aside with no swap that would put the backup in its place, as a
     * person moving the file, or a restore from the offer of an earlier version stopped between
     * its two renames, leaves it. The start then explains that the database is missing and offers
     * the backup, builds nothing in its place, and keeps the newer file.
     */
    public function testAStopBetweenTheMoveAndTheSwapIsExplainedAndBuildsNothing(): void
    {
        $this->writeConfig();
        self::assertTrue(SqliteFileSwap::setAside($this->root . '/db/runtime.db')->isSuccess());
        self::assertTrue(SqliteFileSwap::setAside($this->root . '/db/tabularr.db')->isSuccess());

        $page = (new WebKernel(new Bootstrap()))->handle(new Request('GET', '/'));

        self::assertSame(503, $page->getStatusCode());
        $text = $this->text($page);
        self::assertStringContainsString('The database is missing', $text);
        self::assertStringContainsString(self::BACKUP, $text, 'The page offers the backup from before the update.');
        self::assertFileDoesNotExist($this->root . '/db/tabularr.db', 'Nothing builds an empty database in its place.');
        $kept = glob($this->root . '/db/tabularr.db.set-aside-*') ?: [];
        self::assertCount(1, $kept);
        self::assertSame(SchemaMigrator::SCHEMA_VERSION + 1, $this->schemaOf($kept[0]));
    }

    /**
     * Stopped after the backup took the database's place and before the newer settings file was
     * put back. The settings file still comes from the newer version, so the start offers the
     * backup again, and a second restore puts the settings file back and keeps both databases it
     * moved aside.
     */
    public function testAStopBeforeTheSettingsFileWasPutBackOffersTheBackupAgain(): void
    {
        $this->writeConfig(ConfigSchema::VERSION + 1, withSettingsInTheBackup: true);
        self::assertTrue(SqliteFileSwap::setAside($this->root . '/db/runtime.db')->isSuccess());
        self::assertTrue(SqliteFileSwap::setAside($this->root . '/db/tabularr.db')->isSuccess());
        self::assertTrue(copy($this->root . '/backups/' . self::BACKUP, $this->root . '/db/tabularr.db'));
        $kernel = new WebKernel(new Bootstrap());

        $page = $kernel->handle(new Request('GET', '/'));
        self::assertStringContainsString('The settings file was changed by a newer version', $this->text($page));
        $restored = $kernel->handle($this->confirm($page));

        self::assertSame(303, $restored->getStatusCode(), $this->text($restored));
        $this->assertTheRestoreEnded();
        $settings = json_decode((string) file_get_contents($this->root . '/config.json'), true);
        self::assertIsArray($settings);
        self::assertSame(ConfigSchema::VERSION, $settings['schema_version'] ?? null);
        $schemas = array_map($this->schemaOf(...), glob($this->root . '/db/tabularr.db.set-aside-*') ?: []);
        sort($schemas);
        self::assertSame([81, SchemaMigrator::SCHEMA_VERSION + 1], $schemas, 'The newer database stays kept.');
    }

    /**
     * Stopped while the backup was staged beside the database: the next start deletes the staged
     * copy, which no running restore holds, and the restore runs again.
     */
    public function testAStopWhileTheBackupWasStagedLeavesTheRestoreToRunAgain(): void
    {
        $this->writeConfig();
        $abandoned = $this->root . '/db/tabularr.db' . SqliteFileSwap::STAGING_INFIX . '0123456789ab' . SqliteFileSwap::STAGING_SUFFIX;
        self::assertTrue(copy($this->root . '/backups/' . self::BACKUP, $abandoned));
        $kernel = new WebKernel(new Bootstrap());

        $page = $kernel->handle(new Request('GET', '/'));
        self::assertStringContainsString('This Data Comes from a Newer Version', $this->text($page));
        self::assertFileDoesNotExist($abandoned, 'The start deletes the copy a stopped restore left.');
        $restored = $kernel->handle($this->confirm($page));

        self::assertSame(303, $restored->getStatusCode(), $this->text($restored));
        $this->assertTheRestoreEnded();
        self::assertSame(81, $this->schemaOf($this->root . '/db/tabularr.db'));
    }

    /** Waits for the restore the page started in its own process, which put the backup in place. */
    private function assertTheRestoreEnded(): void
    {
        $failed = BackgroundRestoreWait::untilItEnds($this->root . '/runtime');
        self::assertNull($failed, $failed->error ?? '');
    }

    /**
     * Runs the restore the offer starts, `bin/restore-in-background.php` as the page claims and
     * starts it, in a process that ends, as a killed one does, right after the swap's
     * `$renames`-th rename of a file in the database folder.
     */
    private function restoreInAProcessThatStops(int $renames): void
    {
        $repository = dirname(__DIR__, 3);
        $code = 'require ' . var_export($repository . '/vendor/autoload.php', true) . ';'
            . ' require ' . var_export($repository . '/tests/Support/Database/SqliteSwapFaults.php', true) . ';'
            . ' putenv(' . var_export(BackgroundSupervisor::DISABLED_ENV . '=1', true) . ');'
            . ' putenv(' . var_export(AppDataRoot::ENV_VAR . '=' . $this->root, true) . ');'
            . ' \\App\\Backup\\Recovery\\BackgroundRestore::in(' . var_export($this->root . '/runtime', true) . ')'
            . '->claim(\\App\\Backup\\Recovery\\BackgroundRestoreKind::Offer, ' . var_export(self::BACKUP, true) . ', 0);'
            . ' $folder = ' . var_export($this->root . '/db/', true) . '; $left = ' . $renames . ';'
            . ' \\Tests\\Support\\Database\\SqliteSwapFaults::$afterRename = static function (string $from, string $to) use ($folder, &$left): void {'
            . ' if (str_starts_with(str_replace(\'\\\\\', \'/\', $to), $folder) && --$left === 0) { exit(9); } };'
            . ' $GLOBALS[\'argv\'] = ' . var_export(['restore-in-background.php', ...BackgroundRestoreLauncher::arguments(BackgroundRestoreKind::Offer, self::BACKUP)], true) . ';'
            . ' $_SERVER[\'argv\'] = $GLOBALS[\'argv\'];'
            . ' require ' . var_export($repository . '/bin/restore-in-background.php', true) . ';';
        $process = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(9, proc_close($process), 'The restore had fewer renames than the case expects. ' . $output);
    }

    /** @return list<string> */
    private function tablesOf(string $path): array
    {
        $db = new SqliteConnection($path, SQLITE3_OPEN_READONLY);
        $tables = [];
        $rows = $db->query("SELECT name FROM sqlite_master WHERE type = 'table' ORDER BY name");
        while ($rows !== false && is_array($row = $rows->fetchArray(SQLITE3_ASSOC))) {
            if (is_string($row['name'] ?? null)) {
                $tables[] = $row['name'];
            }
        }
        $db->close();

        return $tables;
    }

    private function confirm(Response $page): Request
    {
        self::assertSame(1, preg_match('/name="form_token" value="([0-9a-f]+)"/', $page->getBody(), $match), 'The page carries a form token.');

        return new Request('POST', RestoreOfferGate::ACTION_PATH, [], ['Content-Type' => 'application/x-www-form-urlencoded'], [
            'form_token' => $match[1] ?? '',
            'backup'     => self::BACKUP,
            'understood' => '1',
        ]);
    }

    private function schemaOf(string $path): int
    {
        $db = new SqliteConnection($path, SQLITE3_OPEN_READONLY);
        $version = (int) $db->querySingle('PRAGMA user_version');
        $db->close();

        return $version;
    }

    private function text(Response $response): string
    {
        return (string) preg_replace('/\s+/', ' ', strip_tags((string) preg_replace('#<(script|style)\b.*?</\1>#s', '', $response->getBody())));
    }

    /** Writes config.json at `$schema`, and puts the settings file this version reads in the backup when asked. */
    private function writeConfig(int $schema = ConfigSchema::VERSION, bool $withSettingsInTheBackup = false): void
    {
        $template = (new ConfigDocumentLoader())->load(dirname(__DIR__, 3) . '/src/Config/.config.json.template');
        if ($template->isFailure()) {
            self::fail('The bundled config template is unreadable: ' . $template->getMessage());
        }
        $config = $template->getValue();
        $global = is_array($config['global_config'] ?? null) ? $config['global_config'] : [];
        $global['log_dir'] = $this->root . '/log';
        $global['db_dir'] = $this->root . '/db';
        $global['db_backup_dir'] = $this->root . '/backups';
        $config['global_config'] = $global;
        $config['libraries'] = [];
        $config['connections'] = [];
        $config['schema_version'] = $schema;
        file_put_contents($this->root . '/config.json', (string) json_encode($config, JSON_PRETTY_PRINT));
        if ($withSettingsInTheBackup) {
            $config['schema_version'] = ConfigSchema::VERSION;
            $backup = new SqliteConnection($this->root . '/backups/' . self::BACKUP);
            self::assertTrue($backup->exec('ALTER TABLE system_backups ADD COLUMN config_json TEXT'));
            $insert = $backup->prepare("INSERT INTO system_backups (backup_name, backup_path, status, config_json) VALUES ('backup', 'backup.db', 'completed', :config)");
            self::assertNotFalse($insert);
            $insert->bindValue(':config', (string) json_encode($config), SQLITE3_TEXT);
            self::assertNotFalse($insert->execute());
            $insert->close();
            $backup->close();
        }
    }
}
