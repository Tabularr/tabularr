<?php

declare(strict_types=1);

namespace Tests\Integration\Web;

use App\Auth\ApiTokenService;
use App\Auth\UserRepository;
use App\Config\AppDataRoot;
use App\Config\Deployment\ClaimCodeFile;
use App\Config\Deployment\ClaimCodeSwitch;
use App\Config\Loading\ConfigDocumentLoader;
use App\Config\SettingsRegistry;
use App\Core\Background\BackgroundSupervisor;
use App\Core\Diagnostics\FreedHeap;
use App\Core\Http\InputNulByteRefusals;
use App\Core\Logging\BootError;
use App\Kernel\Bootstrap;
use App\Web\Http\Request;
use App\Web\WebKernel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A body past a limit through the real kernel, on a fresh data root.
 *
 * A signed-out caller's body is never decoded past the signed-out limit, and a signed-in one's
 * only when there is memory for it. Separate processes keep each data root, and each lowered
 * memory limit, out of the rest of the run.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class KernelOversizedBodyTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $root;

    private string $savePathBefore = '';

    private ?Bootstrap $bootstrap = null;

    protected function setUp(): void
    {
        $this->root = $this->createTemporaryDirectory('oversized-body');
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
        // The kernel's databases close with it, before the data root under them is removed.
        $this->bootstrap = null;
        BootError::setStderrSink(null);
        ini_set('session.save_path', $this->savePathBefore);
        putenv(BackgroundSupervisor::DISABLED_ENV);
        putenv(AppDataRoot::ENV_VAR);
        AppDataRoot::resetForTests();
    }

    /** An anonymous POST past the limit is refused unread, before sign-in, with no session. */
    public function testAnOversizedBodyIsRefusedBeforeSignIn(): void
    {
        $kernel = $this->boot();
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';

        $response = $kernel->handle(self::request('/ui/media/selection/summary', SettingsRegistry::REQUEST_BODY_MAX_BYTES + 1));

        self::assertSame(413, $response->getStatusCode());
        self::assertStringContainsString('"code":"content_too_large"', $response->getBody());
        self::assertNotSame(PHP_SESSION_ACTIVE, session_status(), 'The request started a session.');
        self::assertSame([], glob($this->root . '/runtime/sessions/sess_*'), 'The request left a session file.');
    }

    /** @return iterable<string, array{string}> */
    public static function problemPaths(): iterable
    {
        yield 'the public API' => ['/api/v1/jobs'];
        yield 'a hook'         => ['/hooks/triggers/1'];
    }

    /** The public API and the hooks answer problem details. */
    #[DataProvider('problemPaths')]
    public function testThePublicApiAnswersAProblem(string $path): void
    {
        $kernel = $this->boot();
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';

        $response = $kernel->handle(self::request($path, SettingsRegistry::REQUEST_BODY_MAX_BYTES + 1));

        self::assertSame(413, $response->getStatusCode());
        self::assertStringStartsWith('application/problem+json', $response->getHeaders()['Content-Type'] ?? '');
        $problem = json_decode($response->getBody(), true);
        self::assertIsArray($problem);
        self::assertSame(
            ['Content Too Large', 413, 'content_too_large', 'The request body is larger than 8 MB, the most Tabularr reads.'],
            [$problem['title'] ?? null, $problem['status'] ?? null, $problem['code'] ?? null, $problem['detail'] ?? null],
        );
    }

    /**
     * The blocks that a very large request emptied go back to the operating system once it is
     * answered, because a web worker never ends its script, which is when PHP gives them back itself.
     *
     * The worker has answered a request before, as a started worker has built its router, because the
     * router and every controller it builds take about 45 MB, and built inside the emptied blocks they
     * keep a share of them that changes with how the heap happens to lie.
     */
    public function testTheHeapAVeryLargeRequestFreedIsGivenBack(): void
    {
        $kernel = $this->boot();
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $health = static fn(): Request => Request::fromInputs(['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/api/health'], [], [], ['Accept' => 'application/json'], static fn(): string => '');
        $kernel->handle($health());
        $plan = [];
        for ($i = 0; $i < 100_000; $i++) {
            $plan[] = str_repeat('p', 1_000) . $i;
        }
        unset($plan);
        self::assertGreaterThan(FreedHeap::WORTH_GIVING_BACK_BYTES, memory_get_usage(true) - memory_get_usage(), 'PHP holds the emptied blocks.');

        $kernel->handle($health());

        self::assertLessThan(FreedHeap::WORTH_GIVING_BACK_BYTES, memory_get_usage(true) - memory_get_usage());
    }

    /** A client outside the network gets the gate's refusal, which says nothing of the body. */
    public function testTheNetworkGateAnswersFirst(): void
    {
        $kernel = $this->boot();
        $_SERVER['REMOTE_ADDR'] = '203.0.113.9';

        $response = $kernel->handle(self::request('/ui/media/selection/summary', SettingsRegistry::REQUEST_BODY_MAX_BYTES + 1));

        self::assertSame(403, $response->getStatusCode());
    }

    /** A body of the limit goes on to sign-in as before. */
    public function testABodyOfTheLimitGoesOnToSignIn(): void
    {
        $kernel = $this->boot();
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';

        $response = $kernel->handle(self::request('/ui/media/selection/summary', SettingsRegistry::REQUEST_BODY_MAX_BYTES));

        self::assertNotContains($response->getStatusCode(), [200, 413]);
    }

    /** @return iterable<string, array{string, string, array<string, string>, int}> */
    public static function signedOutRequests(): iterable
    {
        $token = ['Authorization' => 'Bearer not-a-token'];

        yield 'a page route' => ['forms', '/ui/media/selection/summary', [], 401];
        yield 'a hook with a token nobody minted' => ['forms', '/hooks/triggers/1', $token, 401];
        yield 'a hook with no token' => ['forms', '/hooks/triggers/1', [], 401];
        yield 'the public API with a token nobody minted' => ['forms', '/api/v1/jobs', $token, 401];
        yield 'the public API with no token' => ['forms', '/api/v1/jobs', [], 401];
        yield 'the idle release probe' => ['forms', '/ui/system/memory/idle-release', $token, 401];
        yield 'a hook of an install that asks for no sign-in' => ['none', '/hooks/triggers/1', $token, 401];
        yield 'the public API of one' => ['none', '/api/v1/jobs', $token, 401];
        yield 'the sign-in form' => ['forms', '/login', [], 413];
        yield 'a public path that reads no body' => ['forms', '/api/health', [], 413];
    }

    /**
     * A nested body a signed-out visitor sends is never decoded. Decoding it would run this
     * process out of memory, and the answer is the one the route gives a signed-out visitor.
     *
     * @param array<string, string> $headers
     */
    #[DataProvider('signedOutRequests')]
    public function testASignedOutVisitorCannotHaveANestedBodyDecoded(string $method, string $path, array $headers, int $status): void
    {
        $kernel = $this->boot($method);
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $body = self::nested();
        self::leaveMemory();

        $response = $kernel->handle(self::send($path, $body, $headers));

        self::assertSame($status, $response->getStatusCode(), $response->getBody());
    }

    /** The sign-in form takes a body of the signed-out limit, and its answer is about the form. */
    public function testTheSignInFormIsReadUpToTheSignedOutLimit(): void
    {
        $kernel = $this->boot();
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $limit = SettingsRegistry::REQUEST_BODY_SIGNED_OUT_MAX_BYTES;

        self::assertSame(403, $kernel->handle(self::send('/login', str_pad('{"username":"a"}', $limit)))->getStatusCode());
        $refused = $kernel->handle(self::send('/login', str_pad('{"username":"a"}', $limit + 1)));

        self::assertSame(413, $refused->getStatusCode());
        self::assertStringContainsString('64 KB', $refused->getBody());
        self::assertSame([], glob($this->root . '/runtime/sessions/sess_*'), 'The request left a session file.');
    }

    /** Before the claim nobody has proved anything, though the install asks for no sign-in yet. */
    public function testTheClaimFormOfAnUnclaimedInstallIsReadUpToTheSignedOutLimit(): void
    {
        $kernel = $this->boot('none');
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        // The claim code is off by default, and this is an install that turned it on.
        putenv(ClaimCodeSwitch::ENV_VAR . '=1');
        self::assertTrue(ClaimCodeFile::atDataRoot()->mint()->isSuccess());
        $limit = SettingsRegistry::REQUEST_BODY_SIGNED_OUT_MAX_BYTES;

        self::assertSame(403, $kernel->handle(self::send('/claim', str_pad('{"code":"a"}', $limit)))->getStatusCode());
        self::assertSame(413, $kernel->handle(self::send('/claim', str_pad('{"code":"a"}', $limit + 1)))->getStatusCode());
    }

    /** @return iterable<string, array{string}> */
    public static function heavyBodies(): iterable
    {
        yield 'nested lists' => ['nested'];
        yield 'form separators' => ['separators'];
    }

    /** A signed-in visitor's body that memory has no room for answers 413, and the process goes on. */
    #[DataProvider('heavyBodies')]
    public function testABodyThereIsNoMemoryForIsAnsweredToASignedInVisitor(string $shape): void
    {
        $kernel = $this->boot('none');
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $body = $shape === 'nested' ? self::nested() : str_repeat('&', 4_000_000);
        self::leaveMemory();

        $response = $kernel->handle(self::send('/ui/media/selection/summary', $body));

        self::assertSame(413, $response->getStatusCode());
        self::assertStringContainsString('"code":"content_too_large"', $response->getBody());
        self::assertStringContainsString('more memory to read than Tabularr has left', $response->getBody());
        self::assertSame(200, $kernel->handle(self::send('/ui/media/selection/summary', '{"files":[1],"folders":[]}'))->getStatusCode());
    }

    /** A signed-in visitor's select all is read, however far past the signed-out limit. */
    public function testASignedInVisitorsSelectAllIsRead(): void
    {
        $kernel = $this->boot('none');
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';

        $response = $kernel->handle(self::send('/ui/media/selection/summary', '{"files":[' . implode(',', range(1, 100_000)) . '],"folders":[]}'));

        self::assertSame(200, $response->getStatusCode());
    }

    /**
     * A text with a NUL byte in a body is left out where the request is taken in, the rest of the
     * request is handled, and the kernel logs the refusal under the request.
     */
    public function testATextWithANulByteIsLeftOutAndLoggedUnderTheRequest(): void
    {
        $kernel = $this->boot('none');
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';

        $response = $kernel->handle(self::send('/ui/media/selection/summary', '{"files":[1],"folders":["/media/a\u0000b"]}'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame([], InputNulByteRefusals::take(), 'The kernel left a refusal unlogged.');
        $log = implode('', array_map(static fn(string $file): string => (string) file_get_contents($file), glob($this->root . '/log/*') ?: []));
        self::assertStringContainsString('A field of the request POST /ui/media/selection/summary at `folders[0]`, /media/a\0b, holds a NUL byte', $log);
    }

    /** A valid token reads a body past the signed-out limit, on a route that names the fields it takes. */
    public function testAValidTokenReadsItsWholeBody(): void
    {
        $kernel = $this->boot();
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $body = '{"noSuchField":"' . str_repeat('a', SettingsRegistry::REQUEST_BODY_SIGNED_OUT_MAX_BYTES) . '"}';

        $response = $kernel->handle(self::send('/api/v1/jobs', $body, $this->tokenHeaders()));

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('noSuchField', $response->getBody());
    }

    /** A valid token's body that memory has no room for is a problem, and no endpoint acts on it as empty. */
    public function testABodyThereIsNoMemoryForIsAProblemToAValidToken(): void
    {
        $kernel = $this->boot();
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $headers = $this->tokenHeaders();
        $body = self::nested();
        self::leaveMemory();

        $response = $kernel->handle(self::send('/api/v1/jobs', $body, $headers));

        self::assertSame(413, $response->getStatusCode());
        self::assertStringContainsString('"code":"content_too_large"', $response->getBody());
        self::assertStringContainsString('more memory to read than Tabularr has left', $response->getBody());
    }

    /** Lists of one, which decode to some 50 times their bytes. */
    private static function nested(): string
    {
        return '[' . str_repeat('[1],', 800_000) . '[1]]';
    }

    /** Leaves this process less memory than {@see nested()} decodes to. */
    private static function leaveMemory(): void
    {
        ini_set('memory_limit', (string) (memory_get_usage(true) + 96 * 1024 * 1024));
    }

    /** @param array<string, string> $headers */
    private static function send(string $path, string $body, array $headers = []): Request
    {
        return Request::fromInputs(
            ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => $path, 'CONTENT_TYPE' => 'application/json', 'CONTENT_LENGTH' => (string) strlen($body)],
            [],
            [],
            $headers + ['Accept' => 'application/json'],
            static fn(int $maxBytes = PHP_INT_MAX): string => substr($body, 0, $maxBytes),
        );
    }

    /** @return array<string, string> */
    private function tokenHeaders(): array
    {
        $tokens = $this->bootstrap?->getContainer()->get(ApiTokenService::class);
        self::assertInstanceOf(ApiTokenService::class, $tokens);

        return ['Content-Type' => 'application/json', 'Authorization' => 'Bearer ' . $tokens->mint('probe', ['tasks:run'])->getValue()['token']];
    }

    private static function request(string $path, int $length): Request
    {
        return Request::fromInputs(
            ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => $path, 'CONTENT_TYPE' => 'application/json', 'CONTENT_LENGTH' => (string) $length],
            [],
            [],
            ['Accept' => 'application/json'],
            static fn(int $maxBytes = PHP_INT_MAX): string => '{"task_key":"c0ffee12"}',
        );
    }

    private function boot(string $method = 'forms'): WebKernel
    {
        $this->writeConfig(['security_authentication_method' => $method]);
        $this->bootstrap = new Bootstrap();
        $kernel = new WebKernel($this->bootstrap);
        $kernel->warmRuntimeBootstrap();
        $users = $this->bootstrap->getContainer()->get(UserRepository::class);
        self::assertInstanceOf(UserRepository::class, $users);
        self::assertTrue($users->upsertCredential('probe', 'no password matches this')->isSuccess());

        return $kernel;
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
