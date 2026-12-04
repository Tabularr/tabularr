<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Api;

use App\Config\AppDataRoot;
use App\Config\Loading\ConfigDocumentLoader;
use App\Core\Background\BackgroundSupervisor;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\BootError;
use App\Core\Logging\Logger;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\RequestLogContext;
use App\Kernel\Bootstrap;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Security\CommonPasswords;
use App\Web\Security\PasswordHasher;
use App\Web\WebKernel;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\Web\OpenApiResponseValidator;

/**
 * Both credentials reach `/api/v1` through the real kernel, and every kernel refusal there is
 * problem details rather than a login redirect. See docs/API.md "Authentication". A path
 * no route serves under `/api/v1/` or `/hooks/` is problem details too, not the UI's page.
 *
 * A token request starts no session and skips CSRF. A browser request passes the session gate
 * and the CSRF check as a UI route does, and holds every scope.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class V1KernelCredentialsTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string TOKEN = 'tbr_v1_kernel_status_token';

    private string $root;

    private ?Bootstrap $bootstrap = null;

    protected function setUp(): void
    {
        $this->root = $this->createTemporaryDirectory('v1-credentials');
        foreach (['log', 'db'] as $directory) {
            mkdir($this->root . '/' . $directory);
        }
        putenv('TABULARR_DB_PATH');
        putenv(AppDataRoot::ENV_VAR . '=' . $this->root);
        putenv(BackgroundSupervisor::DISABLED_ENV . '=1');
        AppDataRoot::resetForTests();
        BootError::setStderrSink(static function (string $line): void {});
        unset($_SERVER['HTTP_X_FORWARDED_FOR'], $_SERVER['HTTP_X_REAL_IP'], $_SERVER['HTTP_FORWARDED']);
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    }

    protected function tearDown(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
        // The container holds the log files and the databases open, and on Windows an open
        // handle refuses the unlink that removes the data root after this method.
        $logger = $this->bootstrap?->getContainer()->get(LoggerInterface::class);
        if ($logger instanceof Logger) {
            $logger->closeFileSinks();
        }
        $this->bootstrap = null;
        gc_collect_cycles();
        BootError::setStderrSink(null);
        putenv(BackgroundSupervisor::DISABLED_ENV);
        putenv(AppDataRoot::ENV_VAR);
        AppDataRoot::resetForTests();
    }

    public function testATokenReachesTheApiWithItsScopesAndNoSession(): void
    {
        $kernel = $this->boot(['security_authentication_method' => 'forms'], 'system:read,tasks:read');

        $response = $kernel->handle(new Request('GET', '/api/v1/system/status', [], ['Authorization' => 'Bearer ' . self::TOKEN]));

        self::assertSame(200, $response->getStatusCode(), $response->getBody());
        self::assertSame(['type' => 'token', 'name' => 'Script', 'scopes' => ['system:read', 'tasks:read']], $this->caller($response));
        OpenApiResponseValidator::assertMatches($response, '/system/status', 'GET');
        self::assertNotSame(PHP_SESSION_ACTIVE, session_status());
        self::assertSame([], glob($this->root . '/runtime/sessions/sess_*') ?: []);
    }

    public function testATokenWithoutTheScopeIsForbidden(): void
    {
        $kernel = $this->boot(['security_authentication_method' => 'forms'], 'tasks:read');

        $response = $kernel->handle(new Request('GET', '/api/v1/system/status', [], ['Authorization' => 'Bearer ' . self::TOKEN]));

        self::assertSame(403, $response->getStatusCode());
        self::assertSame('forbidden', $this->body($response)['code']);
        OpenApiResponseValidator::assertMatches($response, '/system/status', 'GET');
    }

    public function testABrowserWithoutASessionGetsProblemDetailsRatherThanALoginRedirect(): void
    {
        $kernel = $this->boot(['security_authentication_method' => 'forms']);

        $response = $kernel->handle(new Request('GET', '/api/v1/system/status'));

        self::assertSame(401, $response->getStatusCode());
        self::assertSame('unauthenticated', $this->body($response)['code']);
        OpenApiResponseValidator::assertMatches($response, '/system/status', 'GET');
    }

    public function testTheSessionHoldsEveryScope(): void
    {
        $kernel = $this->boot(['security_authentication_method' => 'none']);

        $response = $kernel->handle(new Request('GET', '/api/v1/system/status'));

        self::assertSame(200, $response->getStatusCode(), $response->getBody());
        self::assertSame('session', $this->caller($response)['type']);
        OpenApiResponseValidator::assertMatches($response, '/system/status', 'GET');
    }

    public function testABrowserWriteWithoutTheCsrfTokenIsRefusedAsAProblem(): void
    {
        $kernel = $this->boot(['security_authentication_method' => 'none']);

        $response = $kernel->handle(new Request('POST', '/api/v1/tasks', [], ['Content-Type' => 'application/json']));

        self::assertSame(403, $response->getStatusCode());
        self::assertStringStartsWith('application/problem+json', $response->getHeaders()['Content-Type'] ?? '');
        self::assertSame('csrf_failed', $this->body($response)['code']);
    }

    public function testTheDescriptionIsServedToAnybody(): void
    {
        $kernel = $this->boot(['security_authentication_method' => 'forms']);

        $response = $kernel->handle(new Request('GET', '/api/v1/openapi.json'));

        self::assertSame(200, $response->getStatusCode());
        OpenApiResponseValidator::assertMatches($response, '/openapi.json', 'GET');
    }

    /** A missing endpoint answers problem details, and a path called with the wrong method names its methods. */
    public function testAMissingEndpointIsAProblemRatherThanThePage(): void
    {
        $kernel = $this->boot(['security_authentication_method' => 'forms'], 'system:read');
        $bearer = ['Authorization' => 'Bearer ' . self::TOKEN];

        $missing = $kernel->handle(new Request('GET', '/api/v1/system/statuses', [], $bearer));
        $wrongMethod = $kernel->handle(new Request('DELETE', '/api/v1/jobs/7', [], $bearer));
        $hook = $kernel->handle(new Request('POST', '/hooks/trigger/7', [], ['Content-Type' => 'application/json']));

        foreach ([[$missing, 404, 'not_found'], [$wrongMethod, 405, 'method_not_allowed'], [$hook, 404, 'not_found']] as [$response, $status, $code]) {
            self::assertSame($status, $response->getStatusCode(), $response->getBody());
            self::assertStringStartsWith('application/problem+json', $response->getHeaders()['Content-Type'] ?? '');
            self::assertSame($code, $this->body($response)['code']);
            self::assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $response->getHeaders()['X-Request-Id'] ?? '');
        }
        self::assertSame('GET', $wrongMethod->getHeaders()['Allow'] ?? null);
    }

    /**
     * Two requests through one kernel each name their own id on the lines they write, and
     * no id stays behind once a request returns. Worker mode serves every request from one
     * kernel, so a leftover id would label the next request's lines. See API.md "Response shape".
     */
    public function testEachRequestsLogLinesNameItsOwnId(): void
    {
        $kernel = $this->boot(['security_authentication_method' => 'forms'], 'tasks:read');

        $first = $kernel->handle(new Request('GET', '/api/v1/system/status', [], ['Authorization' => 'Bearer tbr_v1_first_unknown']));
        $second = $kernel->handle(new Request('GET', '/api/v1/system/status', [], ['Authorization' => 'Bearer tbr_v1_second_unknown']));

        $firstId = $first->getHeaders()['X-Request-Id'] ?? '';
        $secondId = $second->getHeaders()['X-Request-Id'] ?? '';
        self::assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $firstId);
        self::assertNotSame($firstId, $secondId);

        $refusals = array_values(array_filter(
            explode("\n", $this->logText()),
            static fn(string $line): bool => str_contains($line, 'API token refused'),
        ));
        self::assertNotSame([], $refusals, 'The refusals reached no log file, so the search below would pass on nothing.');
        foreach ($refusals as $line) {
            self::assertMatchesRegularExpression('/\[req=(' . $firstId . '|' . $secondId . ')\] /', $line);
        }
        // Each refusal lands in app.log and in the script's own log, so the two ids split the
        // lines evenly.
        self::assertCount(intdiv(count($refusals), 2), preg_grep('/\[req=' . $firstId . '\] /', $refusals) ?: []);
        self::assertCount(intdiv(count($refusals), 2), preg_grep('/\[req=' . $secondId . '\] /', $refusals) ?: []);

        $context = $this->bootstrap?->getContainer()->get(RequestLogContext::class);
        self::assertInstanceOf(RequestLogContext::class, $context);
        self::assertSame('', $context->requestId());
    }

    /**
     * Boots a kernel on a fresh data root with an account, and a token holding `$scopes`
     * when it is given.
     *
     * @param array<string, string> $global
     */
    private function boot(array $global, ?string $scopes = null): WebKernel
    {
        $this->writeConfig($global);
        $this->bootstrap = new Bootstrap();
        $kernel = new WebKernel($this->bootstrap);
        $kernel->warmRuntimeBootstrap();

        $database = new SqliteConnection($this->root . '/db/tabularr.db');
        $user = $database->prepare(
            'INSERT INTO users (username, password_hash, session_generation, created_at, updated_at)
                  VALUES (:username, :hash, 1, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)',
        );
        self::assertNotFalse($user);
        $user->bindValue(':username', 'owner', SQLITE3_TEXT);
        $user->bindValue(':hash', (new PasswordHasher(new CommonPasswords()))->hash('correct horse battery'), SQLITE3_TEXT);
        self::assertNotFalse($user->execute());
        if ($scopes !== null) {
            $token = $database->prepare("INSERT INTO api_tokens (label, token, scopes) VALUES ('Script', :token, :scopes)");
            self::assertNotFalse($token);
            $token->bindValue(':token', self::TOKEN, SQLITE3_TEXT);
            $token->bindValue(':scopes', $scopes, SQLITE3_TEXT);
            self::assertNotFalse($token->execute());
        }
        $database->close();

        return $kernel;
    }

    /** @return array<string, mixed> */
    private function body(Response $response): array
    {
        $body = json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($body);

        /** @var array<string, mixed> */
        return $body;
    }

    /** @return array<string, mixed> */
    private function caller(Response $response): array
    {
        $data = $this->body($response)['data'] ?? null;
        self::assertIsArray($data);
        $caller = $data['caller'] ?? null;
        self::assertIsArray($caller);

        /** @var array<string, mixed> */
        return $caller;
    }

    /** Every log file the kernel wrote under this test's data root, concatenated. */
    private function logText(): string
    {
        $text = '';
        foreach (glob($this->root . '/log/*.log') ?: [] as $file) {
            $text .= (string) file_get_contents($file) . "\n";
        }

        return $text;
    }

    /** @param array<string, string> $overrides */
    private function writeConfig(array $overrides): void
    {
        $template = (new ConfigDocumentLoader())->load(dirname(__DIR__, 4) . '/src/Config/.config.json.template');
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
