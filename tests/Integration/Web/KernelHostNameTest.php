<?php

declare(strict_types=1);

namespace Tests\Integration\Web;

use App\Auth\SessionLifetime;
use App\Config\AppDataRoot;
use App\Config\Loading\ConfigDocumentLoader;
use App\Core\Background\BackgroundSupervisor;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\BootError;
use App\Kernel\Bootstrap;
use App\Web\Http\Request;
use App\Web\Security\AppHostNames;
use App\Web\Security\CommonPasswords;
use App\Web\Security\HostNameGuard;
use App\Web\Security\PasswordHasher;
use App\Web\Security\RefusedHostNames;
use App\Web\WebKernel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The host-name check through the real kernel, on a fresh data root.
 *
 * A request under a name that is not the app's own is refused before the session, so it gets
 * no session, no token and no hub cookie. A signed-in session under a name proves the name,
 * because a browser sends that cookie only to the name that issued it.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class KernelHostNameTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string SESSION_ID = 'hostnamecheck0123456789abcdefghij';

    private const string TOKEN = 'tbr_kernel_host_name_token';

    private string $root;

    private string $savePathBefore = '';

    protected function setUp(): void
    {
        $this->root = $this->createTemporaryDirectory('host-names');
        foreach (['log', 'db'] as $directory) {
            mkdir($this->root . '/' . $directory);
        }
        putenv('TABULARR_DB_PATH');
        putenv(AppDataRoot::ENV_VAR . '=' . $this->root);
        putenv(BackgroundSupervisor::DISABLED_ENV . '=1');
        AppDataRoot::resetForTests();
        BootError::setStderrSink(static function (string $line): void {});
        unset($_SERVER['HTTP_X_FORWARDED_FOR'], $_SERVER['HTTP_X_REAL_IP'], $_SERVER['HTTP_FORWARDED']);
        $_SERVER['REMOTE_ADDR'] = '192.168.1.20';
        $savePath = ini_get('session.save_path');
        $this->savePathBefore = $savePath === false ? '' : $savePath;
        ini_set('session.save_path', '');
    }

    protected function tearDown(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
        unset($_COOKIE[\App\Web\WebKernel::sessionCookieName()]);
        BootError::setStderrSink(null);
        ini_set('session.save_path', $this->savePathBefore);
        putenv(BackgroundSupervisor::DISABLED_ENV);
        putenv(AppDataRoot::ENV_VAR);
        AppDataRoot::resetForTests();
    }

    /** @return iterable<string, array{string}> */
    public static function ownNames(): iterable
    {
        yield 'an address' => ['192.168.1.56:7676'];
        yield 'localhost' => ['localhost:7676'];
        yield 'a listed name' => ['nas.lan:7676'];
        yield 'the Tabularr Address host' => ['media.example.com'];
    }

    /** Sign-in off, the shipped default, serves the app under its own names. */
    #[DataProvider('ownNames')]
    public function testAnOwnNameIsServed(string $host): void
    {
        $kernel = $this->boot([AppHostNames::SETTING => 'nas.lan', 'server.app_address' => 'https://media.example.com']);

        self::assertSame(200, $kernel->handle(new Request('GET', '/settings/security', [], ['Host' => $host]))->getStatusCode());
    }

    /**
     * Under sign-in off a page under a borrowed name gets the refusal alone, with no session,
     * no token and no hub cookie, and the Security page lists the name.
     */
    public function testABorrowedNameIsRefusedWithNothingOfTheApp(): void
    {
        $kernel = $this->boot([]);

        $page = $kernel->handle(new Request('GET', '/settings/security', [], ['Host' => 'app.sa.test:7676']));
        $launch = $kernel->handle(new Request('POST', '/api/v1/tasks/02abd637/run', [], ['Host' => 'app.sa.test:7676', 'Accept' => 'application/json']));

        self::assertSame(403, $page->getStatusCode());
        self::assertStringContainsString('Unknown Host Name', $page->getBody());
        self::assertStringNotContainsStringIgnoringCase('csrf', $page->getBody());
        self::assertSame('nosniff', $page->getHeaders()['X-Content-Type-Options'] ?? null);
        self::assertSame(403, $launch->getStatusCode());
        self::assertStringContainsString(HostNameGuard::REFUSED_CODE, $launch->getBody());
        self::assertNotSame(PHP_SESSION_ACTIVE, session_status());
        self::assertSame([], $this->sessionFiles());
        self::assertSame(['app.sa.test'], (new RefusedHostNames($this->root . '/runtime/' . RefusedHostNames::FILE_NAME))->names());
    }

    /** A session cookie that is not signed in does not prove a name, and the refusal leaves no session behind. */
    public function testASessionThatIsNotSignedInDoesNotTeachTheName(): void
    {
        $kernel = $this->boot(['security_authentication_method' => 'forms'], true);
        $this->plantSession([]);

        $response = $kernel->handle($this->withCookie('tabularr.example.com'));

        self::assertSame(403, $response->getStatusCode());
        self::assertSame('', $this->storedList());
    }

    /**
     * A cookie that names no session is refused under a borrowed name and leaves no session
     * file, so a client sending one per request cannot fill the disk.
     */
    public function testACookieNamingNoSessionLeavesNoSessionFile(): void
    {
        $kernel = $this->boot(['security_authentication_method' => 'forms'], true);
        $_COOKIE[\App\Web\WebKernel::sessionCookieName()] = self::SESSION_ID;

        $response = $kernel->handle($this->withCookie('app.sa.test:7676'));

        self::assertSame(403, $response->getStatusCode());
        self::assertSame([], $this->sessionFiles());
        self::assertNotSame(PHP_SESSION_ACTIVE, session_status());
    }

    /** A session that existed before a refused request under a borrowed name is kept. */
    public function testARefusalKeepsASessionThatExistedBefore(): void
    {
        $kernel = $this->boot(['security_authentication_method' => 'forms'], true);
        $this->plantSession([]);

        $response = $kernel->handle($this->withCookie('app.sa.test:7676'));

        self::assertSame(403, $response->getStatusCode());
        self::assertSame([$this->root . '/runtime/sessions/sess_' . self::SESSION_ID], $this->sessionFiles());
    }

    /** A signed-in session under a name the app was opened by before adds the name and is served. */
    public function testASignedInSessionTeachesTheName(): void
    {
        $kernel = $this->boot(['security_authentication_method' => 'forms'], true);
        $this->plantSession([
            SessionLifetime::KEY_USER_ID    => 1,
            SessionLifetime::KEY_GENERATION => 1,
            SessionLifetime::KEY_LAST_SEEN  => time(),
            SessionLifetime::KEY_STARTED_AT => time(),
        ]);

        $response = $kernel->handle($this->withCookie('Tabularr.Example.com:7676'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('tabularr.example.com', $this->storedList());
    }

    /**
     * A script that sends a valid API token is served under a name the app does not know, as a
     * Compose service name or `host.docker.internal`, starts no session and adds no name.
     */
    public function testAValidApiTokenIsServedUnderAnyNameAndAddsNone(): void
    {
        $kernel = $this->boot(['security_authentication_method' => 'forms'], true, 'system:read');

        $response = $kernel->handle(new Request('GET', '/api/v1/system/status', [], ['Host' => 'tabularr:7676', 'Authorization' => 'Bearer ' . self::TOKEN]));

        self::assertSame(200, $response->getStatusCode(), $response->getBody());
        self::assertSame('', $this->storedList());
        self::assertSame([], (new RefusedHostNames($this->root . '/runtime/' . RefusedHostNames::FILE_NAME))->names());
        self::assertNotSame(PHP_SESSION_ACTIVE, session_status());
        self::assertSame([], $this->sessionFiles());
    }

    /** A hook's Basic credentials with the username `token` count as its token under any name. */
    public function testAHookTokenInBasicCredentialsIsServedUnderAnyName(): void
    {
        $kernel = $this->boot(['security_authentication_method' => 'forms'], true, 'triggers:fire');

        $response = $kernel->handle(new Request('GET', '/hooks/stats', [], [
            'Host'          => 'tabularr:7676',
            'Authorization' => 'Basic ' . base64_encode('token:' . self::TOKEN),
        ]));

        self::assertNotSame(403, $response->getStatusCode(), $response->getBody());
        self::assertStringNotContainsString(HostNameGuard::REFUSED_CODE, $response->getBody());
    }

    /** A wrong token, or a valid one on a page that does not take tokens, is refused as if it carried none. */
    public function testATokenThatDoesNotAuthenticateIsRefused(): void
    {
        $kernel = $this->boot(['security_authentication_method' => 'forms'], true, 'system:read');

        $wrong = $kernel->handle(new Request('GET', '/api/v1/system/status', [], ['Host' => 'tabularr:7676', 'Authorization' => 'Bearer tbr_not_a_token']));
        $page = $kernel->handle(new Request('GET', '/settings/security', [], ['Host' => 'tabularr:7676', 'Authorization' => 'Bearer ' . self::TOKEN]));

        self::assertSame(403, $wrong->getStatusCode());
        self::assertStringContainsString(HostNameGuard::REFUSED_CODE, $wrong->getBody());
        self::assertSame(403, $page->getStatusCode());
        self::assertStringContainsString('Unknown Host Name', $page->getBody());
    }

    /** A signed-in session cookie that rides along with a valid token adds no name. */
    public function testASignedInSessionBesideAValidTokenAddsNoName(): void
    {
        $kernel = $this->boot(['security_authentication_method' => 'forms'], true, 'system:read');
        $this->plantSession([
            SessionLifetime::KEY_USER_ID    => 1,
            SessionLifetime::KEY_GENERATION => 1,
            SessionLifetime::KEY_LAST_SEEN  => time(),
            SessionLifetime::KEY_STARTED_AT => time(),
        ]);

        $response = $kernel->handle(new Request('GET', '/api/v1/system/status', [], [
            'Host'          => 'tabularr.example.com',
            'Authorization' => 'Bearer ' . self::TOKEN,
            'Cookie'        => \App\Web\WebKernel::sessionCookieName() . '=' . self::SESSION_ID,
        ]));

        self::assertSame(200, $response->getStatusCode(), $response->getBody());
        self::assertSame('', $this->storedList());
    }

    /**
     * Boots a kernel on a fresh data root whose config.json holds `$global` over the template,
     * with an account when asked and a token holding `$tokenScopes` when it names any.
     *
     * @param array<string, string> $global
     */
    private function boot(array $global, bool $withAccount = false, string $tokenScopes = ''): WebKernel
    {
        $template = (new ConfigDocumentLoader())->load(dirname(__DIR__, 3) . '/src/Config/.config.json.template');
        if ($template->isFailure()) {
            self::fail('The bundled config template is unreadable: ' . $template->getMessage());
        }
        $config = $template->getValue();
        $base = is_array($config['global_config'] ?? null) ? $config['global_config'] : [];
        $base['log_dir'] = $this->root . '/log';
        $base['db_dir'] = $this->root . '/db';
        $config['global_config'] = array_merge($base, $global);
        $config['libraries'] = [];
        $config['connections'] = [];
        file_put_contents($this->root . '/config.json', (string) json_encode($config, JSON_PRETTY_PRINT));

        $kernel = new WebKernel(new Bootstrap());
        $kernel->warmRuntimeBootstrap();
        if ($withAccount) {
            $database = new SqliteConnection($this->root . '/db/tabularr.db');
            $insert = $database->prepare(
                'INSERT INTO users (username, password_hash, session_generation, created_at, updated_at)
                      VALUES (:username, :hash, 1, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)',
            );
            self::assertNotFalse($insert);
            $insert->bindValue(':username', 'owner', SQLITE3_TEXT);
            $insert->bindValue(':hash', (new PasswordHasher(new CommonPasswords()))->hash('correct horse battery'), SQLITE3_TEXT);
            self::assertNotFalse($insert->execute());
            if ($tokenScopes !== '') {
                $token = $database->prepare("INSERT INTO api_tokens (label, token, scopes) VALUES ('Script', :token, :scopes)");
                self::assertNotFalse($token);
                $token->bindValue(':token', self::TOKEN, SQLITE3_TEXT);
                $token->bindValue(':scopes', $tokenScopes, SQLITE3_TEXT);
                self::assertNotFalse($token->execute());
            }
            $database->close();
        }

        return $kernel;
    }

    /**
     * Writes a session file the kernel will find under {@see SESSION_ID}, as a browser's earlier
     * visit under the name left it.
     *
     * @param array<string, int> $values
     */
    private function plantSession(array $values): void
    {
        $sessions = $this->root . '/runtime/sessions';
        if (!is_dir($sessions)) {
            mkdir($sessions, 0775, true);
        }
        file_put_contents($sessions . '/sess_' . self::SESSION_ID, $this->encodeSession($values + ['_csrf_token' => 'x']));
        $_COOKIE[\App\Web\WebKernel::sessionCookieName()] = self::SESSION_ID;
    }

    /** @param array<string, int|string> $values */
    private function encodeSession(array $values): string
    {
        $encoded = '';
        foreach ($values as $key => $value) {
            $encoded .= $key . '|' . serialize($value);
        }

        return $encoded;
    }

    private function withCookie(string $host): Request
    {
        return new Request('GET', '/settings/security', [], ['Host' => $host, 'Cookie' => \App\Web\WebKernel::sessionCookieName() . '=' . self::SESSION_ID]);
    }

    private function storedList(): string
    {
        $document = json_decode((string) file_get_contents($this->root . '/config.json'), true);
        $value = is_array($document) && is_array($document['global_config'] ?? null) ? ($document['global_config'][AppHostNames::SETTING] ?? '') : '';

        return is_string($value) ? $value : '';
    }

    /** @return list<string> */
    private function sessionFiles(): array
    {
        $found = glob($this->root . '/runtime/sessions/sess_*');

        return is_array($found) ? $found : [];
    }
}
