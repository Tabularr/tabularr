<?php

declare(strict_types=1);

namespace App\Web\Api;

use App\Auth\ApiToken;

/**
 * Outcome of an {@see ApiAuthGuard} check.
 *
 * Carries the resolved token, when there is one, and the HTTP status the controller
 * returns on rejection, so the 401, 403 and 429 distinction lives in the web layer rather
 * than in the core Result subtypes.
 *
 *   - 401, unauthenticated: a missing, blank, unknown, revoked or expired bearer token.
 *   - 403, forbidden: a valid token that lacks the required scope.
 *   - 429, throttled: too many rejected tokens from this address lately. It carries
 *     {@see $retryAfterSeconds} for the header of the same name.
 */
final readonly class ApiAuthResult
{
    // $token carries a default so this value object's own named constructors can
    // `new self(...)` it without tripping NoNewOfInjectableClassRule, which treats only
    // a required class-typed constructor parameter as an injectable dependency.
    private function __construct(
        public int       $status,
        public string    $error,
        public string    $errorCode,
        #[\SensitiveParameter]
        public ?ApiToken $token = null,
        public int       $retryAfterSeconds = 0,
    ) {}

    public function ok(): bool
    {
        return $this->token !== null && $this->status === 200;
    }

    public static function success(#[\SensitiveParameter] ApiToken $token): self
    {
        return new self(200, '', '', $token);
    }

    public static function unauthenticated(string $error): self
    {
        return new self(401, $error, 'unauthorized');
    }

    public static function forbidden(#[\SensitiveParameter] ApiToken $token, string $error): self
    {
        return new self(403, $error, 'forbidden', $token);
    }

    /**
     * Too many rejected tokens from this address.
     *
     * It answers 429 rather than another 401, because the two mean different things to a
     * caller: 401 says this token is wrong, and 429 says stop asking. A caller that
     * retries on 401 would otherwise loop forever against a throttle it cannot see.
     */
    public static function throttled(string $error, int $retryAfterSeconds): self
    {
        return new self(429, $error, 'too_many_requests', null, $retryAfterSeconds);
    }
}
