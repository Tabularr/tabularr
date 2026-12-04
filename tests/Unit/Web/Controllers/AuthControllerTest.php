<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Auth\LoginAttemptRepository;
use App\Auth\User;
use App\Auth\UserRepository;
use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Connections\Registry\SignIn\ConnectionPasswordSignInRegistry;
use App\Connections\Registry\SignIn\ConnectionSignInRegistry;
use App\Connections\Registry\SignIn\HeldSignIns;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Realtime\Mercure\MercureSettings;
use App\Web\Controllers\AuthController;
use App\Web\Http\Request;
use App\Web\Security\CommonPasswords;
use App\Web\Security\CsrfService;
use App\Web\Security\LoginRateLimiter;
use App\Web\Security\MercureSubscriberCookie;
use App\Web\Security\PasswordHasher;
use App\Web\Security\ReturnUrlSanitizer;
use App\Web\Security\SessionAuthenticator;
use App\Web\Services\ConnectionSignInSessions;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Connections\FakeKeyAtSaveSignIn;
use Tests\Support\Connections\FakePasswordSignIn;

/**
 * The login/logout endpoints.
 *
 * The security-relevant behaviors pinned here: a failed sign-in says the same thing
 * whoever you are, the rate limit is consulted before the account lookup, a success
 * regenerates the session id and rotates the CSRF token, and the returnUrl is
 * sanitized rather than trusted.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[AllowMockObjectsWithoutExpectations]
final class AuthControllerTest extends TestCase
{
    private const string PASSWORD = 's3cret-password';

    private UserRepository&MockObject $userRepository;
    private SessionAuthenticator&MockObject $sessionAuthenticator;
    private LoginAttemptRepository&MockObject $loginAttemptRepository;

    private ?\App\Web\Security\KnownBrowser $knownBrowser = null;
    private FakePasswordSignIn $passwordSignIn;
    private CsrfService&MockObject $csrfService;
    private ViewRenderer&Stub $viewRenderer;
    private string $method = 'forms';
    private FakeKeyAtSaveSignIn $jellyfin;

    /** @var list<array{string, string}> [type, sentence] per event the controller recorded. */
    private array $recordedEvents = [];

    /** @var list<string> */
    private array $warnings = [];

    protected function setUp(): void
    {
        $_SESSION = [];
        $this->jellyfin = new FakeKeyAtSaveSignIn();
        $this->passwordSignIn = new FakePasswordSignIn();
        $this->recordedEvents = [];
        $this->warnings = [];
        $_SERVER['REMOTE_ADDR'] = '203.0.113.9';
        $_SERVER['QUERY_STRING'] = '';

        $this->userRepository = $this->createMock(UserRepository::class);
        $this->sessionAuthenticator = $this->createMock(SessionAuthenticator::class);
        $this->loginAttemptRepository = $this->createMock(LoginAttemptRepository::class);
        $this->csrfService = $this->createMock(CsrfService::class);
        $this->csrfService->method('validateRequest')->willReturn(true);
        $this->csrfService->method('ensureSessionToken')->willReturn('csrf-token');

        // Render the injected variables back out so the tests can assert on them
        // without depending on the real template markup.
        $this->viewRenderer = self::createStub(ViewRenderer::class);
        $this->viewRenderer->method('render')->willReturnCallback(
            static fn(string $template, array $vars = []): string => $template . ' ' . json_encode($vars),
        );

        // No prior failures unless a test says otherwise.
        $this->loginAttemptRepository->method('countRecentFailures')->willReturn(Result::successWithInt(0));
        $this->loginAttemptRepository->method('countRecentFailuresOutside')->willReturn(Result::successWithInt(0));
        $this->loginAttemptRepository->method('record')->willReturn(Result::successWithInt(1));
        $this->loginAttemptRepository->method('clearFor')->willReturn(Result::successWithInt(0));
    }

    private function controller(): AuthController
    {
        $config = self::createStub(Config::class);
        $config->method('getSecurityAuthenticationMethod')->willReturn($this->method);
        $config->method('getSecurityAuthenticationRequired')->willReturn('enabled');
        $config->method('getSecurityTrustedProxies')->willReturn('');
        $config->method('settingInt')->willReturnCallback(
            static fn(string $key): int => $key === 'security.remember_me_days' ? 30 : 0,
        );

        $resultHandler = self::createStub(ResultHandler::class);
        $logger = self::createStub(LoggerInterface::class);
        $logger->method('warning')->willReturnCallback(function (string|array $message): void {
            $this->warnings[] = is_string($message) ? $message : '';
        });

        return new AuthController(
            $this->userRepository,
            new PasswordHasher(new CommonPasswords()),
            $this->sessionAuthenticator,
            new LoginRateLimiter($this->loginAttemptRepository, $resultHandler, $logger),
            new ReturnUrlSanitizer(),
            new \App\Web\Security\AuthPolicyFactory($config),
            $this->csrfService,
            $this->viewRenderer,
            $resultHandler,
            $logger,
            $config,
            new MercureSubscriberCookie(
                new MercureSettings('', null, null, false),
                $logger,
                new \App\Web\Security\AuthPolicyFactory($config),
            ),
            $this->spyRecorder(),
            new \App\Web\Security\PlainHttpVisitor(new \App\Web\Security\AuthPolicyFactory($config), $config),
            $this->knownBrowser ??= \Tests\Support\KnownBrowsers::at(\Tests\Support\UnusedTempPath::with('known-browser-', '.key')),
            new \App\Web\Security\LoginFormToken(\Tests\Support\UnusedTempPath::with('login-form-', '.key')),
            new ConnectionSignInSessions(
                new HeldSignIns(new ConnectionSignInRegistry(['jellyfin' => $this->jellyfin]), new ConnectionPasswordSignInRegistry(['jellyfin' => $this->passwordSignIn]), $resultHandler, self::createStub(\App\Core\Logging\LoggerInterface::class)),
                $resultHandler,
            ),
        );
    }

    /** Captures the sign-in events, which are the security domain's whole feed. */
    private function spyRecorder(): \App\Core\Events\EventRecorder
    {
        $recorder = self::createStub(\App\Core\Events\EventRecorder::class);
        $recorder->method('record')->willReturnCallback(
            function (\App\Core\Events\EventType $type, string $message): void {
                $this->recordedEvents[] = [$type->value, $message];
            },
        );

        return $recorder;
    }

    private function storedUser(): User
    {
        return new User(1, 'owner', password_hash(self::PASSWORD, PASSWORD_DEFAULT), 3, null, '', '');
    }

    /** @param array<string, string> $body */
    private function loginRequest(array $body = []): Request
    {
        return new Request('POST', '/login', [], [], array_merge([
            '_csrf'    => 'csrf-token',
            'username' => 'owner',
            'password' => self::PASSWORD,
        ], $body));
    }

    // GET /login

    public function testTheLoginPageRedirectsWhenAuthenticationIsDisabled(): void
    {
        $this->method = 'none';

        $response = $this->controller()->login(new Request('GET', '/login'));

        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/', $response->getHeaders()['Location']);
    }

    /** Already signed in? The form is pointless. Go where they were headed. */
    public function testTheLoginPageRedirectsAnAlreadyAuthenticatedVisitor(): void
    {
        $this->sessionAuthenticator->method('authenticate')->willReturn($this->storedUser());

        $response = $this->controller()->login(
            new Request('GET', '/login', ['returnUrl' => '/settings/security']),
        );

        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/settings/security', $response->getHeaders()['Location']);
    }

    public function testTheLoginPageRendersTheStandaloneAuthShell(): void
    {
        $this->sessionAuthenticator->method('authenticate')->willReturn(null);

        $response = $this->controller()->login(new Request('GET', '/login'));

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('layout-auth.php', $response->getBody());
        self::assertStringNotContainsString('"mercureUrl"', $response->getBody());
    }

    /** A visitor from outside served over plain HTTP is told so before typing a password. */
    public function testTheLoginPageWarnsAnOutsideVisitorOverPlainHttp(): void
    {
        $this->sessionAuthenticator->method('authenticate')->willReturn(null);

        $response = $this->controller()->login(new Request('GET', '/login'));

        self::assertStringContainsString('servedInClear\\":true', $response->getBody());
    }

    /** The same visitor over HTTPS sees no warning. */
    public function testTheLoginPageStaysQuietOverHttps(): void
    {
        $this->sessionAuthenticator->method('authenticate')->willReturn(null);
        $_SERVER['HTTPS'] = 'on';

        $response = $this->controller()->login(new Request('GET', '/login'));

        self::assertStringContainsString('servedInClear\\":false', $response->getBody());
    }

    /** An absolute returnUrl must not survive into the rendered form. */
    public function testTheLoginPageSanitizesTheReturnUrlItEchoes(): void
    {
        $this->sessionAuthenticator->method('authenticate')->willReturn(null);

        $response = $this->controller()->login(
            new Request('GET', '/login', ['returnUrl' => 'https://evil.tld']),
        );

        self::assertStringNotContainsString('evil.tld', $response->getBody());
    }

    // POST /login

    public function testASuccessfulLoginEstablishesTheSessionAndRotatesCsrf(): void
    {
        $this->userRepository->method('findByUsername')->willReturn(Result::successWithObject($this->storedUser()));
        $this->userRepository->method('touchLastLogin')->willReturn(Result::successWithInt(1));

        $this->sessionAuthenticator->expects($this->once())->method('establish');
        $this->csrfService->expects($this->once())->method('rotate');

        $response = $this->controller()->authenticate($this->loginRequest());

        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/', $response->getHeaders()['Location']);
    }

    public function testASuccessfulLoginHonorsASafeReturnUrl(): void
    {
        $this->userRepository->method('findByUsername')->willReturn(Result::successWithObject($this->storedUser()));
        $this->userRepository->method('touchLastLogin')->willReturn(Result::successWithInt(1));

        $response = $this->controller()->authenticate($this->loginRequest(['returnUrl' => '/settings/security']));

        self::assertSame('/settings/security', $response->getHeaders()['Location']);
    }

    /** @return list<array{string}> */
    public static function hostileReturnUrlProvider(): array
    {
        return [['https://evil.tld'], ['//evil.tld/x'], ['/login'], ['/logout'], ["/media\nX: y"]];
    }

    #[DataProvider('hostileReturnUrlProvider')]
    public function testASuccessfulLoginRefusesAHostileReturnUrl(string $hostile): void
    {
        $this->userRepository->method('findByUsername')->willReturn(Result::successWithObject($this->storedUser()));
        $this->userRepository->method('touchLastLogin')->willReturn(Result::successWithInt(1));

        $response = $this->controller()->authenticate($this->loginRequest(['returnUrl' => $hostile]));

        self::assertSame('/', $response->getHeaders()['Location'], $hostile . ' must not be a redirect target');
    }

    /**
     * The sign-in page drawn again for a form whose token expired has a fresh form, keeps the
     * username and the return address, says what happened, and signs nobody in.
     */
    public function testAnExpiredSignInFormDrawsTheSignInPageAgainWithAFreshForm(): void
    {
        $this->sessionAuthenticator->expects($this->never())->method('establish');
        $this->userRepository->expects($this->never())->method('findByUsername');

        $response = $this->controller()->render($this->loginRequest(['returnUrl' => '/settings/security']));

        self::assertSame(403, $response->getStatusCode());
        self::assertStringStartsWith('layout-auth.php ', $response->getBody());
        $layout = json_decode(substr($response->getBody(), strlen('layout-auth.php ')), true);
        self::assertIsArray($layout);
        $content = \App\Core\Utils\Cast::toString($layout['contentHtml'] ?? '');
        self::assertStringStartsWith('pages/login.php ', $content);
        $page = json_decode(substr($content, strlen('pages/login.php ')), true);
        self::assertIsArray($page);
        self::assertSame('The sign-in page had expired. Sign in again.', $page['notice'] ?? null);
        self::assertSame('', $page['error'] ?? null);
        self::assertSame('owner', $page['username'] ?? null);
        self::assertSame('/settings/security', $page['returnUrl'] ?? null);
        self::assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/', \App\Core\Utils\Cast::toString($page['csrfToken'] ?? ''), 'The form carries a fresh token.');
    }

    /** With sign-in off there is nothing to sign in to, so the page is not drawn again. */
    public function testAnExpiredSignInFormWithSignInOffGoesHome(): void
    {
        $this->method = 'none';

        $response = $this->controller()->render($this->loginRequest());

        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/', $response->getHeaders()['Location']);
    }

    public function testAWrongPasswordIsRejectedAndRecorded(): void
    {
        $this->userRepository->method('findByUsername')->willReturn(Result::successWithObject($this->storedUser()));
        $this->sessionAuthenticator->expects($this->never())->method('establish');
        $this->loginAttemptRepository->expects($this->atLeastOnce())
            ->method('record')
            ->with('203.0.113.9', 'owner', false)
            ->willReturn(Result::successWithInt(1));

        $response = $this->controller()->authenticate($this->loginRequest(['password' => 'wrong']));

        self::assertSame(401, $response->getStatusCode());
        self::assertStringContainsString('Incorrect username or password', $response->getBody());
    }

    /**
     * The message for an unknown username must be byte-identical to the one for a
     * wrong password, or the form becomes a username oracle.
     */
    public function testAnUnknownUsernameGivesTheSameMessageAsAWrongPassword(): void
    {
        $wrongPassword = $this->freshControllerFor(Result::successWithObject($this->storedUser()))
            ->authenticate($this->loginRequest(['password' => 'wrong']));

        $unknownUser = $this->freshControllerFor(Result::success('none'))
            ->authenticate($this->loginRequest(['username' => 'nobody', 'password' => 'wrong']));

        self::assertSame($wrongPassword->getStatusCode(), $unknownUser->getStatusCode());
        self::assertStringContainsString('Incorrect username or password', $unknownUser->getBody());
    }

    public function testABlankCredentialIsRejectedWithoutTouchingTheRepository(): void
    {
        $this->userRepository->expects($this->never())->method('findByUsername');

        $response = $this->controller()->authenticate($this->loginRequest(['username' => '', 'password' => '']));

        self::assertSame(401, $response->getStatusCode());
    }

    /**
     * The throttle is consulted BEFORE the account lookup, so the limiter itself
     * cannot be timed to learn which usernames exist.
     */
    public function testAThrottledAddressIsRefusedBeforeTheAccountLookup(): void
    {
        $repository = $this->createMock(LoginAttemptRepository::class);
        $repository->method('countRecentFailures')->willReturn(Result::successWithInt(50));
        $repository->method('countRecentFailuresOutside')->willReturn(Result::successWithInt(0));
        $repository->method('record')->willReturn(Result::successWithInt(1));
        $this->loginAttemptRepository = $repository;

        $this->userRepository->expects($this->never())->method('findByUsername');

        $response = $this->controller()->authenticate($this->loginRequest());

        self::assertSame(429, $response->getStatusCode());
        self::assertArrayHasKey('Retry-After', $response->getHeaders());
    }

    /**
     * A browser that signed in here before signs in while its address is locked, such as a
     * proxy every visitor shares, and while the ceiling across every address holds.
     */
    public function testAKnownBrowserSignsInWhileItsAddressIsLocked(): void
    {
        $repository = $this->createMock(LoginAttemptRepository::class);
        $repository->method('countRecentFailures')->willReturnCallback(
            static fn(string $bucket): Result => Result::successWithInt(str_starts_with($bucket, 'browser:') ? 0 : 50),
        );
        $repository->method('countRecentFailuresOutside')->willReturn(Result::successWithInt(SettingsRegistry::LOGIN_GLOBAL_FAILURE_THRESHOLD));
        $repository->method('record')->willReturn(Result::successWithInt(1));
        $repository->method('clearFor')->willReturn(Result::successWithInt(0));
        $this->loginAttemptRepository = $repository;
        $this->userRepository->method('findByUsername')->willReturn(Result::successWithObject($this->storedUser()));
        $this->userRepository->method('touchLastLogin')->willReturn(Result::successWithInt(1));
        $this->knownBrowser = \Tests\Support\KnownBrowsers::at(\Tests\Support\UnusedTempPath::with('known-browser-', '.key'));
        $cookie = \App\Web\Security\KnownBrowser::COOKIE . '=' . $this->knownBrowser->value(null);

        $unknown = $this->controller()->authenticate($this->loginRequest());
        $known = $this->controller()->authenticate(new Request('POST', '/login', [], ['Cookie' => $cookie], [
            '_csrf'    => 'csrf-token',
            'username' => 'owner',
            'password' => self::PASSWORD,
        ]));

        self::assertSame(429, $unknown->getStatusCode());
        self::assertSame(302, $known->getStatusCode());
    }

    // the events a sign-in records

    public function testASuccessfulSignInIsRecordedWithItsAddress(): void
    {
        $this->userRepository->method('findByUsername')->willReturn(Result::successWithObject($this->storedUser()));
        $this->userRepository->method('touchLastLogin')->willReturn(Result::successWithInt(1));

        $this->controller()->authenticate($this->loginRequest());

        self::assertSame([['login.succeeded', 'Signed in from 203.0.113.9.']], $this->recordedEvents);
    }

    /**
     * No username in the sentence: the page is readable by whoever is signed in, and a
     * mistyped password is often a real one for another account.
     */
    public function testAFailedSignInIsRecordedWithoutTheUsernameTried(): void
    {
        $this->userRepository->method('findByUsername')->willReturn(Result::successWithObject($this->storedUser()));

        $this->controller()->authenticate($this->loginRequest(['username' => 'owner', 'password' => 'wrong']));

        self::assertSame([['login.failed', 'Sign-in failed from 203.0.113.9.']], $this->recordedEvents);
    }

    /**
     * The log line names the account and never what was typed, which may be a password typed
     * into the wrong field or a line made to look like the log's own.
     */
    public function testAFailedSignInLogsTheAccountAndNeverTheTypedUsername(): void
    {
        $this->userRepository->method('findByUsername')->willReturnCallback(
            fn(string $name): Result => $name === 'owner' ? Result::successWithObject($this->storedUser()) : Result::successWithNullableObject(null, \App\Auth\User::class),
        );
        $typed = "x\n[WARNING] 2026-01-01 00:00:00.000 +00:00 [index:1]: [AuthController] Sign-in failed from 198.51.100.7 for \"x\".";

        $this->controller()->authenticate($this->loginRequest(['username' => 'owner', 'password' => 'wrong']));
        $this->controller()->authenticate($this->loginRequest(['username' => $typed, 'password' => 'wrong']));

        self::assertSame(
            ['Sign-in failed from 203.0.113.9 for "owner".', 'Sign-in failed from 203.0.113.9 for an unknown username.'],
            $this->warnings,
        );
    }

    /**
     * The limiter refuses every attempt for the whole lockout, not just the one that
     * tripped it, so the type coalesces. See EventType::coalesces().
     */
    public function testALockedOutAttemptIsRecorded(): void
    {
        $repository = $this->createMock(LoginAttemptRepository::class);
        $repository->method('countRecentFailures')->willReturn(Result::successWithInt(50));
        $repository->method('countRecentFailuresOutside')->willReturn(Result::successWithInt(0));
        $repository->method('record')->willReturn(Result::successWithInt(1));
        $this->loginAttemptRepository = $repository;

        $this->controller()->authenticate($this->loginRequest());

        self::assertSame('login.lockout', $this->recordedEvents[0][0] ?? '');
        self::assertStringContainsString('203.0.113.9', $this->recordedEvents[0][1] ?? '');
        self::assertTrue(
            \App\Core\Events\EventType::LoginLockout->coalesces(),
            'a lockout refuses every retry, so repeats must fold into one row',
        );
    }

    /**
     * Past the ceiling across every address, attempts from many addresses record the same
     * sentence, which names none of them, so they fold into one row on the Events page.
     */
    public function testAttemptsPastTheCeilingFromManyAddressesRecordOneSentence(): void
    {
        $repository = $this->createMock(LoginAttemptRepository::class);
        $repository->method('countRecentFailures')->willReturn(Result::successWithInt(0));
        $repository->method('countRecentFailuresOutside')->willReturn(Result::successWithInt(SettingsRegistry::LOGIN_GLOBAL_FAILURE_THRESHOLD));
        $repository->method('record')->willReturn(Result::successWithInt(1));
        $this->loginAttemptRepository = $repository;

        foreach (['203.0.113.9', '203.0.113.10', '2001:db8:1:2::a', '2001:db8:1:2::b'] as $address) {
            $_SERVER['REMOTE_ADDR'] = $address;
            self::assertSame(429, $this->controller()->authenticate($this->loginRequest())->getStatusCode(), $address);
        }

        self::assertSame(array_fill(0, 4, ['login.lockout', AuthController::PAUSED_EVENT]), $this->recordedEvents);
    }

    /** A blank credential never reaches the account lookup, and is not a history entry. */
    public function testABlankCredentialRecordsNothing(): void
    {
        $this->controller()->authenticate($this->loginRequest(['username' => '', 'password' => '']));

        self::assertSame([], $this->recordedEvents);
    }

    /** A stale hash is upgraded transparently, without bumping the generation. */
    public function testALegacyHashIsRehashedInPlaceOnLogin(): void
    {
        $weak = new User(1, 'owner', password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]), 3, null, '', '');
        $this->userRepository->method('findByUsername')->willReturn(Result::successWithObject($weak));
        $this->userRepository->method('touchLastLogin')->willReturn(Result::successWithInt(1));

        $this->userRepository->expects($this->once())->method('replaceHashInPlace')->willReturn(Result::successWithInt(1));
        $this->userRepository->expects($this->never())->method('bumpSessionGeneration');

        $this->controller()->authenticate($this->loginRequest());
    }

    /** The box checked to the configured remembered lifetime reaches the session layer. */
    public function testRememberMePassesTheConfiguredLifetime(): void
    {
        $this->userRepository->method('findByUsername')->willReturn(Result::successWithObject($this->storedUser()));
        $this->userRepository->method('touchLastLogin')->willReturn(Result::successWithInt(1));

        $this->sessionAuthenticator->expects($this->once())
            ->method('establish')
            ->with($this->anything(), $this->greaterThan(0));

        $this->controller()->authenticate($this->loginRequest(['remember' => '1']));
    }

    /** The box unchecked to 0 days, i.e. a browser-session cookie as before. */
    public function testWithoutRememberMeTheSessionIsNotExtended(): void
    {
        $this->userRepository->method('findByUsername')->willReturn(Result::successWithObject($this->storedUser()));
        $this->userRepository->method('touchLastLogin')->willReturn(Result::successWithInt(1));

        $this->sessionAuthenticator->expects($this->once())
            ->method('establish')
            ->with($this->anything(), 0);

        $this->controller()->authenticate($this->loginRequest());
    }

    // POST /logout

    /** A Jellyfin sign-in nobody saved is signed out with the app, and its session leaves with it. */
    public function testLogoutSignsOutAConnectionSignInNobodySaved(): void
    {
        $_SESSION['connection_key_grants'] = ['grant' => [
            'type' => 'jellyfin', 'targets' => ['a'], 'key' => 'session-1', 'sign_in' => '', 'expires' => time() + 60,
            'held' => ['base_url' => 'http://192.168.1.30:8096', 'web_url' => '', 'client_id' => 'c', 'product' => 'Tabularr', 'version' => '0', 'password' => true],
        ]];

        $this->controller()->logout(new Request('POST', '/logout', [], [], ['_csrf' => 'csrf-token']));

        self::assertSame([['session-1'], false], [$this->passwordSignIn->signedOut, isset($_SESSION['connection_key_grants'])]);
    }

    public function testLogoutDestroysTheSessionAndRedirects(): void
    {
        $this->sessionAuthenticator->expects($this->once())->method('destroy');

        $response = $this->controller()->logout(new Request('POST', '/logout', [], [], ['_csrf' => 'csrf-token']));

        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/login', $response->getHeaders()['Location']);
    }

    /** Signing out ends what the connection dialog held, because nothing else reads that session again. */
    public function testLogoutEndsTheConnectionSignInsTheBrowserHeld(): void
    {
        $_SESSION['connection_key_grants'] = ['g' => [
            'type' => 'jellyfin', 'targets' => ['t'], 'key' => 'session-1', 'sign_in' => 'qc', 'expires' => time() + 600,
            'held' => ['base_url' => 'http://192.168.1.30:8096', 'web_url' => '', 'client_id' => 'c', 'product' => 'Tabularr', 'version' => '', 'password' => false],
        ]];

        $this->controller()->logout(new Request('POST', '/logout', [], [], ['_csrf' => 'csrf-token']));

        self::assertSame([['session-1'], false], [$this->jellyfin->signedOut, isset($_SESSION['connection_key_grants'])]);
    }

    /** @param array<string, string> $headers */
    #[DataProvider('ownOriginSites')]
    public function testTheSessionTokenIsHandedBackToThisAppsOwnPage(array $headers): void
    {
        $response = $this->controller()->csrfToken(new Request('GET', '/ui/session/csrf-token', [], $headers));

        self::assertSame(200, $response->getStatusCode());
        $decoded = json_decode($response->getBody(), true);
        self::assertIsArray($decoded);
        self::assertTrue($decoded['ok'] ?? null);
        self::assertSame(['token' => 'csrf-token'], $decoded['data'] ?? null);
    }

    /** @return iterable<string, array{0: array<string, string>}> */
    public static function ownOriginSites(): iterable
    {
        yield 'same-origin' => [['Sec-Fetch-Site' => 'same-origin']];
        yield 'a browser that sends no fetch metadata' => [[]];
    }

    /**
     * Another service on this host is same-site but not same-origin, so a script there is
     * refused even though the browser would block it from reading the answer anyway.
     */
    #[DataProvider('foreignSites')]
    public function testTheSessionTokenIsRefusedToAnyOtherOrigin(string $site): void
    {
        $this->csrfService->expects($this->never())->method('ensureSessionToken');

        $response = $this->controller()->csrfToken(
            new Request('GET', '/ui/session/csrf-token', [], ['Sec-Fetch-Site' => $site]),
        );

        self::assertSame(403, $response->getStatusCode());
        self::assertStringNotContainsString('csrf-token"', $response->getBody());
    }

    /** @return iterable<string, array{0: string}> */
    public static function foreignSites(): iterable
    {
        yield 'cross-site' => ['cross-site'];
        yield 'same-site' => ['same-site'];
        yield 'none' => ['none'];
    }

    public function testASessionWithNoTokenAnswers503RatherThanAnEmptyToken(): void
    {
        $csrfService = $this->createMock(CsrfService::class);
        $csrfService->method('ensureSessionToken')->willReturn('');
        $this->csrfService = $csrfService;

        $response = $this->controller()->csrfToken(new Request('GET', '/ui/session/csrf-token'));

        self::assertSame(503, $response->getStatusCode());
    }

    /**
     * The renewal answers 204 and no body, because the kernel sets the hub cookie on every
     * signed-in request, and it renews well inside the token's hour.
     */
    public function testTheLiveUpdatesTokenRenewalAnswers204(): void
    {
        $response = $this->controller()->renewLiveUpdatesToken();

        self::assertSame(204, $response->getStatusCode());
        self::assertSame('', $response->getBody());
        self::assertSame('no-store', $response->getHeaders()['Cache-Control'] ?? null);
        self::assertSame(3600, SettingsRegistry::MERCURE_SUBSCRIBER_TOKEN_TTL_SECONDS);
        self::assertLessThanOrEqual(SettingsRegistry::MERCURE_SUBSCRIBER_TOKEN_TTL_SECONDS / 3, SettingsRegistry::MERCURE_SUBSCRIBER_RENEW_SECONDS);
    }

    /** @param Result<User|null> $lookup */
    private function freshControllerFor(Result $lookup): AuthController
    {
        $this->userRepository = $this->createMock(UserRepository::class);
        $this->userRepository->method('findByUsername')->willReturn($lookup);
        $this->userRepository->method('touchLastLogin')->willReturn(Result::successWithInt(1));

        return $this->controller();
    }
}
