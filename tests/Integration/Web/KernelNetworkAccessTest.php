<?php

declare(strict_types=1);

namespace Tests\Integration\Web;

use App\Config\AppDataRoot;
use App\Config\Loading\ConfigDocumentLoader;
use App\Core\Background\BackgroundSupervisor;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\BootError;
use App\Kernel\Bootstrap;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Security\CommonPasswords;
use App\Web\Security\PasswordHasher;
use App\Web\Security\PublicRouteRegistry;
use App\Web\WebKernel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The network gate through the real kernel, on a fresh data root.
 *
 * Each case sets `REMOTE_ADDR` the way php -S and FrankenPHP both fill it, a bare address,
 * and reads the response and the session the kernel leaves behind. A refused request
 * starts no session, so it carries no cookie that names the app. Separate processes keep
 * each started session and data root out of the rest of the run.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class KernelNetworkAccessTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string REMOTE = '203.0.113.9';

    private string $root;

    private string $savePathBefore = '';

    protected function setUp(): void
    {
        $this->root = $this->createTemporaryDirectory('network-access');
        foreach (['log', 'db'] as $directory) {
            mkdir($this->root . '/' . $directory);
        }
        putenv('TABULARR_DB_PATH');
        putenv(AppDataRoot::ENV_VAR . '=' . $this->root);
        // A served request launches the background runner, which would inherit the pipe
        // this separate process reports through and hold the run open.
        putenv(BackgroundSupervisor::DISABLED_ENV . '=1');
        AppDataRoot::resetForTests();
        BootError::setStderrSink(static function (string $line): void {});
        unset($_SERVER['HTTP_X_FORWARDED_FOR'], $_SERVER['HTTP_X_REAL_IP'], $_SERVER['HTTP_FORWARDED']);
        // The kernel keeps a writable php.ini session folder, such as Debian's
        // /var/lib/php/sessions, over the data root's. The bundled runtime has no php.ini, so
        // its sessions go under the data root, where the assertions look.
        $savePath = ini_get('session.save_path');
        $this->savePathBefore = $savePath === false ? '' : $savePath;
        ini_set('session.save_path', '');
    }

    protected function tearDown(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
        BootError::setStderrSink(null);
        ini_set('session.save_path', $this->savePathBefore);
        putenv(BackgroundSupervisor::DISABLED_ENV);
        putenv(AppDataRoot::ENV_VAR);
        AppDataRoot::resetForTests();
    }

    /** @return iterable<string, array{Request, non-empty-string}> */
    public static function refusalShapes(): iterable
    {
        yield 'a page navigation'  => [new Request('GET', '/'), 'text/html'];
        yield 'an HTMX request'    => [new Request('GET', '/media', [], ['HX-Request' => 'true']), 'application/json'];
        yield 'a fetch for JSON'   => [new Request('GET', '/ui/media', [], ['Accept' => 'application/json']), 'application/json'];
        yield 'the external API'   => [new Request('GET', '/api/v1/tasks'), 'application/json'];
        yield 'the uptime probe'   => [new Request('GET', '/api/health'), 'application/json'];
        yield 'the login page'     => [new Request('GET', '/login'), 'text/html'];
        yield 'the migration poll' => [new Request('GET', '/migration-status', [], ['Accept' => 'application/json']), 'application/json'];
    }

    /**
     * A fresh install refuses a remote client on every path, in the shape the client reads.
     *
     * @param non-empty-string $contentType
     */
    #[DataProvider('refusalShapes')]
    public function testAFreshInstallRefusesARemoteClient(Request $request, string $contentType): void
    {
        $kernel = $this->boot([]);
        $_SERVER['REMOTE_ADDR'] = self::REMOTE;

        $response = $kernel->handle($request);

        self::assertSame(403, $response->getStatusCode());
        self::assertStringStartsWith($contentType, $response->getHeaders()['Content-Type'] ?? '');
        if ($contentType === 'application/json') {
            self::assertSame('remote_access_refused', $this->code($response));
        }
        $this->assertNoSession();
    }

    /** @return iterable<string, array{string, array<string, string>}> */
    public static function pathsServedWithoutASession(): iterable
    {
        yield 'the uptime probe'   => ['/api/health', []];
        yield 'the migration gate' => ['/migration-status', []];
        yield 'the API with a token' => ['/api/v1/tasks', ['Authorization' => 'Bearer tbr_unknown']];
    }

    /**
     * A local path the app answers without a session starts none and leaves no file.
     *
     * `session_start()` with `use_strict_mode` mints a `sess_*` file for every cookieless
     * request, and an uptime prober at ten-second intervals is 8,640 files a day.
     *
     * @param array<string, string> $headers
     */
    #[DataProvider('pathsServedWithoutASession')]
    public function testALocalPathServedWithoutASessionStartsNone(string $path, array $headers): void
    {
        $kernel = $this->boot([]);
        $_SERVER['REMOTE_ADDR'] = '192.168.1.20';
        $request = new Request('GET', $path, [], $headers);
        self::assertTrue((new PublicRouteRegistry())->servedWithoutSession($request), 'The registry names ' . $path);

        $response = $kernel->handle($request);

        self::assertNotSame(403, $response->getStatusCode());
        $this->assertNoSession();
    }

    /**
     * The sign-in page leaves no session file, because its form carries a token of its own.
     * A session per view let one client fill the disk with them.
     */
    public function testTheLoginPageLeavesNoSession(): void
    {
        $kernel = $this->boot(['security_authentication_method' => 'forms'], true);
        $_SERVER['REMOTE_ADDR'] = '::1';

        $response = $kernel->handle(new Request('GET', '/login'));

        self::assertSame(200, $response->getStatusCode());
        self::assertMatchesRegularExpression('/name="_csrf" value="[a-f0-9]{64}"/', $response->getBody());
        self::assertSame([], $this->sessionFiles(), '/login must leave no session.');
    }

    /** A request sign-in refuses leaves no session file behind. */
    public function testARefusedPageLeavesNoSession(): void
    {
        $kernel = $this->boot(['security_authentication_method' => 'forms'], true);
        $_SERVER['REMOTE_ADDR'] = '::1';

        self::assertSame(302, $kernel->handle(new Request('GET', '/media'))->getStatusCode());
        self::assertSame(302, $kernel->handle(new Request('GET', '/media', [], ['Cookie' => 'PHPSESSID=madeup']))->getStatusCode());
        self::assertSame([], $this->sessionFiles(), 'A refused request must leave no session.');
    }

    /** A failed sign-in leaves no session file, and a successful one keeps its session. */
    public function testOnlyASuccessfulSignInKeepsASession(): void
    {
        $kernel = $this->boot(['security_authentication_method' => 'forms'], true);
        $_SERVER['REMOTE_ADDR'] = '::1';
        $key = str_repeat('ab', 32);
        @mkdir($this->root . '/runtime', 0700, true);
        file_put_contents($this->root . '/runtime/' . \App\Web\Security\LoginFormToken::KEY_FILE, $key);
        $nonce = str_repeat('c', 32);
        $form = static fn(string $password): Request => new Request(
            'POST',
            '/login',
            [],
            ['Cookie' => \App\Web\Security\LoginFormToken::COOKIE . '=' . $nonce],
            ['_csrf' => hash_hmac('sha256', 'login-form|' . $nonce, $key), 'username' => 'owner', 'password' => $password],
        );

        $failed = $kernel->handle($form('not the password'));
        self::assertSame(401, $failed->getStatusCode());
        self::assertSame([], $this->sessionFiles(), 'A failed sign-in must leave no session.');

        $signedIn = $kernel->handle($form('correct horse battery'));
        self::assertSame(302, $signedIn->getStatusCode());
        session_write_close();
        self::assertCount(1, $this->sessionFiles(), 'A successful sign-in keeps its session.');
    }

    /** A local gated page is served as it was and keeps its session, where the app's state lives. */
    public function testALocalGatedPageIsServedWithASession(): void
    {
        $kernel = $this->boot([]);
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';

        self::assertSame(200, $kernel->handle(new Request('GET', '/settings/security'))->getStatusCode());
        self::assertCount(1, $this->sessionFiles(), '/settings/security must have a session.');
    }

    /** Anywhere with no password serves the token-checked API and refuses a remote browser. */
    public function testAnywhereWithoutAPasswordServesOnlyTheApi(): void
    {
        $kernel = $this->boot(['security_network_access' => 'anywhere']);
        $_SERVER['REMOTE_ADDR'] = self::REMOTE;

        $page = $kernel->handle(new Request('GET', '/media', [], ['Accept' => 'application/json']));
        self::assertSame(403, $page->getStatusCode());
        self::assertSame('remote_access_needs_password', $this->code($page));

        $api = $kernel->handle(new Request('GET', '/api/v1/tasks', [], ['Authorization' => 'Bearer tbr_unknown']));
        self::assertSame(401, $api->getStatusCode(), 'The API answers with its own token check.');

        $browser = $kernel->handle(new Request('GET', '/api/v1/tasks', [], ['Accept' => 'application/json']));
        self::assertSame(403, $browser->getStatusCode(), 'A remote browser on the API brings no token.');
    }

    /** Anywhere with a password hands a remote browser to the login page. */
    public function testAnywhereWithAPasswordSendsARemoteBrowserToSignIn(): void
    {
        $kernel = $this->boot(['security_network_access' => 'anywhere', 'security_authentication_method' => 'forms'], true);
        $_SERVER['REMOTE_ADDR'] = self::REMOTE;

        $page = $kernel->handle(new Request('GET', '/media'));
        self::assertSame(302, $page->getStatusCode());
        self::assertStringStartsWith('/login', $page->getHeaders()['Location'] ?? '');

        self::assertSame(200, $kernel->handle(new Request('GET', '/login'))->getStatusCode());
    }

    /** An allowed network is local for the gate and stays remote for sign-in. */
    public function testAnAllowedNetworkPassesTheGateAndStillSignsIn(): void
    {
        $kernel = $this->boot([
            'security_allowed_networks'        => '100.64.0.0/10',
            'security_authentication_method'   => 'forms',
            'security_authentication_required' => 'disabled_for_local_addresses',
        ], true);
        $_SERVER['REMOTE_ADDR'] = '100.101.102.103';

        $page = $kernel->handle(new Request('GET', '/media'));

        self::assertSame(302, $page->getStatusCode(), 'S5: an allowed network does not skip the password.');
    }

    /** A LAN peer forwarding for somebody, without being a trusted proxy, is remote. */
    public function testAForwardedHeaderFromAnUntrustedLanPeerIsRefused(): void
    {
        $kernel = $this->boot(['security_authentication_method' => 'forms', 'security_authentication_required' => 'disabled_for_local_addresses'], true);
        $_SERVER['REMOTE_ADDR'] = '192.168.1.20';
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '127.0.0.1';

        $response = $kernel->handle(new Request('GET', '/media', [], ['Accept' => 'application/json']));

        self::assertSame(403, $response->getStatusCode());
        self::assertSame('remote_access_refused', $this->code($response));
        $this->assertNoSession();
    }

    /**
     * Boots a kernel on a fresh data root whose config.json holds `$global` over the template.
     *
     * @param array<string, string> $global
     */
    private function boot(array $global, bool $withAccount = false): WebKernel
    {
        $this->writeConfig($global);
        $kernel = new WebKernel(new Bootstrap());
        $kernel->warmRuntimeBootstrap();
        if ($withAccount) {
            // The row upsertCredential() writes, so an enabled method has an account to ask for.
            $database = new SqliteConnection($this->root . '/db/tabularr.db');
            $insert = $database->prepare(
                'INSERT INTO users (username, password_hash, session_generation, created_at, updated_at)
                      VALUES (:username, :hash, 1, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)',
            );
            self::assertNotFalse($insert);
            $insert->bindValue(':username', 'owner', SQLITE3_TEXT);
            $insert->bindValue(':hash', (new PasswordHasher(new CommonPasswords()))->hash('correct horse battery'), SQLITE3_TEXT);
            self::assertNotFalse($insert->execute());
            $database->close();
        }

        return $kernel;
    }

    private function assertNoSession(): void
    {
        self::assertNotSame(PHP_SESSION_ACTIVE, session_status(), 'The request started a session.');
        self::assertSame([], $this->sessionFiles(), 'The request left a session file.');
    }

    /**
     * The session files under the data root. A GET closes its session before it is routed,
     * so the file rather than `session_status()` says whether the request had one.
     *
     * @return list<string>
     */
    private function sessionFiles(): array
    {
        $found = glob($this->root . '/runtime/sessions/sess_*');

        return is_array($found) ? $found : [];
    }

    private function code(Response $response): string
    {
        $body = json_decode($response->getBody(), true);
        self::assertIsArray($body, $response->getBody());

        return is_string($body['code'] ?? null) ? $body['code'] : '';
    }

    /** @param array<string, string> $overrides */
    private function writeConfig(array $overrides): void
    {
        $template = (new ConfigDocumentLoader())->load(dirname(__DIR__, 3) . '/src/Config/.config.json.template');
        if ($template->isFailure()) {
            self::fail('The bundled config template is unreadable: ' . $template->getMessage());
        }

        $config = $template->getValue();
        $global = is_array($config['global_config'] ?? null) ? $config['global_config'] : [];
        $global['log_dir'] = $this->root . '/log';
        $global['db_dir'] = $this->root . '/db';
        $config['global_config'] = array_merge($global, $overrides);
        $config['libraries'] = [];
        $config['connections'] = [];

        file_put_contents($this->root . '/config.json', (string) json_encode($config, JSON_PRETTY_PRINT));
    }
}
