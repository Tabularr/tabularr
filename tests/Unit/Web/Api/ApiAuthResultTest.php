<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Api;

use App\Auth\ApiToken;
use App\Web\Api\ApiAuthResult;
use PHPUnit\Framework\TestCase;

/**
 * Covers {@see ApiAuthResult}. The ApiAuthGuard outcome that keeps the 401-vs-403 HTTP
 * distinction in the web layer.
 *
 * Pinned: the three named constructors set the right status/errorCode/token, and ok() is true
 * only for a success (a token AND a 200), never for a 403 which also carries a token.
 */
final class ApiAuthResultTest extends TestCase
{
    private static function token(): ApiToken
    {
        return new ApiToken(
            id: 1,
            label: 'test',
            token: 'tok',
            scopes: ['read'],
            revokedAt: null,
            lastUsedAt: null,
            createdAt: '2026-07-18 00:00:00',
            updatedAt: '2026-07-18 00:00:00',
        );
    }

    public function testSuccessCarriesTheTokenAndIsOk(): void
    {
        $token = self::token();
        $result = ApiAuthResult::success($token);

        self::assertSame(200, $result->status);
        self::assertSame('', $result->error);
        self::assertSame('', $result->errorCode);
        self::assertSame($token, $result->token);
        self::assertTrue($result->ok());
    }

    public function testUnauthenticatedIs401WithNoToken(): void
    {
        $result = ApiAuthResult::unauthenticated('missing bearer token');

        self::assertSame(401, $result->status);
        self::assertSame('missing bearer token', $result->error);
        self::assertSame('unauthorized', $result->errorCode);
        self::assertNull($result->token);
        self::assertFalse($result->ok());
    }

    public function testForbiddenIs403AndCarriesTheTokenButIsNotOk(): void
    {
        // 403 carries a valid token (it authenticated) yet lacks scope. Ok() must still be
        // false because the status is not 200. This is the case a token-only ok() would miss.
        $token = self::token();
        $result = ApiAuthResult::forbidden($token, 'scope missing');

        self::assertSame(403, $result->status);
        self::assertSame('scope missing', $result->error);
        self::assertSame('forbidden', $result->errorCode);
        self::assertSame($token, $result->token);
        self::assertFalse($result->ok());
    }
}
