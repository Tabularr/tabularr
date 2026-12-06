<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Auth\User;
use App\Auth\UserRepository;
use App\Config\Config;
use App\Core\Events\EventRecorder;
use App\Core\Events\EventType;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\ReaderMessage;
use App\Core\Net\AddressRedactor;
use App\Core\Utils\ResultHandler;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Security\AuthMethod;
use App\Web\Security\AuthPolicyFactory;
use App\Web\Security\CsrfService;
use App\Web\Security\ExpiredSignInPage;
use App\Web\Security\KnownBrowser;
use App\Web\Security\LoginFormToken;
use App\Web\Security\LoginRateLimiter;
use App\Web\Security\LoginThrottleReason;
use App\Web\Security\MercureSubscriberCookie;
use App\Web\Security\PasswordHasher;
use App\Web\Security\PlainHttpVisitor;
use App\Web\Security\ReturnUrlSanitizer;
use App\Web\Security\SessionAuthenticator;
use App\Web\Services\ConnectionSignInSessions;
use App\Web\Templating\ViewRenderer;

/**
 * The login surface: `GET /login`, `POST /login`, `POST /logout`, and the session token
 * an open page reads back through `GET /ui/session/csrf-token`.
 *
 * It renders through `layout-auth.php` rather than the app layout, which is a security
 * decision rather than a cosmetic one. `layout.php` emits the Mercure subscribe URL, which
 * embeds the hub's subscriber JWT, an import map of about 84 ES modules, the memory widget
 * and the settings sidebar. Each of those is information handed to someone who has not
 * authenticated.
 */
class AuthController implements ExpiredSignInPage
{
    /** Shown for every failed sign-in, whatever actually went wrong. */
    private const string GENERIC_FAILURE = 'Incorrect username or password.';

    /** Shown on the sign-in page drawn again for a form whose token was no longer valid. */
    public const string SIGN_IN_AGAIN_NOTICE = 'The sign-in page had expired. Sign in again.';

    /** The Events row for an attempt the ceiling across every address refuses. */
    public const string PAUSED_EVENT = 'Sign-in paused for browsers that never signed in here, after too many failed sign-ins from many addresses.';

    public function __construct(
        private readonly UserRepository       $userRepository,
        private readonly PasswordHasher       $passwordHasher,
        private readonly SessionAuthenticator $sessionAuthenticator,
        private readonly LoginRateLimiter     $loginRateLimiter,
        private readonly ReturnUrlSanitizer   $returnUrlSanitizer,
        private readonly AuthPolicyFactory    $authPolicyFactory,
        private readonly CsrfService          $csrfService,
        private readonly ViewRenderer         $viewRenderer,
        private readonly ResultHandler        $resultHandler,
        private readonly LoggerInterface      $logger,
        private readonly Config               $config,
        private readonly MercureSubscriberCookie $mercureSubscriberCookie,
        private readonly EventRecorder        $eventRecorder,
        private readonly PlainHttpVisitor     $plainHttpVisitor,
        private readonly KnownBrowser         $knownBrowser,
        private readonly LoginFormToken       $loginForm,
        private readonly ConnectionSignInSessions $connectionSignIns,
    ) {}

    /**
     * GET /login renders the sign-in form.
     *
     * Redirects away rather than rendering when a form would be pointless: nobody is
     * required to sign in, or this browser already has.
     */
    public function login(Request $request): Response
    {
        $policy = $this->authPolicyFactory->current();
        if (!$policy->isEnabled()) {
            return Response::redirect('/', 302);
        }

        $returnUrl = $this->returnUrlSanitizer->sanitize($request->getStringQueryOrNull('returnUrl'));

        if ($this->sessionAuthenticator->authenticate($policy->idleTimeoutMinutes, $policy->maxAgeDays) !== null) {
            return Response::redirect($returnUrl, 302);
        }

        return $this->renderLoginPage($returnUrl, '', '');
    }

    /**
     * The sign-in page for a `POST /login` that {@see \App\Web\Security\CsrfGuard} refused because
     * its form token was no longer valid. It reads no credential and signs nobody in, and it keeps
     * the username and the return address so the person types the password alone. The status
     * stays 403, because the post itself was refused.
     */
    public function render(Request $request): Response
    {
        if (!$this->authPolicyFactory->current()->isEnabled()) {
            return Response::redirect('/', 302);
        }

        return $this->renderLoginPage(
            $this->returnUrlSanitizer->sanitize($request->getStringInput('returnUrl')),
            trim($request->getStringInput('username')),
            '',
            403,
            self::SIGN_IN_AGAIN_NOTICE,
        );
    }

