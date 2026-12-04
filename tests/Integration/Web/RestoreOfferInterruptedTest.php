<?php

declare(strict_types=1);

namespace Tests\Integration\Web;

use App\Config\AppDataRoot;
use App\Config\ConfigSchema;
use App\Config\Loading\ConfigDocumentLoader;
use App\Core\Background\BackgroundSupervisor;
use App\Core\Database\DatabaseOpenedRecord;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteFileSwap;
use App\Core\Logging\BootError;
use App\Kernel\Bootstrap;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Services\RestoreOfferGate;
use App\Web\WebKernel;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationV81Fixture;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A restore from the restore offer that stopped partway, as a power cut or a killed process
 * leaves it, and the start that follows, through the real kernel.
 *
 * The restore moves the newer `tabularr.db` aside, then `runtime.db`, then puts the backup in
 * place, then the settings file. Each state between two of those steps is built by hand here, and
 * the next start must open something it reads or say what happened, and keep the newer files.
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
        self::assertSame(81, $this->schemaOf($this->root . '/db/tabularr.db'));
        self::assertCount(1, glob($this->root . '/db/tabularr.db.set-aside-*') ?: [], 'The newer database is kept.');
        self::assertCount(1, glob($this->root . '/db/runtime.db.set-aside-*') ?: [], 'The newer runtime database is kept.');
    }

    /**
     * Stopped after the newer database moved aside and before the backup took its place, which
     * the two renames leave no time for but a power cut can still hit. The start then explains
     * that the database is missing and offers the backup, builds nothing in its place, and keeps
     * the newer file.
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
        $settings = json_decode((string) file_get_contents($this->root . '/config.json'), true);
        self::assertIsArray($settings);
        self::assertSame(ConfigSchema::VERSION, $settings['schema_version'] ?? null);
        $schemas = array_map($this->schemaOf(...), glob($this->root . '/db/tabularr.db.set-aside-*') ?: []);
        sort($schemas);
        self::assertSame([81, SchemaMigrator::SCHEMA_VERSION + 1], $schemas, 'The newer database stays kept.');
    }

    /** Stopped while the backup was staged beside the database: the staged file is no obstacle. */
    public function testAStopWhileTheBackupWasStagedLeavesTheRestoreToRunAgain(): void
    {
        $this->writeConfig();
        self::assertTrue(copy($this->root . '/backups/' . self::BACKUP, SqliteFileSwap::stagingPath($this->root . '/db/tabularr.db')));
        $kernel = new WebKernel(new Bootstrap());

        $page = $kernel->handle(new Request('GET', '/'));
        self::assertStringContainsString('This Data Comes from a Newer Version', $this->text($page));
        $restored = $kernel->handle($this->confirm($page));

        self::assertSame(303, $restored->getStatusCode(), $this->text($restored));
        self::assertSame(81, $this->schemaOf($this->root . '/db/tabularr.db'));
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
