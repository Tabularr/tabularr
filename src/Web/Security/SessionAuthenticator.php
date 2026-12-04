<?php

declare(strict_types=1);

namespace App\Web\Security;

use App\Auth\SessionLifetime;
use App\Auth\User;
use App\Auth\UserRepository;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;

/**
 * Owns the authenticated half of `$_SESSION`, establishing it, validating it and tearing
 * it down.
 *
 * It reads `$_SESSION` at call time rather than at construction, so a long-lived
 * instance in a FrankenPHP worker is correct across requests. A cached
 * {@see CsrfService} is safe for the same reason.
 *
 * Revocation works without a session store. Sessions are PHP files on disk, so there is
 * no index to sweep when a password changes. Every session records the
 * `users.session_generation` it was minted with, and {@see authenticate()} re-checks it
 * against the row on each request. Bumping the column invalidates every session at once,
 * so logging all other browsers out costs one integer compare per request rather than a
 * session-store scan.
 */
class SessionAuthenticator
{
    public function __construct(
        private readonly UserRepository  $userRepository,
        private readonly ResultHandler   $resultHandler,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * Resolve the logged-in user for this request, or null when the session is absent,
     * stale, expired, or points at an account that no longer exists.
     *
     * @param int $idleTimeoutMinutes 0 disables the idle timeout.
     * @param int $maxAgeDays 0 disables the absolute lifetime.
     * @param bool $isUse Whether this request is someone using the app, which moves the idle
     *                    deadline. A request a page sends by itself on a timer is not.
     */
    public function authenticate(int $idleTimeoutMinutes, int $maxAgeDays = 0, bool $isUse = true): ?User
    {
        $userId = Cast::toInt($_SESSION[SessionLifetime::KEY_USER_ID] ?? 0);
        if ($userId < 1) {
            return null;
        }

        /** @var array<string, mixed> $session */
        $session = $_SESSION;
        $lifetime = new SessionLifetime($idleTimeoutMinutes, $maxAgeDays);

        if (self::isPast($lifetime->idleDeadline($session))) {
            $this->logger->debug('Session idled out; clearing.', LogCategory::forClass(self::class));
            $this->destroy();
            return null;
        }

        if (self::isPast($lifetime->maxAgeDeadline($session))) {
            $this->logger->verbose('Session reached its absolute lifetime; signing out.', LogCategory::forClass(self::class));
            $this->destroy();
            return null;
        }

        // "Remember me" is enforced here rather than by the cookie's Max-Age. A cookie
        // lifetime is a hint the client may ignore or edit, while the stamp below is the
        // policy, so nobody holding the cookie can extend a remembered session past its
        // deadline.
        if (self::isPast(SessionLifetime::rememberDeadline($session))) {
            $this->logger->verbose('Remembered session reached its deadline; signing out.', LogCategory::forClass(self::class));
            $this->destroy();
            return null;
        }

        $userResult = $this->userRepository->findFirst()->log($this->resultHandler, __METHOD__);
        if ($userResult->isFailure()) {
            // A database error must not be a way in. Fail closed.
            return null;
        }

        $user = $userResult->getValue();
        if ($user === null || $user->id !== $userId) {
            $this->destroy();
            return null;
        }

        $stampedGeneration = Cast::toInt($_SESSION[SessionLifetime::KEY_GENERATION] ?? 0);
        if ($stampedGeneration !== $user->sessionGeneration) {
            $this->logger->debug(sprintf(
                'Session generation %d is stale (account is at %d); signing out.',
                $stampedGeneration,
                $user->sessionGeneration,
            ), LogCategory::forClass(self::class));
            $this->destroy();
            return null;
        }

        if ($isUse) {
            $_SESSION[SessionLifetime::KEY_LAST_SEEN] = time();
        }

        return $user;
    }

    /**
     * Mark this session as belonging to $user, regenerating the session id first so a
     * fixed pre-login id cannot be replayed as an authenticated one.
     */
    public function establish(User $user, int $rememberDays = 0): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }

        $_SESSION[SessionLifetime::KEY_USER_ID] = $user->id;
        $_SESSION[SessionLifetime::KEY_GENERATION] = $user->sessionGeneration;
        $_SESSION[SessionLifetime::KEY_LAST_SEEN] = time();
        // The absolute lifetime measures from here and nothing moves it afterwards, which
        // is the difference between it and the idle stamp above.
        $_SESSION[SessionLifetime::KEY_STARTED_AT] = time();

        if ($rememberDays <= 0) {
            unset($_SESSION[SessionLifetime::KEY_EXPIRES_AT]);
            return;
        }

        $_SESSION[SessionLifetime::KEY_EXPIRES_AT] = time() + ($rememberDays * 86400);
        $this->extendSessionCookie($rememberDays);
    }

    /**
     * Re-issues the session cookie with a lifetime, so the browser keeps it past the end
     * of the browsing session.
     *
     * It happens here rather than in `WebKernel::applySessionCookiePolicy()`, because PHP
     * reads cookie params at `session_start()`, which happens before the container exists
     * and long before anyone has proved who they are. Re-issuing after a successful
     * sign-in is the only point at which both facts are known.
     */
    private function extendSessionCookie(int $rememberDays): void
    {
        if (headers_sent() || session_status() !== PHP_SESSION_ACTIVE) {
            return;
        }

        // Reuse the params WebKernel::applySessionCookiePolicy() started the session
        // with, so only the lifetime changes. Re-deriving `secure` and `samesite`
        // here would be a second place for that policy to live and to drift.
        $params = session_get_cookie_params();
        setcookie(session_name() ?: 'PHPSESSID', session_id() ?: '', [
            'expires'  => time() + ($rememberDays * 86400),
            'path'     => $params['path'],
            'domain'   => $params['domain'],
            'secure'   => $params['secure'],
            'httponly' => true,
            'samesite' => $params['samesite'],
        ]);
    }

    /**
     * Re-stamps the current session with a new generation, for the case where this
     * session's own action moved the generation, such as the user changing their own
     * password. Without it the saver logs themselves out along with everyone else.
     */
    public function restamp(int $generation): void
    {
        if (!$this->isAuthenticated()) {
            return;
        }

        $_SESSION[SessionLifetime::KEY_GENERATION] = $generation;
        $_SESSION[SessionLifetime::KEY_LAST_SEEN] = time();
    }

    /** Whether an auth block is present, without a DB read. */
    public function isAuthenticated(): bool
    {
        return Cast::toInt($_SESSION[SessionLifetime::KEY_USER_ID] ?? 0) >= 1;
    }

    /** Drop the authenticated half of the session, leaving the session itself usable. */
    public function destroy(): void
    {
        unset(
            $_SESSION[SessionLifetime::KEY_USER_ID],
            $_SESSION[SessionLifetime::KEY_GENERATION],
            $_SESSION[SessionLifetime::KEY_LAST_SEEN],
            $_SESSION[SessionLifetime::KEY_EXPIRES_AT],
        );
    }

    /**
     * Whether a deadline from {@see SessionLifetime} has passed. A missing one never has.
     *
     * The idle deadline moves on every request, and the absolute lifetime measures from the
     * sign-in and nothing moves it, which is what bounds how long a stolen cookie is worth
     * stealing.
     */
    private static function isPast(?int $deadline): bool
    {
        return $deadline !== null && time() > $deadline;
    }
}