    /**
     * POST /login verifies the credential and establishes the session.
     */
    public function authenticate(Request $request): Response
    {
        $policy = $this->authPolicyFactory->current();
        if (!$policy->isEnabled()) {
            return Response::redirect('/', 302);
        }

        $returnUrl = $this->returnUrlSanitizer->sanitize($request->getStringInput('returnUrl'));
        $username = trim($request->getStringInput('username'));

        $clientIp = $this->authPolicyFactory->clientAddress($policy)->ip;
        // A browser that signed in here before is throttled on its own, so nobody else's
        // guesses, through a shared proxy or from many addresses, lock it out.
        $browserId = $this->knownBrowser->idFrom($request);

        // Throttle BEFORE the account lookup, so the limiter cannot itself be timed to
        // learn which usernames exist.
        $throttleResult = $this->loginRateLimiter->check($clientIp, $browserId);
        $throttleResult->log($this->resultHandler, __METHOD__);
        if ($throttleResult->isFailure()) {
            // The ceiling refuses every unknown browser from any address, so its row names
            // none, and attempts from many addresses fold into one row on the Events page.
            $this->eventRecorder->record(
                EventType::LoginLockout,
                $throttleResult->getFailureReason() === LoginThrottleReason::Ceiling
                    ? self::PAUSED_EVENT
                    : sprintf(
                        AddressRedactor::SIGN_IN_LOCKED_FOR . '%s after too many failed attempts.',
                        $clientIp !== '' ? $clientIp : 'an unknown address',
                    ),
            );
            return $this->renderLoginPage($returnUrl, $username, ReaderMessage::of($throttleResult), 429)
                ->withHeader('Retry-After', (string) $this->loginRateLimiter->retryAfterSeconds());
        }

        $password = $request->getStringInput('password');
        if ($username === '' || $password === '') {
            return $this->renderLoginPage($returnUrl, $username, self::GENERIC_FAILURE, 401);
        }

        $user = $this->resolveUser($username);
        if ($user === null) {
            // Equivalent work for an unknown username, so response time says nothing.
            $this->passwordHasher->verifyAgainstDummy($password);
            return $this->rejectLogin($clientIp, $username, null, $returnUrl, $browserId);
        }

        if (!$this->passwordHasher->verify($password, $user->passwordHash)) {
            return $this->rejectLogin($clientIp, $username, $user, $returnUrl, $browserId);
        }

        // This is a transparent algorithm upgrade. The credential is the same, so there
        // is no generation bump and no other browser is signed out.
        if ($this->passwordHasher->needsRehash($user->passwordHash)) {
            $this->userRepository
                ->replaceHashInPlace($user->id, $this->passwordHasher->hash($password))
                ->log($this->resultHandler, __METHOD__);
        }

        // "Remember me" keeps the session past the end of the browsing session. The
        // deadline is stamped server-side; the cookie lifetime only mirrors it.
        $rememberDays = $request->getBoolInput('remember')
            ? $this->config->settingInt('security.remember_me_days')
            : 0;

        $this->sessionAuthenticator->establish($user, $rememberDays);
        // The pre-login CSRF token was issued to an anonymous visitor; it must not
        // survive the privilege elevation.
        $this->csrfService->rotate();
        $this->userRepository->touchLastLogin($user->id)->log($this->resultHandler, __METHOD__);
        $this->loginRateLimiter->recordSuccess($clientIp, $username, $browserId);
        $this->knownBrowser->issue($browserId, $this->plainHttpVisitor->requestIsEncrypted(), $policy->method);
        $this->logger->info(sprintf('Sign-in succeeded for "%s" from %s.', LogText::name($username), $clientIp), LogCategory::forClass(self::class));
        $this->eventRecorder->record(
            EventType::LoginSucceeded,
            sprintf('Signed in from %s.', $clientIp !== '' ? $clientIp : 'an unknown address'),
        );

        return Response::redirect($returnUrl, 302);
    }

    /**
     * POST /logout drops the authenticated session.
     *
     * It is POST only, because any `<img>` tag on any page sharing this host's cookie jar
     * triggers a GET logout, and docs/SECURITY.md records that the jar is crowded, because
     * cookies are scoped by host and never by port.
     */
    public function logout(Request $request): Response
    {
        // A connection sign-in nobody saved holds a key or a signed-in session of its own.
        $this->connectionSignIns->releaseAll();
        $this->sessionAuthenticator->destroy();
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
        // Re-issue a token so the login page this lands on can post.
        $this->csrfService->rotate();
        // Revoke the Mercure subscription token too. Without this a signed-out tab
        // keeps a valid hub credential in the jar and goes on receiving task events. The
        // session is gone and the real-time feed would not be.
        $this->mercureSubscriberCookie->clear();

        return Response::redirect('/login', 302);
    }

