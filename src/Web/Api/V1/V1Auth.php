<?php

declare(strict_types=1);

namespace App\Web\Api\V1;

use App\Web\Api\ApiAuthGuard;
use App\Web\Api\ApiAuthResult;
use App\Web\Api\V1\Http\ErrorCode;
use App\Web\Api\V1\Http\JsonBody;
use App\Web\Api\V1\Http\Problem;
use App\Web\Http\Request;
use App\Web\Security\OversizedBodyGuard;

/**
 * Resolves the caller of a v1 request and checks it holds the scope the endpoint needs.
 *
 * A request carrying `Authorization: Bearer` is checked by {@see ApiAuthGuard}, which also
 * counts and logs a refusal. Any other request reached v1 through the kernel's session gate
 * and CSRF check, so it is the browser session and holds every scope. Every v1 endpoint calls
 * {@see authorize()} first.
 */
final class V1Auth
{
    public function __construct(private readonly ApiAuthGuard $apiAuthGuard) {}

    public function authorize(Request $request, string $scope): V1Caller|Problem
    {
        if ($request->bearerToken() === '') {
            return self::unreadBody($request) ?? V1Caller::session();
        }

        $auth = $this->apiAuthGuard->authenticate($request, $scope);
        if ($auth->ok() && $auth->token !== null) {
            // Every endpoint authorizes before it reads a field, so a body memory has no room for
            // is answered here and no endpoint takes it for an empty one.
            $refusal = $request->bodyRefusal();

            return $refusal !== null
                ? OversizedBodyGuard::problemFor($refusal)
                : self::unreadBody($request) ?? V1Caller::token($auth->token);
        }
        $this->apiAuthGuard->logRefusal($request, $auth);

        return self::problemFor($auth, $scope);
    }

    /**
     * The problem that refuses a body on a method that takes none, or null. No v1 `GET` or
     * `DELETE` reads a body, so the check here holds for each of them.
     */
    private static function unreadBody(Request $request): ?Problem
    {
        return in_array($request->getMethod(), ['GET', 'HEAD', 'DELETE'], true) ? JsonBody::refuseAny($request) : null;
    }

    /** The problem a refused token answers with. The `/hooks/` routes answer it too. */
    public static function problemFor(ApiAuthResult $auth, string $scope): Problem
    {
        if ($auth->error === ApiAuthGuard::QUERY_TOKEN) {
            return new Problem(ErrorCode::Unauthenticated, ApiAuthGuard::QUERY_TOKEN_ADVICE);
        }

        return match ($auth->status) {
            403 => new Problem(ErrorCode::Forbidden, sprintf('The API token does not hold the %s scope.', $scope)),
            429 => new Problem(ErrorCode::Throttled, 'Too many requests with a rejected API token from this address.', [], $auth->retryAfterSeconds),
            default => new Problem(ErrorCode::Unauthenticated, 'The API token is invalid, revoked, or expired.'),
        };
    }
}
