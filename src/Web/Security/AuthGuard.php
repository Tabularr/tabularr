<?php

declare(strict_types=1);

namespace App\Web\Security;

use App\Auth\UserRepository;
use App\Config\Deployment\MercureHubIdentity;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\ReaderMessage;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\Web\Http\Request;

/**
 * Deny-by-default access control for every request the kernel dispatches.
 *
 * It is the browser-session counterpart to {@see \App\Web\Api\ApiAuthGuard}, which
 * authenticates machines with bearer tokens on `/api/v1/*`, while this authenticates
 * people with a session everywhere else. The two are disjoint, so a `tasks:read` API
 * token minted for Sonarr to poll a job does not also open `/ui/media` and
 * `/ui/files/{id}/stream`.
 *
 * {@see \App\Web\WebKernel::dispatchRequest()} invokes it once per request, before the
 * router runs, so protection does not depend on adding a call to each new controller. It
 * never throws, under NoThrowOutsideBootstrapRule, and never returns a bare bool. The
 * caller gets an {@see AuthDecision} it maps to a response.
 */
class AuthGuard
{
    public function __construct(
        private readonly AuthPolicyFactory     $authPolicyFactory,
        private readonly PublicRouteRegistry   $publicRouteRegistry,
        private readonly SessionAuthenticator  $sessionAuthenticator,
        private readonly UserRepository        $userRepository,
        private readonly PasswordHasher        $passwordHasher,
        private readonly LoginRateLimiter      $loginRateLimiter,
        private readonly ResultHandler         $resultHandler,
        private readonly LoggerInterface       $logger,
        private readonly LoopbackRelay         $loopbackRelay,
        private readonly KnownBrowser          $knownBrowser,
    ) {}

    /**
     * Decide whether this request may reach the router.
     *
     * The guard clauses run cheapest first for the common case, an authenticated
     * session, which pays two config reads and one users read.
     */
    public function guard(Request $request): AuthDecision
    {
        $policy = $this->authPolicyFactory->current();

        // 1. Authentication is switched off entirely, so there is nothing to check.
        if (!$policy->isEnabled()) {
            return AuthDecision::allow();
        }

        // 2. The login page and the health probe, plus anything carrying its own auth.
        //    Allowed, and not authenticated: the path is what let this request through,
        //    so the kernel gives it nothing it would give a signed-in visitor.
        if ($this->publicRouteRegistry->isPublicRequest($request)) {
            return AuthDecision::allowPublicRoute();
        }

        // 3. "Disabled for Local Addresses", checked before any DB read so that a LAN
        //    client pays nothing. A visitor a relay on this computer carries is not local.
        $client = $this->authPolicyFactory->clientAddress($policy);
        if ($policy->allowsWithoutCredentials($client, $this->loopbackRelay->foreignHostOf($request, $client) !== null)) {
            return AuthDecision::allow();
        }

        // 4. An established session, checked before the account-existence probe so an
        //    authenticated request costs one users read, the one inside authenticate(),
        //    rather than two. An anonymous request skips the read, because
        //    authenticate() bails on the empty session before touching the DB.
        if ($this->sessionAuthenticator->authenticate($policy->idleTimeoutMinutes, $policy->maxAgeDays, self::isUse($request)) !== null) {
            return AuthDecision::allow();
        }

        // 5. Enabled but no account exists. The Security page refuses to enable
        //    authentication without a credential, so this state means a hand-edited
        //    config.json. It fails closed and logs an error, because falling open here
        //    would turn a typo into a public app.
        if (!$this->anAccountExists()) {
            $this->logger->error(
                'Authentication is enabled but no account exists, so every request is refused. '
                . 'Set security_authentication_method to "none" in config.json, restart Tabularr, '
                . 'then set a username and password in ' . SettingsPath::Security->value . '.',
                LogCategory::forClass(self::class),
            );

            return AuthDecision::misconfigured(
                'Sign-in is on and no account exists, so nobody can sign in. The log on the server says how to get back in.',
            );
        }

        // 6. The Basic method accepts the header and then promotes it to a session, so
        //    the following requests skip the per-request password hash of about 150 ms.
        if ($policy->method === AuthMethod::Basic) {
            $basicDecision = $this->decideBasic($request, $client->ip, $policy);
            if ($basicDecision !== null) {
                return $basicDecision;
            }
        }

        $loginUrl = $this->loginUrlFor($request);

        return $policy->method === AuthMethod::Basic
            ? AuthDecision::basicChallenge($loginUrl)
            : AuthDecision::challenge($loginUrl);
    }

