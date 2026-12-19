<?php

declare(strict_types=1);

namespace Tests\Integration\Web;

use App\Config\AppDataRoot;
use App\Config\Loading\ConfigDocumentLoader;
use App\Core\Background\BackgroundSupervisor;
use App\Core\Database\DatabaseOpenedRecord;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\BootError;
use App\Core\Process\ProcessEnvironment;
use App\Kernel\Bootstrap;
use App\Web\Http\Request;
use App\Web\Services\DatabaseRecoveryCodes;
use App\Web\Services\DatabaseRecoveryGate;
use App\Web\WebKernel;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Tests\Support\Backup\BackgroundRestoreWait;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A web start on a main database SQLite refuses, through the real kernel.
 *
 * The kernel answers every request with the recovery page and opens neither database, and a
 * choice posted on the page changes the file only with the form token and, when sign-in is
 * turned on, the recovery code. A restore brings the same kernel back on its next request, as
 * a FrankenPHP worker would. Separate processes keep the session and the data root out of
 * the rest of the run, and the background runner stays off.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class WebKernelUnavailableDatabaseTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $root;

    protected function setUp(): void
    {
        $this->root = $this->createTemporaryDirectory('unavailable-start');
        foreach (['log', 'db', 'runtime'] as $directory) {
            mkdir($this->root . '/' . $directory);
        }
        putenv('TABULARR_DB_PATH');
        putenv(BackgroundSupervisor::DISABLED_ENV . '=1');
        putenv(AppDataRoot::ENV_VAR . '=' . $this->root);
        AppDataRoot::resetForTests();
        BootError::setStderrSink(static function (string $line): void {});
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        file_put_contents($this->root . '/db/tabularr.db', str_repeat('not a database ', 400));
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

    public function testEveryPathGetsTheRecoveryPageAndNoDatabaseOpens(): void
    {
        $this->writeConfig('none');
        $before = (string) hash_file('sha256', $this->root . '/db/tabularr.db');

        $kernel = new WebKernel(new Bootstrap());
        $kernel->warmRuntimeBootstrap();
        $background = $kernel->ensureBackgroundServices();
        $page = $kernel->handle(new Request('GET', '/'));
        $health = $kernel->handle(new Request('GET', '/api/health'));
        $api = $kernel->handle(new Request('POST', '/ui/tasks/launch', [], ['Accept' => 'application/json']));

        self::assertStringContainsString('database cannot be opened', $background);
        self::assertSame(503, $page->getStatusCode());
        self::assertStringContainsString('The database file is not a database', $page->getBody());
        self::assertSame(503, $health->getStatusCode());
        self::assertSame(503, $api->getStatusCode());
        self::assertSame($before, hash_file('sha256', $this->root . '/db/tabularr.db'), 'The damaged file is never written.');
        self::assertFileDoesNotExist($this->root . '/db/runtime.db', 'runtime.db is not built while the main file is refused.');
    }

    public function testAPostWithoutTheFormTokenChangesNothing(): void
    {
        $this->writeConfig('none');
        $kernel = new WebKernel(new Bootstrap());
        $kernel->handle(new Request('GET', '/'));

        $refused = $kernel->handle($this->post(['action' => 'new', 'form_token' => 'forged']));

        self::assertSame(403, $refused->getStatusCode());
        self::assertFileExists($this->root . '/db/tabularr.db');
        self::assertSame([], glob($this->root . '/db/*.set-aside-*') ?: []);
    }

    public function testWithSignInTheCodeGatesTheChoice(): void
    {
        $this->writeConfig('forms');
        $kernel = new WebKernel(new Bootstrap());
        $page = $kernel->handle(new Request('GET', '/'));
        $token = $this->formToken($page->getBody());
        $codePath = $this->root . '/runtime/' . DatabaseRecoveryCodes::CODE_FILE_NAME;
        self::assertFileExists($codePath, 'The page issues the code into the runtime folder.');
        self::assertStringNotContainsString((string) file_get_contents($codePath), $page->getBody(), 'The code is never in the page.');

        $wrong = $kernel->handle($this->post(['action' => 'new', 'form_token' => $token, 'recovery_code' => 'AAAAAAAAAA']));
        self::assertSame(403, $wrong->getStatusCode());
        self::assertSame([], glob($this->root . '/db/*.set-aside-*') ?: []);

        $right = $kernel->handle($this->post([
            'action'                => 'new',
            'form_token'            => $token,
            'recovery_code'         => (string) file_get_contents($codePath),
            'username'              => 'owner',
            'password'              => 'correct horse battery',
            'password_confirmation' => 'correct horse battery',
        ]));
        self::assertSame(303, $right->getStatusCode(), $right->getBody());
        self::assertCount(1, glob($this->root . '/db/tabularr.db.set-aside-*') ?: []);
        self::assertFileDoesNotExist($codePath, 'A choice that succeeded removes the code.');
    }

    /**
     * With sign-in on, a visitor on another computer with no signed-in session reads neither the
     * database's path nor the log's, on the page or in a JSON answer, while a visitor on this
     * computer reads both.
     */
    public function testWithSignInOnlyATrustedVisitorReadsThePaths(): void
    {
        $this->writeConfig('forms');
        $kernel = new WebKernel(new Bootstrap());
        $folder = str_replace('\\', '/', $this->root);

        $_SERVER['REMOTE_ADDR'] = '192.168.1.50';
        $page = $kernel->handle(new Request('GET', '/', [], ['Host' => '192.168.1.10:7676']));
        $json = $kernel->handle(new Request('GET', '/ui/tasks', [], ['Host' => '192.168.1.10:7676', 'Accept' => 'application/json']));
        self::assertSame(503, $page->getStatusCode(), $page->getBody());
        self::assertStringContainsString('Restore Backup', $page->getBody());
        // A path on the page is isolated name by name, so the page's text, not its markup, holds it whole.
        self::assertStringNotContainsString($folder, str_replace(['\\\\', '\\'], '/', strip_tags($page->getBody())));
        self::assertStringNotContainsString($folder, str_replace(['\\\\', '\\'], '/', $json->getBody()));

        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $local = $kernel->handle(new Request('GET', '/'));
        self::assertStringContainsString($folder . '/db/tabularr.db', str_replace(['\\\\', '\\'], '/', strip_tags($local->getBody())));
    }

    /**
     * A FrankenPHP worker serves the recovery page, takes the restore, and serves the app on
     * the next request without a restart.
     */
    public function testARestoreOnThePageBringsTheSameWorkerBack(): void
    {
        $this->writeConfig('none');
        unlink($this->root . '/db/tabularr.db');
        unlink($this->root . '/runtime/' . DatabaseOpenedRecord::FILE_NAME);
        [$built, $output] = $this->runCli('bin/run.php', '--list');
        self::assertSame(0, $built, $output);
        if (!is_dir($this->root . '/backups')) {
            mkdir($this->root . '/backups');
        }
        $this->checkpoint($this->root . '/db/tabularr.db');
        copy($this->root . '/db/tabularr.db', $this->root . '/backups/backup_good.db');
        file_put_contents($this->root . '/db/tabularr.db', str_repeat('not a database ', 400));

        $kernel = new WebKernel(new Bootstrap());
        $kernel->warmRuntimeBootstrap();
        $page = $kernel->handle(new Request('GET', '/'));
        self::assertSame(503, $page->getStatusCode());
        self::assertStringContainsString('backup_good.db', $page->getBody());

        $restored = $kernel->handle($this->post(['action' => 'restore', 'backup' => 'backup_good.db', 'form_token' => $this->formToken($page->getBody())]));
        self::assertSame(303, $restored->getStatusCode(), $restored->getBody());
        // The restore runs in the process the page started, and the page reloads once it ends.
        $failed = BackgroundRestoreWait::untilItEnds($this->root . '/runtime');
        self::assertNull($failed, $failed->error ?? '');

        $health = $kernel->handle(new Request('GET', '/api/health'));
        self::assertSame(200, $health->getStatusCode(), $health->getBody());
    }

    /** Folds the write-ahead log into the file, so a plain copy of it is the whole database. */
    private function checkpoint(string $path): void
    {
        $db = new SqliteConnection($path);
        $db->exec('PRAGMA wal_checkpoint(TRUNCATE)');
        $db->close();
    }

    /** @return array{int, string} The exit code and stdout followed by stderr. */
    private function runCli(string $script, string ...$arguments): array
    {
        $environment = ProcessEnvironment::forChild(['TABULARR_DATA_DIR' => $this->root, 'TABULARR_DB_PATH' => '']);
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

    /** @param array<string, string> $body */
    private function post(array $body): Request
    {
        return new Request('POST', DatabaseRecoveryGate::ACTION_PATH, [], ['Content-Type' => 'application/x-www-form-urlencoded'], $body);
    }

    private function formToken(string $html): string
    {
        self::assertSame(1, preg_match('/name="form_token" value="([0-9a-f]+)"/', $html, $match), 'The page carries a form token.');

        return $match[1] ?? '';
    }

    private function writeConfig(string $authMethod): void
    {
        $template = (new ConfigDocumentLoader())->load(dirname(__DIR__, 3) . '/src/Config/.config.json.template');
        if ($template->isFailure()) {
            self::fail('The bundled config template is unreadable: ' . $template->getMessage());
        }

        $config = $template->getValue();
        $global = is_array($config['global_config'] ?? null) ? $config['global_config'] : [];
        $global['log_dir'] = $this->root . '/log';
        $global['db_dir'] = $this->root . '/db';
        $global['security_authentication_method'] = $authMethod;
        $config['global_config'] = $global;
        $config['libraries'] = [];
        $config['connections'] = [];

        file_put_contents($this->root . '/config.json', (string) json_encode($config, JSON_PRETTY_PRINT));
        DatabaseOpenedRecord::in($this->root . '/runtime')->record($this->root . '/db/tabularr.db');
    }
}
