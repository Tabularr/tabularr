<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Security;

use App\Auth\LoginAttemptRepository;
use App\Auth\User;
use App\Auth\UserRepository;
use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Web\Http\Request;
use App\Web\Security\AuthDecision;
use App\Web\Security\AuthGuard;
use App\Web\Security\AuthMethod;
use App\Web\Security\AuthPolicyFactory;
use App\Web\Security\CommonPasswords;
use App\Web\Security\KnownBrowser;
use App\Web\Security\LoginRateLimiter;
use App\Web\Security\PasswordHasher;
use App\Web\Security\PublicRouteRegistry;
use App\Web\Security\SessionAuthenticator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\UnusedTempPath;

/**
 * The access-control decision matrix. The heart of "no surface is reachable before
 * logging in".
 *
 * Every case here is a way the gate could wrongly say yes, or wrongly say no to
 * something that must keep working (the login page itself, the token-authenticated
 * external API).
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class AuthGuardTest extends TestCase
{
    private UserRepository&Stub $userRepository;
    private SessionAuthenticator&Stub $sessionAuthenticator;
    private LoginRateLimiter&Stub $loginRateLimiter;
    private string $knownBrowserKey;

    protected function setUp(): void
    {
        $this->knownBrowserKey = UnusedTempPath::with('known-browser-', '.key');
        $_SESSION = [];
        $_SERVER['REMOTE_ADDR'] = '203.0.113.9';
        $_SERVER['QUERY_STRING'] = '';
        unset($_SERVER['HTTP_X_FORWARDED_FOR']);

        $this->userRepository = self::createStub(UserRepository::class);
        $this->sessionAuthenticator = self::createStub(SessionAuthenticator::class);
        $this->loginRateLimiter = self::createStub(LoginRateLimiter::class);

        // An account exists and nobody is throttled unless a test says otherwise.
        $this->userRepository->method('countAll')->willReturn(Result::successWithInt(1));
        $this->sessionAuthenticator->method('authenticate')->willReturn(null);
        $this->loginRateLimiter->method('check')->willReturn(Result::success('under threshold'));
    }

    protected function tearDown(): void
    {
        UnusedTempPath::sweep($this->knownBrowserKey);
    }

    /** The builder catalog is registered and refuses an anonymous session. */
    public function testColumnCatalogRequiresASignedInSession(): void
    {
        $paths = array_column(\Tests\Support\Web\RegisteredRoutes::all(), 'path');
        self::assertContains('/ui/media/column-catalog', $paths);
        self::assertFalse($this->guardFor('forms', 'enabled')->guard($this->request('/ui/media/column-catalog'))->allowed);
        $session = self::createStub(SessionAuthenticator::class);
        $session->method('authenticate')->willReturn($this->user());
        self::assertTrue($this->guardFor('forms', 'enabled', $session)->guard($this->request('/ui/media/column-catalog'))->allowed);
    }

    /** The condition catalog is registered and refuses an anonymous session. */
    public function testConditionCatalogRequiresASignedInSession(): void
    {
        $paths = array_column(\Tests\Support\Web\RegisteredRoutes::all(), 'path');
        self::assertContains('/ui/media/condition-catalog', $paths);
        self::assertFalse($this->guardFor('forms', 'enabled')->guard($this->request('/ui/media/condition-catalog'))->allowed);
        $session = self::createStub(SessionAuthenticator::class);
        $session->method('authenticate')->willReturn($this->user());
        self::assertTrue($this->guardFor('forms', 'enabled', $session)->guard($this->request('/ui/media/condition-catalog'))->allowed);
    }

    // Authentication disabled

    public function testEverythingIsAllowedWhenAuthenticationIsOff(): void
    {
        $guard = $this->guardFor('none', 'enabled');

        foreach (['/', '/settings/security', '/ui/files/1/stream'] as $path) {
            self::assertTrue($guard->guard($this->request($path))->allowed, $path . ' with auth off');
        }
    }

    // Public routes

    public function testTheLoginPageAndHealthProbeStayReachable(): void
    {
        $guard = $this->guardFor('forms', 'enabled');

        self::assertTrue($guard->guard($this->request('/login'))->allowed);
        self::assertTrue($guard->guard($this->request('/api/health'))->allowed);
    }

    /**
     * The external API must not be session-gated: it authenticates per request with a
     * bearer token, and forcing it through here would turn a machine caller's clean
     * 401-with-JSON into an HTML login redirect no token could ever satisfy.
     */
    public function testATokenRequestToTheApiIsNotSessionGated(): void
    {
        $guard = $this->guardFor('forms', 'enabled');

        self::assertTrue($guard->guard(new Request('GET', '/api/v1/tasks', [], ['Authorization' => 'Bearer tbr_x']))->allowed);
        self::assertTrue($guard->guard($this->request('/hooks/triggers/12'))->allowed);
        self::assertTrue($guard->guard($this->request('/api/v1/openapi.json'))->allowed);
    }

    /** A request to the API without a Bearer token is a browser request and needs the session. */
    public function testABrowserRequestToTheApiIsSessionGated(): void
    {
        $guard = $this->guardFor('forms', 'enabled');

        self::assertFalse($guard->guard($this->request('/api/v1/tasks'))->allowed);
        self::assertFalse($guard->guard(new Request('GET', '/api/v1/tasks', [], ['Authorization' => 'Basic dG9rZW46eA==']))->allowed);
    }

    // The gate proper

    /** @return list<array{string}> */
    public static function protectedPathProvider(): array
    {
        return [
            ['/'],
            ['/media'],
            ['/settings/general'],
            ['/settings/security'],
            ['/ui/media'],
            ['/ui/files/1/serve'],
            ['/ui/files/1/stream'],
            ['/api/trash-files/serve'],
            ['/ui/media/rows/1'],
            ['/MediaCover/1/poster.jpg'],
            ['/ui/settings/api-tokens'],
        ];
    }

    #[DataProvider('protectedPathProvider')]
    public function testAnonymousCallersAreChallengedOnEveryProtectedPath(string $path): void
    {
        $decision = $this->guardFor('forms', 'enabled')->guard($this->request($path));

        self::assertFalse($decision->allowed, $path . ' must be gated');
        self::assertStringStartsWith('/login', $decision->loginUrl);
    }

    public function testAnAuthenticatedSessionIsAllowedThrough(): void
    {
        $sessionAuthenticator = self::createStub(SessionAuthenticator::class);
        $sessionAuthenticator->method('authenticate')->willReturn($this->user());

        $guard = $this->guardFor('forms', 'enabled', $sessionAuthenticator);

        self::assertTrue($guard->guard($this->request('/media'))->allowed);
    }

    /**
     * An open page renews its live-update token every 20 minutes by itself. Counting that as
     * use would keep a forgotten tab signed in past the idle timeout for ever.
     *
     * @return array<string, array{string, bool}>
     */
    public static function useOfTheApp(): array
    {
        return [
            'a page'                     => ['/media', true],
            'the csrf token read'        => ['/ui/session/csrf-token', true],
            'the live-update renewal'    => ['/ui/session/live-updates-token', false],
        ];
    }

    #[DataProvider('useOfTheApp')]
    public function testOnlyARequestThatIsUseMovesTheIdleDeadline(string $path, bool $isUse): void
    {
        $sessionAuthenticator = $this->createMock(SessionAuthenticator::class);
        $sessionAuthenticator->expects($this->once())->method('authenticate')
            ->with(self::anything(), self::anything(), $isUse)
            ->willReturn($this->user());

        self::assertTrue($this->guardFor('forms', 'enabled', $sessionAuthenticator)->guard($this->request($path))->allowed);
    }

    // Local-address exemption

    public function testLocalClientsSkipTheChallengeWhenTheExemptionIsOn(): void
    {
        $_SERVER['REMOTE_ADDR'] = '192.168.1.4';

        self::assertTrue($this->guardFor('forms', 'disabled_for_local_addresses')->guard($this->request('/media'))->allowed);
    }

    public function testRemoteClientsAreStillChallengedUnderTheLocalExemption(): void
    {
        $_SERVER['REMOTE_ADDR'] = '203.0.113.9';

        self::assertFalse($this->guardFor('forms', 'disabled_for_local_addresses')->guard($this->request('/media'))->allowed);
    }

    /**
     * The spoofing case, end to end through the guard: with no trusted proxies
     * configured, a forged X-Forwarded-For must not buy the local exemption.
     */
    public function testAForgedForwardedHeaderDoesNotBuyTheLocalExemption(): void
    {
        $_SERVER['REMOTE_ADDR'] = '203.0.113.9';
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '127.0.0.1';

        self::assertFalse($this->guardFor('forms', 'disabled_for_local_addresses')->guard($this->request('/media'))->allowed);
    }

    /**
     * A visitor that arrives from loopback asking for a name this computer does not use, as a
     * relay such as socat or `ssh -R` hands it in, signs in under the local exemption.
     */
    public function testAVisitorARelayOnThisComputerCarriesIsChallenged(): void
    {
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $relayed = new Request('GET', '/media', [], ['Host' => 'vps.example.net:7676']);

        self::assertFalse($this->guardFor('forms', 'disabled_for_local_addresses')->guard($relayed)->allowed);
        self::assertTrue($this->guardFor('forms', 'disabled_for_local_addresses')->guard($this->request('/media'))->allowed, 'a plain loopback visit stays exempt');
    }

    // Fail-closed

    /**
     * Authentication on with no account is only reachable by hand-editing
     * config.json. It must fail CLOSED. Falling open would turn a typo into "the app
     * is now public", which is the opposite of what the setting asked for.
     */
    public function testAuthenticationEnabledWithNoAccountRefusesEveryRequest(): void
    {
        $userRepository = self::createStub(UserRepository::class);
        $userRepository->method('countAll')->willReturn(Result::successWithInt(0));

        $decision = $this->guardFor('forms', 'enabled', null, $userRepository)->guard($this->request('/media'));

        self::assertFalse($decision->allowed);
        self::assertTrue($decision->isMisconfiguration());
    }

    /** A database error is not a way in either. */
    public function testAFailedAccountLookupAlsoFailsClosed(): void
    {
        $userRepository = self::createStub(UserRepository::class);
        $userRepository->method('countAll')->willReturn(Result::databaseFailure('db down'));

        $decision = $this->guardFor('forms', 'enabled', null, $userRepository)->guard($this->request('/media'));

        self::assertFalse($decision->allowed);
    }

    // returnUrl construction

    public function testTheReturnUrlPreservesThePathAndQuery(): void
    {
        $_SERVER['QUERY_STRING'] = 'path=%2Fmnt&view=tree';

        $decision = $this->guardFor('forms', 'enabled')->guard($this->request('/media'));

        self::assertSame('/login?returnUrl=' . rawurlencode('/media?path=%2Fmnt&view=tree'), $decision->loginUrl);
    }

    public function testTheRootPathGetsABareLoginUrl(): void
    {
        self::assertSame('/login', $this->guardFor('forms', 'enabled')->guard($this->request('/'))->loginUrl);
    }

    /**
     * A POST is not worth returning to. Replaying it as a GET after sign-in would at
     * best 404 and at worst hit a different action than the user asked for.
     */
    public function testANonGetRequestGetsABareLoginUrl(): void
    {
        $decision = $this->guardFor('forms', 'enabled')->guard(new Request('POST', '/ui/files/trash'));

        self::assertSame('/login', $decision->loginUrl);
    }

    // Basic

    public function testBasicMethodIssuesABasicChallenge(): void
    {
        $decision = $this->guardFor('basic', 'enabled')->guard($this->request('/media'));

        self::assertFalse($decision->allowed);
        self::assertTrue($decision->useBasicChallenge);
    }

    public function testFormsMethodDoesNotIssueABasicChallenge(): void
    {
        self::assertFalse($this->guardFor('forms', 'enabled')->guard($this->request('/media'))->useBasicChallenge);
    }

    public function testAValidBasicHeaderAuthenticates(): void
    {
        $hasher = new PasswordHasher(new CommonPasswords());
        $stored = new User(1, 'owner', $hasher->hash('s3cret-password'), 3, null, '', '');

        $userRepository = $this->createMock(UserRepository::class);
        $userRepository->method('countAll')->willReturn(Result::successWithInt(1));
        $userRepository->expects($this->atLeastOnce())->method('findByUsername')->with('owner')
            ->willReturn(Result::successWithObject($stored));
        $userRepository->method('touchLastLogin')->willReturn(Result::successWithInt(1));

        $sessionAuthenticator = $this->createMock(SessionAuthenticator::class);
        $sessionAuthenticator->method('authenticate')->willReturn(null);
        $sessionAuthenticator->expects($this->once())->method('establish');

        $request = new Request('GET', '/media', [], [
            'Authorization' => 'Basic ' . base64_encode('owner:s3cret-password'),
        ]);

        self::assertTrue($this->guardFor('basic', 'enabled', $sessionAuthenticator, $userRepository)->guard($request)->allowed);
    }

    public function testAWrongBasicPasswordIsRejected(): void
    {
        $hasher = new PasswordHasher(new CommonPasswords());
        $stored = new User(1, 'owner', $hasher->hash('s3cret-password'), 3, null, '', '');

        $userRepository = self::createStub(UserRepository::class);
        $userRepository->method('countAll')->willReturn(Result::successWithInt(1));
        $userRepository->method('findByUsername')->willReturn(Result::successWithObject($stored));

        $request = new Request('GET', '/media', [], [
            'Authorization' => 'Basic ' . base64_encode('owner:wrong'),
        ]);

        self::assertFalse($this->guardFor('basic', 'enabled', null, $userRepository)->guard($request)->allowed);
    }

    /**
     * The Basic header goes through the same rate limiter as the login form.
     * otherwise it is an unthrottled brute-force channel sitting right next to a
     * throttled one. And the check happens BEFORE the account lookup, so the limiter
     * cannot itself be used to probe which usernames exist.
     */
    public function testAThrottledAddressGetsA429NotAPasswordCheck(): void
    {
        $limiter = self::createStub(LoginRateLimiter::class);
        $limiter->method('check')->willReturn(Result::invalidArgumentFailure('Too many failed sign-in attempts.'));
        $limiter->method('retryAfterSeconds')->willReturn(900);

        $userRepository = $this->createMock(UserRepository::class);
        $userRepository->method('countAll')->willReturn(Result::successWithInt(1));
        $userRepository->expects($this->never())->method('findByUsername');

        $request = new Request('GET', '/media', [], [
            'Authorization' => 'Basic ' . base64_encode('owner:s3cret-password'),
        ]);

        $decision = $this->guardFor('basic', 'enabled', null, $userRepository, $limiter)->guard($request);

        self::assertFalse($decision->allowed);
        self::assertTrue($decision->isThrottled());
        self::assertSame(900, $decision->retryAfterSeconds);
        self::assertFalse($decision->isMisconfiguration(), 'a throttle is not the no-account 503');
        self::assertFalse($decision->useBasicChallenge, 'a WWW-Authenticate would invite the retry being refused');
    }

    public function testAWrongBasicPasswordCountsTowardTheThrottle(): void
    {
        $hasher = new PasswordHasher(new CommonPasswords());
        $stored = new User(1, 'owner', $hasher->hash('s3cret-password'), 3, null, '', '');

        $userRepository = self::createStub(UserRepository::class);
        $userRepository->method('countAll')->willReturn(Result::successWithInt(1));
        $userRepository->method('findByUsername')->willReturn(Result::successWithObject($stored));

        $limiter = $this->createMock(LoginRateLimiter::class);
        $limiter->method('check')->willReturn(Result::success('under threshold'));
        $limiter->expects($this->once())->method('recordFailure')->with('203.0.113.9', 'owner');

        $request = new Request('GET', '/media', [], [
            'Authorization' => 'Basic ' . base64_encode('owner:wrong'),
        ]);

        self::assertFalse($this->guardFor('basic', 'enabled', null, $userRepository, $limiter)->guard($request)->allowed);
    }

    public function testASuccessfulBasicLoginClearsTheFailureHistory(): void
    {
        $hasher = new PasswordHasher(new CommonPasswords());
        $stored = new User(1, 'owner', $hasher->hash('s3cret-password'), 3, null, '', '');

        $userRepository = self::createStub(UserRepository::class);
        $userRepository->method('countAll')->willReturn(Result::successWithInt(1));
        $userRepository->method('findByUsername')->willReturn(Result::successWithObject($stored));
        $userRepository->method('touchLastLogin')->willReturn(Result::successWithInt(1));

        $limiter = $this->createMock(LoginRateLimiter::class);
        $limiter->method('check')->willReturn(Result::success('under threshold'));
        $limiter->expects($this->once())->method('recordSuccess')->with('203.0.113.9', 'owner');

        $request = new Request('GET', '/media', [], [
            'Authorization' => 'Basic ' . base64_encode('owner:s3cret-password'),
        ]);

        self::assertTrue($this->guardFor('basic', 'enabled', null, $userRepository, $limiter)->guard($request)->allowed);
    }

    /**
     * A browser that signed in here by Basic before signs in again while the ceiling across
     * every address holds, and an unknown browser with the same password is refused.
     */
    public function testAKnownBrowserSignsInByBasicWhileTheCeilingHolds(): void
    {
        $attempts = self::createStub(LoginAttemptRepository::class);
        $attempts->method('countRecentFailures')->willReturn(Result::successWithInt(0));
        $attempts->method('countRecentFailuresOutside')->willReturn(Result::successWithInt(\App\Config\SettingsRegistry::LOGIN_GLOBAL_FAILURE_THRESHOLD));
        $attempts->method('record')->willReturn(Result::successWithInt(1));
        $attempts->method('clearFor')->willReturn(Result::successWithInt(0));
        $limiter = new LoginRateLimiter($attempts, self::createStub(ResultHandler::class), self::createStub(LoggerInterface::class));
        $userRepository = $this->repositoryWithOwner();
        $header = 'Basic ' . base64_encode('owner:s3cret-password');
        $cookie = KnownBrowser::COOKIE . '=' . \Tests\Support\KnownBrowsers::at($this->knownBrowserKey)->value(null);

        $unknown = $this->guardFor('basic', 'enabled', null, $userRepository, $limiter)
            ->guard(new Request('GET', '/media', [], ['Authorization' => $header]));
        $known = $this->guardFor('basic', 'enabled', null, $userRepository, $limiter)
            ->guard(new Request('GET', '/media', [], ['Authorization' => $header, 'Cookie' => $cookie]));

        self::assertTrue($unknown->isThrottled());
        self::assertTrue($known->allowed);
    }

    /** A Basic attempt from a known browser is checked and counted in that browser's bucket. */
    public function testABasicAttemptFromAKnownBrowserIsCountedInItsOwnBucket(): void
    {
        $knownBrowser = \Tests\Support\KnownBrowsers::at($this->knownBrowserKey);
        $value = (string) $knownBrowser->value(null);
        $id = explode('.', $value)[0];

        $limiter = $this->createMock(LoginRateLimiter::class);
        $limiter->expects($this->once())->method('check')->with('203.0.113.9', $id)->willReturn(Result::success('under threshold'));
        $limiter->expects($this->once())->method('recordFailure')->with('203.0.113.9', 'owner', $id);

        $decision = $this->guardFor('basic', 'enabled', null, $this->repositoryWithOwner(), $limiter, $knownBrowser)->guard(new Request('GET', '/media', [], [
            'Authorization' => 'Basic ' . base64_encode('owner:wrong'),
            'Cookie'        => KnownBrowser::COOKIE . '=' . $value,
        ]));

        self::assertFalse($decision->allowed);
    }

    /** A Basic sign-in marks its browser as known, with the cookie every path carries. */
    public function testABasicSignInMarksItsBrowserAsKnown(): void
    {
        $knownBrowser = $this->createMock(KnownBrowser::class);
        $knownBrowser->method('idFrom')->willReturn(null);
        $knownBrowser->expects($this->once())->method('issue')->with(null, false, AuthMethod::Basic);

        $decision = $this->guardFor('basic', 'enabled', null, $this->repositoryWithOwner(), null, $knownBrowser)->guard(new Request('GET', '/media', [], [
            'Authorization' => 'Basic ' . base64_encode('owner:s3cret-password'),
        ]));

        self::assertTrue($decision->allowed);
    }

    /**
     * An anonymous request with no Authorization header presents no credential, so it
     * must not pay the limiter's DB count. The challenge is free.
     */
    public function testARequestWithoutABasicHeaderNeverConsultsTheRateLimiter(): void
    {
        $limiter = $this->createMock(LoginRateLimiter::class);
        $limiter->expects($this->never())->method('check');

        $decision = $this->guardFor('basic', 'enabled', null, null, $limiter)->guard($this->request('/media'));

        self::assertFalse($decision->allowed);
        self::assertTrue($decision->useBasicChallenge);
    }

    /**
     * Pins the guard-clause ordering: an authenticated session is decided from its own
     * users read, without also paying the account-existence COUNT on every request.
     */
    public function testAnAuthenticatedSessionDoesNotPayTheAccountExistenceProbe(): void
    {
        $sessionAuthenticator = self::createStub(SessionAuthenticator::class);
        $sessionAuthenticator->method('authenticate')->willReturn($this->user());

        $userRepository = $this->createMock(UserRepository::class);
        $userRepository->expects($this->never())->method('countAll');

        self::assertTrue(
            $this->guardFor('forms', 'enabled', $sessionAuthenticator, $userRepository)->guard($this->request('/media'))->allowed,
        );
    }

    /** A Basic header must not be accepted when the method is Forms. */
    public function testABasicHeaderIsIgnoredUnderTheFormsMethod(): void
    {
        $hasher = new PasswordHasher(new CommonPasswords());
        $stored = new User(1, 'owner', $hasher->hash('s3cret-password'), 3, null, '', '');

        $userRepository = self::createStub(UserRepository::class);
        $userRepository->method('countAll')->willReturn(Result::successWithInt(1));
        $userRepository->method('findByUsername')->willReturn(Result::successWithObject($stored));

        $request = new Request('GET', '/media', [], [
            'Authorization' => 'Basic ' . base64_encode('owner:s3cret-password'),
        ]);

        self::assertFalse($this->guardFor('forms', 'enabled', null, $userRepository)->guard($request)->allowed);
    }

    // The Basic header itself

    /**
     * THE SCHEME NAME IS ANCHORED, AND THE ANCHOR IS THE WHOLE CHECK.
     *
     * `/^Basic\s+(.+)$/i` without its caret matches anywhere in the header, so
     * `Authorization: NotBasic <creds>`. Or a bearer token whose value happens to
     * contain the word. Is read as a Basic credential and gets a password verified
     * against it. The scheme a client names is the one it must be held to.
     *
     * Kills `AuthGuard.php:152:PregMatchRemoveCaret`.
     */
    public function testAnAuthorizationSchemeThatMerelyEndsInBasicIsNotBasic(): void
    {
        $userRepository = $this->createMock(UserRepository::class);
        $userRepository->method('countAll')->willReturn(Result::successWithInt(1));
        $userRepository->expects($this->never())->method('findByUsername');

        $request = new Request('GET', '/media', [], [
            'Authorization' => 'NotBasic ' . base64_encode('owner:s3cret-password'),
        ]);

        $decision = $this->guardFor('basic', 'enabled', null, $userRepository)->guard($request);

        self::assertFalse($decision->allowed);
        self::assertTrue($decision->useBasicChallenge, 'It falls through to the ordinary challenge.');
    }

    /**
     * …and the scheme is case-insensitive, which is not a nicety.
     *
     * RFC 9110 §11.1 makes the auth-scheme token case-insensitive, and clients spell it
     * `basic` in the wild (curl's own `--user` goes through a header some proxies
     * re-case). Dropping the `/i` turns those callers away with a challenge they already
     * answered, forever, and the log says only "not authenticated".
     *
     * Kills `AuthGuard.php:152:PregMatchRemoveFlags`.
     */
    public function testALowerCaseBasicSchemeIsAccepted(): void
    {
        self::assertTrue($this->guardWithStoredOwner('basic ' . base64_encode('owner:s3cret-password'))->allowed);
    }

    /**
     * Header values arrive padded often enough that every server trims them; this one
     * does its own trimming because the anchored pattern would otherwise refuse.
     *
     * Kills `AuthGuard.php:151:UnwrapTrim`.
     */
    public function testASurroundinglyPaddedAuthorizationHeaderIsStillRead(): void
    {
        self::assertTrue($this->guardWithStoredOwner("  Basic " . base64_encode('owner:s3cret-password') . "  ")->allowed);
    }

    /**
     * …AND THE `$` IS THE OTHER HALF OF THE ANCHOR.
     *
     * `(.+)` cannot cross a newline, so without the trailing `$` the pattern matches the
     * FIRST LINE of a multi-line header and ignores whatever follows. A header carrying
     * an embedded CRLF is malformed by construction. It is the shape a header-injection
     * attempt has. And a credential must not be read out of its first line as though
     * the rest were not there.
     *
     * Kills `AuthGuard.php:152:PregMatchRemoveDollar` (line 157 after this round).
     */
    public function testAnAuthorizationHeaderWithAnEmbeddedNewlineIsRefused(): void
    {
        $userRepository = $this->createMock(UserRepository::class);
        $userRepository->method('countAll')->willReturn(Result::successWithInt(1));
        $userRepository->expects($this->never())->method('findByUsername');

        $request = new Request('GET', '/media', [], [
            'Authorization' => "Basic " . base64_encode('owner:s3cret-password') . "\nX-Injected: 1",
        ]);

        self::assertFalse($this->guardFor('basic', 'enabled', null, $userRepository)->guard($request)->allowed);
    }

    /**
     * A DECODED CREDENTIAL WITH NO COLON MUST BE REFUSED, NOT DESTRUCTURED.
     *
     * `$decoded === false || !str_contains($decoded, ':')` is a disjunction because
     * either half alone is fatal: with the second dropped, `explode(':', $decoded, 2)`
     * yields one element and the list assignment reads an undefined index. An error
     * response, from an unauthenticated request, on data the client fully controls.
     *
     * Kills `AuthGuard.php:157:LogicalOr`.
     */
    public function testABasicPayloadWithNoColonIsRefusedRatherThanDestructured(): void
    {
        $userRepository = $this->createMock(UserRepository::class);
        $userRepository->method('countAll')->willReturn(Result::successWithInt(1));
        $userRepository->expects($this->never())->method('findByUsername');

        $request = new Request('GET', '/media', [], [
            'Authorization' => 'Basic ' . base64_encode('owner-without-a-colon'),
        ]);

        $decision = $this->guardFor('basic', 'enabled', null, $userRepository)->guard($request);

        self::assertFalse($decision->allowed);
        self::assertTrue($decision->useBasicChallenge);
    }

    /**
     * THE COLON THAT SPLITS THE CREDENTIAL IS THE FIRST ONE, AND ONLY THE FIRST.
     *
     * RFC 7617 forbids a colon in the *user-id* and says nothing about the password, so
     * `owner:pa:ss` is one user and one password. Splitting on every colon silently
     * authenticates against the prefix before the second one. The password `pa:ss` is
     * accepted when `pa` is typed, and refused when the real one is.
     *
     * Kills `AuthGuard.php:161:IncrementInteger`.
     */
    public function testAPasswordContainingAColonSurvivesTheSplit(): void
    {
        $hasher = new PasswordHasher(new CommonPasswords());
        $stored = new User(1, 'owner', $hasher->hash('pa:ss:word'), 3, null, '', '');

        $userRepository = self::createStub(UserRepository::class);
        $userRepository->method('countAll')->willReturn(Result::successWithInt(1));
        $userRepository->method('findByUsername')->willReturn(Result::successWithObject($stored));
        $userRepository->method('touchLastLogin')->willReturn(Result::successWithInt(1));

        $request = new Request('GET', '/media', [], [
            'Authorization' => 'Basic ' . base64_encode('owner:pa:ss:word'),
        ]);

        self::assertTrue($this->guardFor('basic', 'enabled', null, $userRepository)->guard($request)->allowed);
    }

    /**
     * The Basic path is a sign-in like any other, so it has to leave the same trace: an
     * owner whose only entry point is a script with a Basic header would otherwise show
     * "never signed in" on the Security page forever.
     *
     * Kills `AuthGuard.php:190:MethodCallRemoval`.
     */
    public function testASuccessfulBasicLoginStampsTheLastLoginTime(): void
    {
        $hasher = new PasswordHasher(new CommonPasswords());
        $stored = new User(1, 'owner', $hasher->hash('s3cret-password'), 3, null, '', '');

        $userRepository = $this->createMock(UserRepository::class);
        $userRepository->method('countAll')->willReturn(Result::successWithInt(1));
        $userRepository->method('findByUsername')->willReturn(Result::successWithObject($stored));
        $userRepository->expects($this->once())->method('touchLastLogin')->with(1)
            ->willReturn(Result::successWithInt(1));

        $request = new Request('GET', '/media', [], [
            'Authorization' => 'Basic ' . base64_encode('owner:s3cret-password'),
        ]);

        self::assertTrue($this->guardFor('basic', 'enabled', null, $userRepository)->guard($request)->allowed);
    }

    /**
     * The throttle refusal is a {@see Result} and must reach the log like every other
     * one. A 429 nobody can see in the log is a brute-force attempt nobody can see.
     *
     * Kills `AuthGuard.php:164:MethodCallRemoval`.
     */
    public function testTheThrottleRefusalIsLogged(): void
    {
        $limiter = self::createStub(LoginRateLimiter::class);
        $limiter->method('check')->willReturn(Result::invalidArgumentFailure('Too many failed sign-in attempts.'));
        $limiter->method('retryAfterSeconds')->willReturn(900);

        $logged = [];
        $resultHandler = self::createStub(ResultHandler::class);
        $resultHandler->method('log')->willReturnCallback(
            static function (Result $result) use (&$logged): void {
                $logged[] = $result->getMessage();
            },
        );

        $request = new Request('GET', '/media', [], [
            'Authorization' => 'Basic ' . base64_encode('owner:s3cret-password'),
        ]);

        $guard = new AuthGuard(
            new AuthPolicyFactory($this->configFor('basic', 'enabled')),
            new PublicRouteRegistry(),
            $this->sessionAuthenticator,
            $this->userRepository,
            new PasswordHasher(new CommonPasswords()),
            $limiter,
            $resultHandler,
            self::createStub(LoggerInterface::class),
            new \App\Web\Security\LoopbackRelay(new \App\Core\Net\ThisMachineNames(new \Tests\Support\Clock\SettableMonotonicClock(), static fn(): array => []), self::createStub(\App\Config\Config::class), false),
            \Tests\Support\KnownBrowsers::at($this->knownBrowserKey),
        );

        self::assertTrue($guard->guard($request)->isThrottled());
        self::assertContains('Too many failed sign-in attempts.', $logged);
    }

    /**
     * "I COULD NOT COUNT THE ACCOUNTS" IS THE MISCONFIGURED REFUSAL, NOT A LOGIN FORM.
     *
     * {@see testAFailedAccountLookupAlsoFailsClosed()} pins that the request is denied;
     * both answers deny it. The difference is what the operator is shown: flipping the
     * fail-closed `false` to `true` hands a database outage to the user as an ordinary
     * "please sign in", which no credential can satisfy, instead of the 503 whose whole
     * job is to say the server is not able to authenticate anyone right now.
     *
     * Kills `AuthGuard.php:200:FalseValue`.
     */
    public function testAFailedAccountCountIsReportedAsAMisconfigurationNotAChallenge(): void
    {
        $userRepository = self::createStub(UserRepository::class);
        $userRepository->method('countAll')->willReturn(Result::databaseFailure('db down'));

        $decision = $this->guardFor('forms', 'enabled', null, $userRepository)->guard($this->request('/media'));

        self::assertTrue($decision->isMisconfiguration());
        self::assertSame('', $decision->loginUrl, 'A misconfiguration has nowhere to send anybody.');
    }

    // Helpers

    /** The guard, with a real stored owner, run against one Authorization header. */
    private function guardWithStoredOwner(string $authorizationHeader): AuthDecision
    {
        $hasher = new PasswordHasher(new CommonPasswords());
        $stored = new User(1, 'owner', $hasher->hash('s3cret-password'), 3, null, '', '');

        $userRepository = self::createStub(UserRepository::class);
        $userRepository->method('countAll')->willReturn(Result::successWithInt(1));
        $userRepository->method('findByUsername')->willReturn(Result::successWithObject($stored));
        $userRepository->method('touchLastLogin')->willReturn(Result::successWithInt(1));

        $request = new Request('GET', '/media', [], ['Authorization' => $authorizationHeader]);

        return $this->guardFor('basic', 'enabled', null, $userRepository)->guard($request);
    }


    /** A users table holding the account `owner`, whose password is `s3cret-password`. */
    private function repositoryWithOwner(): UserRepository&Stub
    {
        $hasher = new PasswordHasher(new CommonPasswords());
        $userRepository = self::createStub(UserRepository::class);
        $userRepository->method('countAll')->willReturn(Result::successWithInt(1));
        $userRepository->method('findByUsername')->willReturn(Result::successWithObject(new User(1, 'owner', $hasher->hash('s3cret-password'), 3, null, '', '')));
        $userRepository->method('touchLastLogin')->willReturn(Result::successWithInt(1));

        return $userRepository;
    }

    private function request(string $path): Request
    {
        return new Request('GET', $path);
    }

    private function user(): User
    {
        return new User(1, 'owner', 'hash', 3, null, '', '');
    }

    private function guardFor(
        string                     $method,
        string                     $requirement,
        ?SessionAuthenticator      $sessionAuthenticator = null,
        ?UserRepository            $userRepository = null,
        ?LoginRateLimiter          $loginRateLimiter = null,
        ?KnownBrowser              $knownBrowser = null,
    ): AuthGuard {
        return new AuthGuard(
            new AuthPolicyFactory($this->configFor($method, $requirement)),
            new PublicRouteRegistry(),
            $sessionAuthenticator ?? $this->sessionAuthenticator,
            $userRepository ?? $this->userRepository,
            new PasswordHasher(new CommonPasswords()),
            $loginRateLimiter ?? $this->loginRateLimiter,
            self::createStub(ResultHandler::class),
            self::createStub(LoggerInterface::class),
            new \App\Web\Security\LoopbackRelay(new \App\Core\Net\ThisMachineNames(new \Tests\Support\Clock\SettableMonotonicClock(), static fn(): array => []), self::createStub(\App\Config\Config::class), false),
            $knownBrowser ?? \Tests\Support\KnownBrowsers::at($this->knownBrowserKey),
        );
    }

    private function configFor(string $method, string $requirement): Config&Stub
    {
        $config = self::createStub(Config::class);
        $config->method('getSecurityAuthenticationMethod')->willReturn($method);
        $config->method('getSecurityAuthenticationRequired')->willReturn($requirement);
        $config->method('getSecurityTrustedProxies')->willReturn('');
        $config->method('settingInt')->willReturn(0);

        return $config;
    }
}
