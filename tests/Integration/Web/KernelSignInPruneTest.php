<?php

declare(strict_types=1);

namespace Tests\Integration\Web;

use App\Config\AppDataRoot;
use App\Config\Loading\ConfigDocumentLoader;
use App\Core\Background\BackgroundSupervisor;
use App\Core\Logging\BootError;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\WebKernel;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Loading the Connections page drops the connection sign-ins and keys whose hour is up from
 * the session file itself, although a GET closes the session before its page renders. A request
 * the sign-in refuses drops them all, because the session that held them has ended. Each is
 * ended on its service after the response, with the session closed, and no test here runs that
 * work, so no server is asked.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class KernelSignInPruneTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $root;

    protected function setUp(): void
    {
        $this->root = $this->createTemporaryDirectory('sign-in-prune');
        foreach (['log', 'db'] as $directory) {
            mkdir($this->root . '/' . $directory);
        }
        putenv('TABULARR_DB_PATH');
        putenv(AppDataRoot::ENV_VAR . '=' . $this->root);
        // A served request launches the background runner, which would inherit the pipe this
        // separate process reports through and hold the run open.
        putenv(BackgroundSupervisor::DISABLED_ENV . '=1');
        AppDataRoot::resetForTests();
        BootError::setStderrSink(static function (string $line): void {});
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $this->writeConfig();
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

    public function testLoadingTheConnectionsPageDropsExpiredSignInsFromTheSessionFile(): void
    {
        $kernel = new WebKernel();
        $kernel->warmRuntimeBootstrap();
        self::assertSame(200, $kernel->handle(new Request('GET', '/settings/connections'))->getStatusCode());
        $id = session_id();
        self::assertIsString($id);
        self::assertNotSame('', $id);
        $file = session_save_path() . '/sess_' . $id;

        session_id($id);
        session_start();
        $_SESSION['connection_sign_ins'] = [
            'expired-sign-in' => ['type' => 'plex', 'base_url' => '', 'web_url' => '', 'client_id' => 'c', 'state' => ['pin' => 'expired-pin'], 'expires' => time() - 1],
        ];
        $_SESSION['connection_key_grants'] = [
            'expired-grant' => ['type' => 'plex', 'targets' => ['t'], 'key' => 'expired-token', 'sign_in' => 'a', 'held' => [], 'expires' => time() - 1],
            'fresh-grant'   => ['type' => 'plex', 'targets' => ['t'], 'key' => 'fresh-token', 'sign_in' => 'b', 'held' => [], 'expires' => time() + 600],
        ];
        session_write_close();
        self::assertStringContainsString('expired-token', (string) file_get_contents($file));

        $_COOKIE[session_name()] = $id;
        $response = $kernel->handle(new Request('GET', '/settings/connections'));

        self::assertSame(200, $response->getStatusCode());
        self::assertCount(1, $response->afterSendWork(), 'a server that does not answer holds no page load');
        self::assertSame($id, session_id());
        $stored = (string) file_get_contents($file);
        self::assertStringNotContainsString('expired-token', $stored);
        self::assertStringNotContainsString('expired-pin', $stored);
        self::assertStringContainsString('fresh-token', $stored);
    }

    public function testARefusedRequestDropsWhatTheEndedSessionHeld(): void
    {
        $kernel = new WebKernel();
        $kernel->warmRuntimeBootstrap();
        self::assertSame(200, $kernel->handle(new Request('GET', '/settings/connections'))->getStatusCode());
        $id = (string) session_id();
        $file = session_save_path() . '/sess_' . $id;
        session_id($id);
        session_start();
        $_SESSION['connection_key_grants'] = [
            'fresh-grant' => ['type' => 'plex', 'targets' => ['t'], 'key' => 'held-token', 'sign_in' => 'b', 'held' => [], 'expires' => time() + 600],
        ];
        session_write_close();
        $this->writeConfig('forms');
        $kernel = new WebKernel();
        $kernel->warmRuntimeBootstrap();

        $_COOKIE[session_name()] = $id;
        $response = $kernel->handle(new Request('GET', '/settings/connections'));
        self::assertNotSame(200, $response->getStatusCode());
        self::assertCount(1, $response->afterSendWork());
        session_write_close();

        self::assertSame($id, session_id());
        self::assertStringNotContainsString('held-token', (string) file_get_contents($file));
    }

    /** A POST holds the session for its whole request, and the work after its response does not. */
    public function testAPostDropsWhatExpiredAndTheWorkAfterItHoldsNoSession(): void
    {
        $kernel = new WebKernel();
        $kernel->warmRuntimeBootstrap();
        self::assertSame(200, $kernel->handle(new Request('GET', '/settings/connections'))->getStatusCode());
        $id = (string) session_id();
        session_id($id);
        session_start();
        $_SESSION['connection_key_grants'] = [
            'expired-grant' => ['type' => 'plex', 'targets' => ['t'], 'key' => 'expired-token', 'sign_in' => 'a', 'held' => [], 'expires' => time() - 1],
        ];
        $token = $_SESSION['_csrf_token'] ?? null;
        self::assertIsString($token);
        session_write_close();

        $_COOKIE[session_name()] = $id;
        $request = new Request('POST', '/settings/connections/sign-in/cancel', [], ['x-csrf-token' => $token], ['sign_in' => '', 'grants' => []]);
        $response = $kernel->handle($request);
        self::assertSame(200, $response->getStatusCode(), $response->getBody());
        self::assertCount(1, $response->afterSendWork());
        self::assertSame(PHP_SESSION_ACTIVE, session_status());

        $during = null;
        $kernel->runAfterSend($request, Response::json([])->afterSend(static function () use (&$during): void {
            $during = session_status();
        }));

        self::assertSame(PHP_SESSION_NONE, $during);
        self::assertStringNotContainsString('expired-token', (string) file_get_contents(session_save_path() . '/sess_' . $id));
    }

    private function writeConfig(string $signIn = 'none'): void
    {
        $template = (new ConfigDocumentLoader())->load(dirname(__DIR__, 3) . '/src/Config/.config.json.template');
        if ($template->isFailure()) {
            self::fail('The bundled config template is unreadable: ' . $template->getMessage());
        }

        $config = $template->getValue();
        $global = is_array($config['global_config'] ?? null) ? $config['global_config'] : [];
        $global['security_authentication_method'] = $signIn;
        $global['security_authentication_required'] = 'enabled';
        $global['log_dir'] = $this->root . '/log';
        $global['db_dir'] = $this->root . '/db';
        $config['global_config'] = $global;
        $config['libraries'] = [];
        $config['connections'] = [];

        file_put_contents($this->root . '/config.json', (string) json_encode($config, JSON_PRETTY_PRINT));
    }
}
