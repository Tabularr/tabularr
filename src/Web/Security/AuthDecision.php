<?php

declare(strict_types=1);

namespace App\Web\Security;

/**
 * Outcome of an {@see AuthGuard} check.
 *
 * It is the shape {@see \App\Web\Api\ApiAuthResult} uses for the token path: a value
 * object the caller maps straight to a response, never an exception and never a bare
 * bool. Whether the request is allowed and which rejection applies are separate
 * questions, so the kernel can content-negotiate the challenge without re-deriving why
 * it was issued.
 */
final readonly class AuthDecision
{
    private function __construct(
        public bool   $allowed,
        /**
         * Whether the app has authenticated this caller, rather than merely serving a path
         * it serves to anybody.
         *
         * Allowed and authenticated are different questions, and the Mercure subscriber
         * cookie is why they have to be asked separately. Public paths are served to an
         * anonymous caller, and issuing a hub token to one of them hands a live
         * subscription to every task event, path and rename the app publishes.
         */
        public bool   $authenticated,
        /** Where an unauthenticated caller should be sent; '' when not a challenge. */
        public string $loginUrl,
        /** Set for {@see AuthMethod::Basic}, so the kernel emits WWW-Authenticate. */
        public bool   $useBasicChallenge,
        /** Human-readable reason, for the JSON body and the log line. */
        public string $reason,
        /** For {@see throttled()}: the `Retry-After` value. 0 everywhere else. */
        public int    $retryAfterSeconds,
    ) {}

    /** The request may proceed to the router, and the caller is who they say they are. */
    public static function allow(): self
    {
        return new self(true, true, '', false, '', 0);
    }

    /**
     * The request may proceed because of where it points, not because of who is asking.
     *
     * {@see PublicRouteRegistry} names them, and each is reachable by anyone on the
     * network. Whatever the kernel does for a signed-in visitor beyond routing, it does
     * not do here.
     */
    public static function allowPublicRoute(): self
    {
        return new self(true, false, '', false, '', 0);
    }

    /** The caller must sign in; send them to the login page. */
    public static function challenge(string $loginUrl): self
    {
        return new self(false, false, $loginUrl, false, 'Authentication required.', 0);
    }

    /** The caller must sign in via the browser's Basic popup. */
    public static function basicChallenge(string $loginUrl): self
    {
        return new self(false, false, $loginUrl, true, 'Authentication required.', 0);
    }

    /**
     * Too many failed attempts from this address, the Basic-header counterpart of the
     * login form's 429. It is not a challenge, because a WWW-Authenticate here would tell
     * the browser to pop the prompt again and invite the retry the limiter is refusing.
     */
    public static function throttled(string $reason, int $retryAfterSeconds): self
    {
        return new self(false, false, '', false, $reason, max(1, $retryAfterSeconds));
    }

    /**
     * Authentication is misconfigured, meaning enabled with no account to authenticate
     * against. It fails closed rather than falling open. See {@see AuthGuard}.
     */
    public static function misconfigured(string $reason): self
    {
        return new self(false, false, '', false, $reason, 0);
    }

    /** Whether this rejection is the rate limiter refusing further attempts. */
    public function isThrottled(): bool
    {
        return !$this->allowed && $this->retryAfterSeconds > 0;
    }

    /** Whether this rejection is the "no account exists" fail-closed case. */
    public function isMisconfiguration(): bool
    {
        return !$this->allowed && $this->loginUrl === '' && !$this->useBasicChallenge && !$this->isThrottled();
    }
}
