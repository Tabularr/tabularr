<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Security;

use App\Auth\User;
use App\Auth\UserRepository;
use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Web\Http\Request;
use App\Web\Security\AuthGuard;
use App\Web\Security\AuthPolicyFactory;
use App\Web\Security\CommonPasswords;
use App\Web\Security\LoginRateLimiter;
use App\Web\Security\PasswordHasher;
use App\Web\Security\PublicRouteRegistry;
use App\Web\Security\SessionAuthenticator;
use App\Web\WebKernel;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * The Mercure subscriber cookie is issued to an authenticated request and to nothing else.
 *
 * The cookie carries `subscribe: ['*']`, which is every topic the app publishes: task
 * events, file paths and renames. It used to be issued on `$decision->allowed`, and
 * `AuthGuard` allows four paths to anybody, so `curl -D - /api/health` with no cookie came
 * back with a hub token. On an install running the `forms` method, anyone who could reach
 * the login page could open the hub and watch the library go by.
 *
 * Two halves, because the wiring and the decision fail in different places. The decision is
 * exercised for real below. The one line that reads it is pinned by reading the kernel, in
 * the shape {@see RouteCsrfCoverageTest} uses for the guard's position: a real dispatch
 * boots the container, spawns the background runner and opens a database, which is a great
 * deal of machinery for one `if`.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class KernelMercureCookieTest extends TestCase
{
    private UserRepository&Stub $userRepository;
    private LoginRateLimiter&Stub $loginRateLimiter;

    protected function setUp(): void
    {
        $_SESSION = [];
        $_SERVER['REMOTE_ADDR'] = '203.0.113.9';
        $_SERVER['QUERY_STRING'] = '';
        unset($_SERVER['HTTP_X_FORWARDED_FOR']);

        $this->userRepository = self::createStub(UserRepository::class);
        $this->userRepository->method('countAll')->willReturn(Result::successWithInt(1));

        $this->loginRateLimiter = self::createStub(LoginRateLimiter::class);
        $this->loginRateLimiter->method('check')->willReturn(Result::success('under threshold'));
    }

    /**
     * The paths anyone on the network can reach under the `forms` method.
     *
     * Each is allowed, and none of them is authenticated, which is the whole difference
     * this test exists for.
     */
    public function testAPublicPathIsAllowedWithoutBeingAuthenticated(): void
    {
        $guard = $this->guardWithNoSession();

        foreach (['/login', '/api/health', '/migration-status', '/api/v1/openapi.json', '/ui/system/tray-activity', '/hooks/triggers/12'] as $path) {
            $decision = $guard->guard(new Request('GET', $path));

            self::assertTrue($decision->allowed, $path . ' must stay reachable.');
            self::assertFalse(
                $decision->authenticated,
                $path . ' is served to anybody, so it must not be handed a hub subscription.',
            );
        }
    }

    /** A live session is what the cookie is for. */
    public function testASignedInRequestIsAuthenticated(): void
    {
        $sessionAuthenticator = self::createStub(SessionAuthenticator::class);
        $sessionAuthenticator->method('authenticate')->willReturn(new User(1, 'owner', 'hash', 3, null, '', ''));

        $decision = $this->guardWith($sessionAuthenticator)->guard(new Request('GET', '/media'));

        self::assertTrue($decision->allowed);
        self::assertTrue($decision->authenticated);
    }

    /** An anonymous request to a gated path is refused, and refused is not authenticated. */
    public function testARefusedRequestIsNotAuthenticated(): void
    {
        $decision = $this->guardWithNoSession()->guard(new Request('GET', '/media'));

        self::assertFalse($decision->allowed);
        self::assertFalse($decision->authenticated);
    }

    /**
     * The kernel reads `authenticated` rather than `allowed` before it issues the cookie, and issues
     * none for the Tabularr Metadata Provider's address, which no browser asks.
     *
     * A source read, because the alternative is a real dispatch, and the property being
     * asserted is that one `if` surrounds one call. Losing the condition reinstates the
     * exact bug: every assertion above would still pass, and every public route would carry
     * a hub token again.
     */
    public function testTheKernelIssuesTheCookieOnlyForAnAuthenticatedDecision(): void
    {
        $body = self::dispatchRequestBody();

        self::assertMatchesRegularExpression(
            '/if \(\$decision->authenticated && !\$request->hasAcceptedSecretPath\(\)\) \{\s*\$this->resolve\(\$container, [^)]*MercureSubscriberCookie::class\)->issue\(\);/',
            $body,
            'WebKernel::dispatchRequest() no longer gates the Mercure subscriber cookie on an '
            . 'authenticated decision outside the provider address, so a public route is handed a hub subscription again.',
        );
    }

    /** The body of `WebKernel::dispatchRequest()`, as source. */
    private static function dispatchRequestBody(): string
    {
        $dispatch = new ReflectionMethod(WebKernel::class, 'dispatchRequest');
        $file = $dispatch->getFileName();
        self::assertIsString($file);

        $lines = file($file);
        self::assertIsArray($lines);

        return implode('', array_slice(
            $lines,
            $dispatch->getStartLine() - 1,
            $dispatch->getEndLine() - $dispatch->getStartLine() + 1,
        ));
    }

    private function guardWithNoSession(): AuthGuard
    {
        $sessionAuthenticator = self::createStub(SessionAuthenticator::class);
        $sessionAuthenticator->method('authenticate')->willReturn(null);

        return $this->guardWith($sessionAuthenticator);
    }

    private function guardWith(SessionAuthenticator&Stub $sessionAuthenticator): AuthGuard
    {
        $config = self::createStub(Config::class);
        $config->method('getSecurityAuthenticationMethod')->willReturn('forms');
        $config->method('getSecurityAuthenticationRequired')->willReturn('enabled');
        $config->method('getSecurityTrustedProxies')->willReturn('');
        $config->method('settingInt')->willReturn(0);

        return new AuthGuard(
            new AuthPolicyFactory($config),
            new PublicRouteRegistry(),
            $sessionAuthenticator,
            $this->userRepository,
            new PasswordHasher(new CommonPasswords()),
            $this->loginRateLimiter,
            self::createStub(ResultHandler::class),
            self::createStub(LoggerInterface::class),
            new \App\Web\Security\LoopbackRelay(new \App\Core\Net\ThisMachineNames(new \Tests\Support\Clock\SettableMonotonicClock(), static fn(): array => []), self::createStub(\App\Config\Config::class), false),
            \Tests\Support\KnownBrowsers::at(\Tests\Support\UnusedTempPath::with('known-browser-', '.key')),
        );
    }
}
