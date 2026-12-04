<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Api\V1;

use App\Web\Api\V1\Http\ErrorCode;
use App\Web\Api\V1\Http\Problem;
use App\Web\Api\V1\Http\V1Responder;
use App\Web\Http\Request;
use App\Web\Http\Response;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\OpenApiResponseValidator;

/**
 * The guard on the schema guard: each response the description does not allow is refused,
 * paired with the same response made valid, so the validator is reading the response rather
 * than passing everything.
 */
final class OpenApiResponseValidatorTest extends TestCase
{
    public function testAValidProblemPasses(): void
    {
        OpenApiResponseValidator::assertMatches($this->problem(), '/system/status', 'GET');
        $this->addToAssertionCount(1);
    }

    public function testAMissingFieldFails(): void
    {
        $this->expectFails(fn() => OpenApiResponseValidator::assertMatches(
            $this->withBody(['data' => ['version' => '1']]),
            '/system/status',
            'GET',
        ));
    }

    public function testAnUnknownFieldFails(): void
    {
        $body = json_decode($this->problem()->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        $body['ok'] = false;

        $this->expectFails(fn() => OpenApiResponseValidator::assertMatches(
            $this->withBody($body, 401, 'application/problem+json'),
            '/system/status',
            'GET',
        ));
    }

    public function testAnUnlistedStatusFails(): void
    {
        $this->expectFails(fn() => OpenApiResponseValidator::assertMatches(
            V1Responder::problem(new Request('GET', '/x'), new Problem(ErrorCode::Conflict, 'Taken.')),
            '/system/status',
            'GET',
        ));
    }

    public function testAnUnlistedMediaTypeFails(): void
    {
        $body = json_decode($this->problem()->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($body);

        $this->expectFails(fn() => OpenApiResponseValidator::assertMatches(
            $this->withBody($body, 401, 'application/json'),
            '/system/status',
            'GET',
        ));
    }

    private function problem(): Response
    {
        return V1Responder::problem(new Request('GET', '/api/v1/system/status'), new Problem(ErrorCode::Unauthenticated, 'No token.'));
    }

    /** @param array<mixed> $body */
    private function withBody(array $body, int $status = 200, string $mediaType = 'application/json'): Response
    {
        return new Response((string) json_encode($body), $status, [
            'Content-Type' => $mediaType . '; charset=UTF-8',
            'X-Request-Id' => '0123456789abcdef',
        ]);
    }

    private function expectFails(\Closure $assertion): void
    {
        $this->expectException(AssertionFailedError::class);
        $assertion();
    }
}
