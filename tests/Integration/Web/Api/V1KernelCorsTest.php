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
use App\Kernel\Bootstrap;
use App\Web\Http\Request;
use App\Web\Security\ApiCors;
use App\Web\Security\CommonPasswords;
use App\Web\Security\PasswordHasher;
use App\Web\WebKernel;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\Web\OpenApiResponseValidator;

/**
 * A web page on a listed origin reads `/api/v1` from a browser through the real kernel, and
 * every other origin, path and install answers as it did before the setting existed.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class V1KernelCorsTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string TOKEN = 'tbr_v1_kernel_cors_token';

    private const string ORIGIN = 'https://tools.example.com';

    private string $root;

    private ?Bootstrap $bootstrap = null;

    protected function setUp(): void
    {
        $this->root = $this->createTemporaryDirectory('v1-cors');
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

    public function testAListedOriginReadsAnAnswerAndARefusal(): void
    {
        $kernel = $this->boot(['security_authentication_method' => 'forms', 'security_api_allowed_origins' => self::ORIGIN . '/, https://other.example.com']);

        $answer = $kernel->handle(new Request('GET', '/api/v1/system/status', [], ['Authorization' => 'Bearer ' . self::TOKEN, 'Origin' => self::ORIGIN]));
        $refusal = $kernel->handle(new Request('GET', '/api/v1/system/status', [], ['Origin' => self::ORIGIN]));

        self::assertSame(200, $answer->getStatusCode(), $answer->getBody());
        OpenApiResponseValidator::assertMatches($answer, '/system/status', 'GET');
        foreach ([$answer, $refusal] as $response) {
            self::assertSame(self::ORIGIN, $response->getHeaders()['Access-Control-Allow-Origin'] ?? null);
            self::assertSame('Origin', $response->getHeaders()['Vary'] ?? null);
            self::assertSame(implode(', ', ApiCors::EXPOSED_HEADERS), $response->getHeaders()['Access-Control-Expose-Headers'] ?? null);
            self::assertArrayNotHasKey('Access-Control-Allow-Credentials', $response->getHeaders());
        }
        self::assertSame(401, $refusal->getStatusCode());
    }

    public function testAnOriginOffTheListReadsNothing(): void
    {
        $kernel = $this->boot(['security_authentication_method' => 'forms', 'security_api_allowed_origins' => self::ORIGIN]);

        foreach (['https://evil.example.com', 'http://tools.example.com', 'https://tools.example.com:8443', 'null'] as $origin) {
            $response = $kernel->handle(new Request('GET', '/api/v1/system/status', [], ['Authorization' => 'Bearer ' . self::TOKEN, 'Origin' => $origin]));
            self::assertSame(200, $response->getStatusCode());
            self::assertArrayNotHasKey('Access-Control-Allow-Origin', $response->getHeaders(), $origin);
            self::assertSame('Origin', $response->getHeaders()['Vary'] ?? null);
        }
    }

    public function testAPreflightIsAnsweredBeforeTheSessionAndTheSignIn(): void
    {
        $kernel = $this->boot(['security_authentication_method' => 'forms', 'security_api_allowed_origins' => self::ORIGIN]);
        $preflight = ['Origin' => self::ORIGIN, 'Access-Control-Request-Method' => 'POST', 'Access-Control-Request-Headers' => 'authorization, content-type, idempotency-key'];

        $listed = $kernel->handle(new Request('OPTIONS', '/api/v1/jobs', [], $preflight));
        $unlisted = $kernel->handle(new Request('OPTIONS', '/api/v1/jobs', [], ['Origin' => 'https://evil.example.com'] + $preflight));

        self::assertSame([204, ''], [$listed->getStatusCode(), $listed->getBody()]);
        self::assertSame([
            'Access-Control-Allow-Origin'  => self::ORIGIN,
            'Access-Control-Allow-Methods' => 'GET, HEAD, POST, PATCH, DELETE',
            'Access-Control-Allow-Headers' => 'Authorization, Content-Type, Idempotency-Key, Range',
            'Access-Control-Max-Age'       => '600',
        ], array_intersect_key($listed->getHeaders(), array_flip(['Access-Control-Allow-Origin', 'Access-Control-Allow-Methods', 'Access-Control-Allow-Headers', 'Access-Control-Max-Age'])));
        self::assertSame(204, $unlisted->getStatusCode());
        self::assertArrayNotHasKey('Access-Control-Allow-Origin', $unlisted->getHeaders());
        self::assertNotSame(PHP_SESSION_ACTIVE, session_status());
        self::assertSame([], glob($this->root . '/runtime/sessions/sess_*') ?: []);
    }

    public function testWithNoOriginListedTheApiAnswersAsBefore(): void
    {
        $kernel = $this->boot(['security_authentication_method' => 'none']);

        $response = $kernel->handle(new Request('GET', '/api/v1/system/status', [], ['Origin' => self::ORIGIN]));
        $plainOptions = $kernel->handle(new Request('OPTIONS', '/api/v1/jobs'));

        self::assertSame(200, $response->getStatusCode());
        self::assertArrayNotHasKey('Access-Control-Allow-Origin', $response->getHeaders());
        self::assertArrayNotHasKey('Vary', $response->getHeaders());
        self::assertSame(405, $plainOptions->getStatusCode());
    }

    public function testTheHealthProbeAndTheUiRoutesNeverAnswerAnOrigin(): void
    {
        $kernel = $this->boot(['security_authentication_method' => 'none', 'security_api_allowed_origins' => self::ORIGIN]);

        foreach (['/api/health', '/settings/security'] as $path) {
            $response = $kernel->handle(new Request('GET', $path, [], ['Origin' => self::ORIGIN]));
            self::assertArrayNotHasKey('Access-Control-Allow-Origin', $response->getHeaders(), $path);
        }
    }

    /** @param array<string, string> $global */
    private function boot(array $global): WebKernel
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
        $token = $database->prepare("INSERT INTO api_tokens (label, token, scopes) VALUES ('Script', :token, 'system:read')");
        self::assertNotFalse($token);
        $token->bindValue(':token', self::TOKEN, SQLITE3_TEXT);
        self::assertNotFalse($token->execute());
        $database->close();

        return $kernel;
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