    /**
     * GET /ui/session/live-updates-token renews the hub cookie of an open page.
     *
     * The kernel issues the cookie to every signed-in request, so this answers 204 and nothing
     * else. A browser that is no longer signed in never gets here, which is how a sign-out, a
     * password change or an ended session stops its live updates within the token's life. It
     * leaves the idle deadline where it was, so a page left open still idles out.
     */
    public function renewLiveUpdatesToken(): Response
    {
        return new Response('', 204, ['Cache-Control' => 'no-store']);
    }

    /**
     * GET /ui/session/csrf-token answers the CSRF token of the session that asked.
     *
     * An open page reads it after a POST is refused for a stale token. Only this origin can
     * read the answer, because the app sends no CORS headers, and a request the browser marks
     * as coming from another origin is refused.
     */
    public function csrfToken(Request $request): Response
    {
        $site = strtolower(trim((string) $request->getHeader('Sec-Fetch-Site', '')));
        if ($site !== '' && $site !== 'same-origin') {
            $this->logger->warning('Refused the CSRF token to a ' . $site . ' request.', LogCategory::forClass(self::class));

            return Response::json(['ok' => false, 'error' => 'The token is served to Tabularr\'s own pages alone.', 'code' => 'csrf_cross_site'], 403);
        }

        $token = $this->csrfService->ensureSessionToken();
        if ($token === '') {
            $this->logger->warning('No session token to hand back; the request carried no session.', LogCategory::forClass(self::class));

            return Response::json(['ok' => false, 'error' => 'No session is open.', 'code' => 'csrf_unavailable'], 503);
        }

        $this->logger->debug('Handed the session CSRF token back to the page.', LogCategory::forClass(self::class));

        return Response::json(['ok' => true, 'data' => ['token' => $token]]);
    }

    /** Look up the account, treating a read failure as "no account" (fail closed). */
    private function resolveUser(string $username): ?User
    {
        $userResult = $this->userRepository->findByUsername($username)->log($this->resultHandler, __METHOD__);
        if ($userResult->isFailure()) {
            return null;
        }

        return $userResult->getValue();
    }

    /** Record the failure and re-render with the one generic message. */
    private function rejectLogin(string $clientIp, string $username, ?User $user, string $returnUrl, ?string $browserId): Response
    {
        $this->loginRateLimiter->recordFailure($clientIp, $username, $browserId);
        // The line names the account and never the typed username, which may be a password typed
        // into the wrong field or text made to look like another line. The phrase keeps the
        // address whole in the log and the event, so a blocklist can read it. A successful
        // sign-in has no such phrase and its address is masked.
        $this->logger->warning(sprintf(
            AddressRedactor::FAILED_SIGN_IN_FROM . '%s for %s.',
            $clientIp !== '' ? $clientIp : 'an unknown address',
            $user === null ? 'an unknown username' : '"' . LogText::name($user->username) . '"',
        ), LogCategory::forClass(self::class));
        // No username in the sentence: the page is readable by whoever is signed in,
        // and a mistyped password is often a real one for another account.
        $this->eventRecorder->record(
            EventType::LoginFailed,
            sprintf(AddressRedactor::FAILED_SIGN_IN_FROM . '%s.', $clientIp !== '' ? $clientIp : 'an unknown address'),
        );

        return $this->renderLoginPage($returnUrl, $username, self::GENERIC_FAILURE, 401);
    }

    /**
     * Render the standalone login page. `$username` is echoed back so a wrong password
     * does not also clear the field; `$error` and `$notice` are always one of the fixed strings
     * above, never anything derived from the credential.
     */
    private function renderLoginPage(string $returnUrl, string $username, string $error, int $status = 200, string $notice = ''): Response
    {
        // The form's token needs no session, so showing the page writes nothing to disk.
        $csrfToken = $this->loginForm->issue($this->plainHttpVisitor->requestIsEncrypted());
        $content = $this->viewRenderer->render('pages/login.php', [
            'returnUrl'   => $returnUrl,
            'username'    => $username,
            'error'       => $error,
            'notice'      => $notice,
            'csrfToken'   => $csrfToken,
            'basicMethod'  => AuthMethod::fromSetting($this->config->getSecurityAuthenticationMethod()) === AuthMethod::Basic,
            'rememberDays' => $this->config->settingInt('security.remember_me_days'),
            'servedInClear' => $this->plainHttpVisitor->servesThisRequestInClear(),
        ]);

        $html = $this->viewRenderer->render('layout-auth.php', [
            'pageTitle' => 'Sign In',
            'contentHtml'   => $content,
            'csrfToken' => $csrfToken,
        ]);

        return Response::html($html, $status);
    }
}
