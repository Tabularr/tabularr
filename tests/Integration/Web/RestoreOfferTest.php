<?php

declare(strict_types=1);

namespace Tests\Integration\Web;

use App\Backup\Recovery\BackgroundRestore;
use App\Backup\Recovery\BackgroundRestoreKind;
use App\Backup\Recovery\BackgroundRestoreLauncher;
use App\Config\AppDataRoot;
use App\Config\ConfigSchema;
use App\Config\Loading\ConfigDocumentLoader;
use App\Core\Background\BackgroundSupervisor;
use App\Core\Database\Migration\MigrationState;
use App\Core\Database\Migration\MigrationStatus;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteFileSwap;
use App\Core\Logging\BootError;
use App\Core\Utils\PathNormalizer;
use App\Kernel\Bootstrap;
use App\Tools\Provisioning\HostPackageManager;
use App\Tools\Provisioning\RecoveryCodeCommand;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Services\BackgroundRestorePage;
use App\Web\Services\DatabaseRecoveryCodes;
use App\Web\Services\RestoreOfferGate;
use App\Web\WebKernel;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationV81Fixture;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * An older version of Tabularr started on data a newer version wrote, through the real kernel.
 *
 * A browser gets the restore offer, which names the newest backup an update made from a schema
 * this version opens. Nothing changes until a person confirms, a visitor on another computer
 * proves with the recovery code that they own this install, and the restore moves the newer
 * files aside and never deletes them. Separate processes keep the session and the data root out
 * of the rest of the run, and the background runner stays off.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class RestoreOfferTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string BACKUP = 'pre_update_v0.3.0.20000-beta_from_v81_20261204_101500.db';

    private string $root;

    protected function setUp(): void
    {
        $this->root = $this->createTemporaryDirectory('restore-offer');
        foreach (['log', 'db', 'runtime', 'backups'] as $directory) {
            mkdir($this->root . '/' . $directory);
        }
        putenv('TABULARR_DB_PATH');
        putenv(BackgroundSupervisor::DISABLED_ENV . '=1');
        putenv(AppDataRoot::ENV_VAR . '=' . $this->root);
        AppDataRoot::resetForTests();
        BootError::setStderrSink(static function (string $line): void {});
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $this->newerDatabase();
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

    public function testThePageNamesTheBackupAndWhatIsLost(): void
    {
        $this->writeConfig();
        $this->backup(self::BACKUP);
        // Made from a schema newer than this version opens, so it is never the one offered.
        $this->backup('pre_update_v0.4.0.30000-beta_from_v' . (SchemaMigrator::SCHEMA_VERSION + 1) . '_20261205_101500.db');

        $page = $this->kernel()->handle(new Request('GET', '/'));

        self::assertSame(503, $page->getStatusCode());
        $text = $this->text($page);
        self::assertStringContainsString('This Data Comes from a Newer Version', $text);
        self::assertStringContainsString(self::BACKUP, $text);
        self::assertStringContainsString('Before the update to v0.3.0.20000-beta changed the database', $text);
        self::assertStringContainsString('2026-12-04', $text, 'The page says when the backup was made.');
        self::assertStringContainsString('recorded since then is lost', $text);
        self::assertStringContainsString('Your media files are not touched', $text);
        self::assertStringNotContainsString('from_v' . (SchemaMigrator::SCHEMA_VERSION + 1), $text);
        // The box is wide enough for the backup's file name on one line, and its size stays whole.
        self::assertStringContainsString('<main class="gate-shell gate-shell--wide">', $page->getBody());
        self::assertMatchesRegularExpression('~<span class="gate-fact-size">[^<]+</span>~', $page->getBody());
    }

    /**
     * A backup an update left waiting beside the database, because the backup folder is on another
     * disk, is offered from there, so the page names the folder it is in and not the backup folder.
     */
    public function testThePageNamesTheFolderOfABackupWaitingBesideTheDatabase(): void
    {
        $this->writeConfig();
        mkdir($this->root . '/db/.backup-working');
        $db = new SqliteConnection($this->root . '/db/.backup-working/' . self::BACKUP);
        MigrationV81Fixture::load($db);
        $db->close();

        $text = $this->text($this->kernel()->handle(new Request('GET', '/')));

        self::assertStringContainsString(self::BACKUP, $text);
        self::assertStringContainsString('Backup Folder ' . PathNormalizer::forDisplay($this->root . '/db/.backup-working'), $text);
    }

    public function testWithoutABackupThePageSaysToInstallTheNewerVersion(): void
    {
        $this->writeConfig();

        $text = $this->text($this->kernel()->handle(new Request('GET', '/')));

        self::assertStringContainsString('No Backup to Go Back To', $text);
        self::assertStringContainsString('Install the newer version of Tabularr again', $text);
        self::assertStringNotContainsString('Restore Backup', $text);
    }

    /** Nothing on the path holds the newer database open, so Windows lets the restore move it. */
    public function testThePageLeavesTheNewerDatabaseClosed(): void
    {
        $this->writeConfig();
        $this->backup(self::BACKUP);
        $kernel = $this->kernel();
        $kernel->warmRuntimeBootstrap();
        $summary = $kernel->ensureBackgroundServices();
        $kernel->logStartupBanner($summary);
        $kernel->handle(new Request('GET', '/'));
        $kernel->handle(new Request('GET', '/api/health'));
        $kernel->handle(new Request('GET', '/migration-status'));

        self::assertTrue(rename($this->root . '/db/tabularr.db', $this->root . '/db/moved.db'), 'No connection holds the newer database.');
        self::assertFileDoesNotExist($this->root . '/db/tabularr.db-wal');
    }

    /** The page for a newer settings file opens no database either, so the restore can move it on Windows. */
    public function testThePageForANewerSettingsFileLeavesTheDatabaseClosed(): void
    {
        $this->writeConfig(ConfigSchema::VERSION + 1);
        $this->backup(self::BACKUP, withSettings: true);
        $kernel = $this->kernel();
        $kernel->handle(new Request('GET', '/'));
        $kernel->handle(new Request('GET', '/api/health'));
        $_SERVER['REMOTE_ADDR'] = '192.168.1.50';
        $kernel->handle(new Request('GET', '/', [], ['Host' => '192.168.1.10:7676']));

        self::assertFileDoesNotExist($this->root . '/db/tabularr.db-wal', 'Nothing opened the newer database.');
        self::assertFileDoesNotExist($this->root . '/db/runtime.db', 'Nothing opened the runtime database.');
        self::assertTrue(rename($this->root . '/db/tabularr.db', $this->root . '/db/moved.db'), 'No connection holds the newer database.');
    }

    public function testARefusedConfirmLeavesTheNewerDatabaseClosed(): void
    {
        $this->writeConfig();
        $this->backup(self::BACKUP);
        $kernel = $this->kernel();
        $_SERVER['REMOTE_ADDR'] = '192.168.1.50';
        $headers = ['Host' => '192.168.1.10:7676'];
        $token = $this->formToken($kernel->handle(new Request('GET', '/', [], $headers)));
        $kernel->handle($this->post(['form_token' => $token, 'backup' => self::BACKUP, 'understood' => '1', 'recovery_code' => 'AAAAAAAAAA'], $headers));
        $kernel->handle($this->post(['form_token' => 'not-the-token', 'backup' => self::BACKUP, 'understood' => '1'], $headers));

        self::assertTrue(rename($this->root . '/db/tabularr.db', $this->root . '/db/moved.db'), 'No connection holds the newer database.');
        self::assertFileDoesNotExist($this->root . '/db/tabularr.db-wal');
        self::assertTrue(!is_file($this->root . '/db/runtime.db') || rename($this->root . '/db/runtime.db', $this->root . '/db/runtime-moved.db'), 'No connection holds the runtime database.');
    }

    public function testAnotherComputerNeedsTheRecoveryCode(): void
    {
        $this->writeConfig();
        $this->backup(self::BACKUP);
        $kernel = $this->kernel();
        $_SERVER['REMOTE_ADDR'] = '192.168.1.50';
        $headers = ['Host' => '192.168.1.10:7676'];
        $page = $kernel->handle(new Request('GET', '/', [], $headers));
        $codePath = $this->root . '/runtime/' . DatabaseRecoveryCodes::CODE_FILE_NAME;
        self::assertFileExists($codePath, 'The page issues the code into the runtime folder.');
        $code = (string) file_get_contents($codePath);
        self::assertStringNotContainsString($code, $page->getBody(), 'The code is never in the page.');
        // The page gives the command that reads the code on this install, with the real path of its
        // file, and that path is the only one of this computer the page names.
        $command = RecoveryCodeCommand::forHost(HostPackageManager::forThisHost(), $codePath, (string) gethostname());
        $text = html_entity_decode($this->text($page), ENT_QUOTES | ENT_HTML5);
        self::assertStringContainsString('On the computer Tabularr runs on, read it in ' . $command->where . ' with ' . $command->command, $text);
        self::assertStringContainsString('data-copy-text="' . htmlspecialchars($command->command, ENT_QUOTES) . '"', $page->getBody(), 'The command has a copy button.');
        $withoutTheCommand = str_replace([$command->command, htmlspecialchars($command->command, ENT_QUOTES)], '', $page->getBody());
        self::assertStringNotContainsString(str_replace('\\', '/', $this->root), str_replace('\\', '/', $withoutTheCommand), 'Another computer reads no other folder of this one.');
        $token = $this->formToken($page);

        $refused = $kernel->handle($this->post(['form_token' => $token, 'backup' => self::BACKUP, 'understood' => '1', 'recovery_code' => 'AAAAAAAAAA'], $headers));
        self::assertSame(403, $refused->getStatusCode());
        self::assertSame(SchemaMigrator::SCHEMA_VERSION + 1, $this->schemaOf($this->root . '/db/tabularr.db'), 'A wrong code changes nothing.');

        $restored = $kernel->handle($this->post(['form_token' => $token, 'backup' => self::BACKUP, 'understood' => '1', 'recovery_code' => $code], $headers));
        self::assertSame(303, $restored->getStatusCode(), $this->text($restored));
        $this->awaitTheRestore();
        self::assertSame(81, $this->schemaOf($this->root . '/db/tabularr.db'));
        self::assertFileDoesNotExist($codePath, 'A restore that succeeded removes the code.');
    }

    public function testNothingIsRestoredUntilThePersonConfirms(): void
    {
        $this->writeConfig();
        $this->backup(self::BACKUP);
        $kernel = $this->kernel();
        $token = $this->formToken($kernel->handle(new Request('GET', '/')));

        $unconfirmed = $kernel->handle($this->post(['form_token' => $token, 'backup' => self::BACKUP]));
        $forged = $kernel->handle($this->post(['form_token' => 'forged', 'backup' => self::BACKUP, 'understood' => '1']));

        self::assertSame([422, 403], [$unconfirmed->getStatusCode(), $forged->getStatusCode()]);
        self::assertSame(SchemaMigrator::SCHEMA_VERSION + 1, $this->schemaOf($this->root . '/db/tabularr.db'));
        self::assertSame([], glob($this->root . '/db/*.set-aside-*') ?: []);
    }

    /** A browser on this computer confirms without the code, and nothing newer is deleted. */
    public function testTheRestoreMovesTheNewerFilesAside(): void
    {
        $this->writeConfig();
        $this->backup(self::BACKUP);
        $runtime = new SqliteConnection($this->root . '/db/runtime.db');
        $runtime->exec('CREATE TABLE job_logs (id INTEGER PRIMARY KEY)');
        $runtime->close();
        $kernel = $this->kernel();
        $token = $this->formToken($kernel->handle(new Request('GET', '/')));

        $restored = $kernel->handle($this->post(['form_token' => $token, 'backup' => self::BACKUP, 'understood' => '1']));

        self::assertSame(303, $restored->getStatusCode(), $this->text($restored));
        $this->awaitTheRestore();
        self::assertSame(81, $this->schemaOf($this->root . '/db/tabularr.db'));
        $databases = glob($this->root . '/db/tabularr.db.set-aside-*') ?: [];
        self::assertCount(1, $databases);
        self::assertSame(SchemaMigrator::SCHEMA_VERSION + 1, $this->schemaOf($databases[0]), 'The newer database is kept.');
        self::assertCount(1, glob($this->root . '/db/runtime.db.set-aside-*') ?: [], 'The newer runtime database is kept.');
        self::assertFileDoesNotExist($this->root . '/db/runtime.db', 'The next start begins a new runtime database.');
        self::assertFileExists($this->root . '/backups/' . self::BACKUP, 'The backup stays a backup.');
        self::assertSame([], glob(SqliteFileSwap::stagingGlob($this->root . '/db/tabularr.db')) ?: [], 'No staging copy is left.');
        $lock = fopen(SqliteFileSwap::stagingLockPath($this->root . '/db/tabularr.db'), 'c');
        self::assertIsResource($lock);
        self::assertTrue(flock($lock, LOCK_EX | LOCK_NB), 'The restore holds no staging copy from the next start.');
        fclose($lock);
    }

    /**
     * The update that brings the restored backup up to date starts from that backup and makes no
     * copy of its own, as the restore on Settings, Backups hands its backup over, because the
     * restored file is already the backup of everything the update changes. Before, the update
     * made a second full copy first, 159 s and 3.2 GB more for a 3.2 GB backup.
     */
    public function testTheUpdateAfterTheRestoreStartsFromTheRestoredBackup(): void
    {
        $this->writeConfig();
        $this->backup(self::BACKUP);
        $kernel = $this->kernel();
        $token = $this->formToken($kernel->handle(new Request('GET', '/')));

        $kernel->handle($this->post(['form_token' => $token, 'backup' => self::BACKUP, 'understood' => '1']));
        $this->awaitTheRestore();

        $state = (new MigrationState($this->root . '/runtime/' . MigrationState::FILE_NAME))->read();
        self::assertSame(
            [MigrationStatus::Running, 81, SchemaMigrator::SCHEMA_VERSION, PathNormalizer::normalize($this->root . '/backups/' . self::BACKUP), false, 0],
            [$state->status, $state->fromVersion, $state->targetVersion, PathNormalizer::normalize($state->updateBackup), $state->backupStep, $state->tries],
        );
    }

    /** A settings file a newer version wrote is put back from the backup, and kept. */
    public function testANewerSettingsFileComesBackFromTheBackup(): void
    {
        // The restore runs in a container of its own, which must log as the kernel does and print
        // nothing, because a web request sends what is printed ahead of its own answer.
        $this->expectOutputString('');
        $this->writeConfig(ConfigSchema::VERSION + 1);
        $newer = (string) file_get_contents($this->root . '/config.json');
        $this->backup(self::BACKUP, withSettings: true);
        $kernel = $this->kernel();

        $page = $kernel->handle(new Request('GET', '/'));
        self::assertStringContainsString('The database and the settings file were changed by a newer version', $this->text($page));
        $restored = $kernel->handle($this->post(['form_token' => $this->formToken($page), 'backup' => self::BACKUP, 'understood' => '1']));

        self::assertSame(303, $restored->getStatusCode(), $this->text($restored));
        $this->awaitTheRestore();
        $put = json_decode((string) file_get_contents($this->root . '/config.json'), true);
        self::assertIsArray($put);
        self::assertSame(ConfigSchema::VERSION, $put['schema_version'] ?? null);
        $kept = glob($this->root . '/config.json.set-aside-*') ?: [];
        self::assertCount(1, $kept);
        self::assertSame($newer, file_get_contents($kept[0]), 'The newer settings file is kept as it was.');
        self::assertSame(81, $this->schemaOf($this->root . '/db/tabularr.db'));
    }

    /**
     * While a restore runs in the background, every page request gets its progress, from this
     * browser or another, a second press of Restore Backup starts no second restore, and the newer
     * database stays as it is until the restore's own process puts the backup in place. The test
     * records a running restore and holds the lock its process would hold.
     */
    public function testARunningRestoreShowsItsProgressAndAPressStartsNoOther(): void
    {
        $this->writeConfig();
        $this->backup(self::BACKUP);
        $kernel = $this->kernel();
        $token = $this->formToken($kernel->handle(new Request('GET', '/')));
        $record = BackgroundRestore::in($this->root . '/runtime');
        self::assertTrue($record->claim(BackgroundRestoreKind::Offer, self::BACKUP, 1000));
        $held = $record->holdForRun();
        self::assertIsResource($held);
        $started = $record->read();

        $page = $kernel->handle(new Request('GET', '/'));
        self::assertSame(503, $page->getStatusCode());
        $text = $this->text($page);
        self::assertStringContainsString('Restoring the Backup Tabularr is restoring ' . self::BACKUP . ', and it opens by itself once the backup is up to date. Closing this page does not stop the restore.', $text);
        self::assertStringContainsString('Copying the backup Checking the copy Setting the newer database aside Bringing the backup up to date', $text);
        $state = json_decode($kernel->handle(new Request('GET', BackgroundRestorePage::PROGRESS_PATH, [], ['Accept' => 'application/json']))->getBody(), true);
        self::assertIsArray($state);
        self::assertSame(['running', 'copy'], [$state['restore'] ?? null, $state['step'] ?? null]);

        $again = $kernel->handle($this->post(['form_token' => $token, 'backup' => self::BACKUP, 'understood' => '1']));
        self::assertSame(303, $again->getStatusCode());
        self::assertEquals($started, $record->read(), 'A second press starts no second restore.');
        self::assertFileDoesNotExist($this->root . '/runtime/' . BackgroundRestoreLauncher::LOG_FILE_NAME, 'No restore process was started.');
        self::assertSame(SchemaMigrator::SCHEMA_VERSION + 1, $this->schemaOf($this->root . '/db/tabularr.db'), 'Nothing is put in place until the restore does it.');
        flock($held, LOCK_UN);
        fclose($held);
    }

    /** Waits for the restore the page started in the background, and fails with its reason when it failed. */
    private function awaitTheRestore(): void
    {
        $record = BackgroundRestore::in($this->root . '/runtime');
        $log = fn(): string => (string) @file_get_contents($this->root . '/runtime/' . BackgroundRestoreLauncher::LOG_FILE_NAME);
        $until = microtime(true) + 60;
        while (microtime(true) < $until) {
            $restore = $record->read();
            if ($restore === null) {
                // The process holds the record's lock until it ends, so the test removes no
                // folder while the process still holds a file in it.
                $this->awaitTheRestoreProcess($record);

                return;
            }
            self::assertFalse($restore->failed(), $restore->error . ' ' . $log());
            usleep(100_000);
        }
        self::fail('The restore did not finish in 60 s. ' . $log());
    }

    /**
     * Waits until the restore process ended.
     *
     * PHP frees the lock the process holds before the process itself ends, and the process's output
     * file stays open until its end. Windows keeps the name of a deleted file until no process has
     * the file open, so once the lock is free, the name of that file is gone only when the process is.
     */
    private function awaitTheRestoreProcess(BackgroundRestore $record): void
    {
        $runtime = $this->root . '/runtime';
        $until = microtime(true) + 30;
        while (microtime(true) < $until) {
            $lock = $record->holdForRun();
            if ($lock !== null) {
                flock($lock, LOCK_UN);
                fclose($lock);
                @unlink($runtime . '/' . BackgroundRestoreLauncher::LOG_FILE_NAME);
                if (!in_array(BackgroundRestoreLauncher::LOG_FILE_NAME, scandir($runtime) ?: [], true)) {
                    return;
                }
            }
            usleep(100_000);
        }
        self::fail('The restore process did not end in 30 s.');
    }

    private function kernel(): WebKernel
    {
        return new WebKernel(new Bootstrap());
    }

    private function newerDatabase(): void
    {
        $db = new SqliteConnection($this->root . '/db/tabularr.db');
        MigrationV81Fixture::load($db);
        self::assertTrue($db->exec('PRAGMA user_version = ' . (SchemaMigrator::SCHEMA_VERSION + 1)));
        $db->close();
    }

    /** A backup of the v81 fixture under `$name`, carrying the settings file this version reads when `$withSettings`. */
    private function backup(string $name, bool $withSettings = false): void
    {
        $db = new SqliteConnection($this->root . '/backups/' . $name);
        MigrationV81Fixture::load($db);
        if ($withSettings) {
            $settings = $this->configDocument(ConfigSchema::VERSION);
            self::assertTrue($db->exec('ALTER TABLE system_backups ADD COLUMN config_json TEXT'));
            $insert = $db->prepare("INSERT INTO system_backups (backup_name, backup_path, status, config_json) VALUES ('backup', 'backup.db', 'completed', :config)");
            self::assertNotFalse($insert);
            $insert->bindValue(':config', (string) json_encode($settings), SQLITE3_TEXT);
            self::assertNotFalse($insert->execute());
            $insert->close();
        }
        $db->close();
    }

    private function schemaOf(string $path): int
    {
        $db = new SqliteConnection($path, SQLITE3_OPEN_READONLY);
        $version = (int) $db->querySingle('PRAGMA user_version');
        $db->close();

        return $version;
    }

    /**
     * @param array<string, string> $body
     * @param array<string, string> $headers
     */
    private function post(array $body, array $headers = []): Request
    {
        return new Request('POST', RestoreOfferGate::ACTION_PATH, [], ['Content-Type' => 'application/x-www-form-urlencoded'] + $headers, $body);
    }

    private function formToken(Response $page): string
    {
        self::assertSame(1, preg_match('/name="form_token" value="([0-9a-f]+)"/', $page->getBody(), $match), 'The page carries a form token.');

        return $match[1] ?? '';
    }

    private function text(Response $response): string
    {
        return (string) preg_replace('/\s+/', ' ', strip_tags((string) preg_replace('#<(script|style)\b.*?</\1>#s', '', $response->getBody())));
    }

    private function writeConfig(int $schema = ConfigSchema::VERSION): void
    {
        file_put_contents($this->root . '/config.json', (string) json_encode($this->configDocument($schema), JSON_PRETTY_PRINT));
    }

    /** @return array<string, mixed> */
    private function configDocument(int $schema): array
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

        return $config;
    }
}