    /**
     * Whether this request is someone using the app, which moves the session's idle deadline.
     *
     * An open page renews its live-update token at {@see MercureHubIdentity::RENEW_PATH} every
     * 20 minutes by itself, so counting that would keep a forgotten tab signed in for ever.
     */
    private static function isUse(Request $request): bool
    {
        return $request->getPath() !== MercureHubIdentity::RENEW_PATH;
    }

    /**
     * Build `/login?returnUrl=…` for the current request.
     *
     * The query string comes from `$_SERVER` rather than {@see Request}, which carries
     * parsed params and not the raw string. `WebKernel::logRequestTiming()` uses the same
     * pairing.
     *
     * It is private because the URL leaves this class only inside an {@see AuthDecision},
     * which is the shape `WebKernel::rejectUnauthenticated()` reads. A second caller
     * would be a second place deciding where an unauthenticated request is sent.
     */
    private function loginUrlFor(Request $request): string
    {
        $path = $request->getPath();

        // Only a GET is worth returning to. Bouncing back to a POST target replays it as
        // a GET, which answers 404 at best and runs a different action at worst.
        if (!$request->isMethod('GET')) {
            return '/login';
        }

        $query = Cast::toString($_SERVER['QUERY_STRING'] ?? '');
        $target = $path . ($query !== '' ? '?' . $query : '');
        if ($target === '/') {
            return '/login';
        }

        return '/login?returnUrl=' . rawurlencode($target);
    }

    /**
     * Verify an `Authorization: Basic` header and, on success, establish the session.
     *
     * Returns null when the header supports no decision, meaning it is absent, malformed
     * or carries a wrong credential, and the caller then falls through to the normal
     * challenge. A non-null decision is final: allow on success, 429 when the rate
     * limiter refuses.
     *
     * The limiter is the one the login form uses, sharing one failure counter per
     * address, and a browser that signed in here before is counted in its own bucket, as at
     * the form, so guesses from other addresses never lock its owner out. The limiter is
     * consulted before the account lookup for the reason
     * {@see \App\Web\Controllers\AuthController::authenticate()} uses that order: the
     * limiter must not itself be usable to probe which usernames exist. Without this
     * check the Basic header is an unthrottled brute-force channel, because the form path
     * counts failures while this one verifies hashes.
     */
    private function decideBasic(Request $request, string $clientIp, AuthPolicy $policy): ?AuthDecision
    {
        $header = trim((string) $request->getHeader('Authorization', ''));
        if (preg_match('/^Basic\s+(.+)$/i', $header, $matches) !== 1) {
            return null;
        }

        $decoded = base64_decode(trim($matches[1]), true);
        if ($decoded === false || !str_contains($decoded, ':')) {
            return null;
        }

        [$username, $password] = explode(':', $decoded, 2);

        $browserId = $this->knownBrowser->idFrom($request);
        $throttleResult = $this->loginRateLimiter->check($clientIp, $browserId);
        $throttleResult->log($this->resultHandler, __METHOD__);
        if ($throttleResult->isFailure()) {
            return AuthDecision::throttled(ReaderMessage::of($throttleResult), $this->loginRateLimiter->retryAfterSeconds());
        }

        $userResult = $this->userRepository->findByUsername($username)->log($this->resultHandler, __METHOD__);
        if ($userResult->isFailure()) {
            return null;
        }

        $user = $userResult->getValue();
        if ($user === null) {
            // Burn an equivalent hash, so response time does not distinguish an unknown
            // username from a wrong password.
            $this->passwordHasher->verifyAgainstDummy($password);
            $this->loginRateLimiter->recordFailure($clientIp, $username, $browserId);
            return null;
        }

        if (!$this->passwordHasher->verify($password, $user->passwordHash)) {
            $this->loginRateLimiter->recordFailure($clientIp, $username, $browserId);
            return null;
        }

        $this->sessionAuthenticator->establish($user);
        $this->loginRateLimiter->recordSuccess($clientIp, $username, $browserId);
        /** @var array<string, mixed> $server */
        $server = $_SERVER;
        $this->knownBrowser->issue($browserId, ForwardedProto::isHttps($server, $policy->trustedProxies), AuthMethod::Basic);
        $this->userRepository->touchLastLogin($user->id)->log($this->resultHandler, __METHOD__);

        return AuthDecision::allow();
    }

    /** Whether any account is configured. A read failure counts as no, failing closed. */
    private function anAccountExists(): bool
    {
        $countResult = $this->userRepository->countAll()->log($this->resultHandler, __METHOD__);
        if ($countResult->isFailure()) {
            return false;
        }

        return $countResult->getValue() > 0;
    }
}
