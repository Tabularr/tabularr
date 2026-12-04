<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Api\V1\Idempotency;

use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Web\Api\V1\Idempotency\IdempotencyStore;
use App\Web\Api\V1\Idempotency\IdempotentRequests;
use App\Web\Api\V1\V1Caller;
use App\Web\Http\Request;
use App\Web\Http\Response;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;

/**
 * {@see IdempotentRequests} answers a key that other requests freed and took during its claim
 * as busy, so the caller retries rather than reading a server fault.
 */
final class IdempotentRequestsTest extends TestCase
{
    public function testAKeyTakenAgainDuringTheClaimIsBusy(): void
    {
        $store = self::createStub(IdempotencyStore::class);
        $store->method('claim')->willReturn(Result::invalidArgumentFailure('The Idempotency-Key was freed and taken again while this request read it.'));
        $ran = false;

        $response = (new IdempotentRequests($store, new ResultHandler(new SpyLogger())))->run(
            new Request('POST', '/api/v1/tags', [], ['Idempotency-Key' => 'busy', 'Content-Type' => 'application/json'], ['name' => 'Busy']),
            V1Caller::session(),
            static function () use (&$ran): Response {
                $ran = true;

                return new Response('', 204);
            },
        );

        self::assertFalse($ran);
        self::assertSame([409, '1'], [$response->getStatusCode(), $response->getHeaders()['Retry-After'] ?? null]);
        self::assertStringContainsString('"code":"idempotency_key_in_use"', $response->getBody());
    }
}
