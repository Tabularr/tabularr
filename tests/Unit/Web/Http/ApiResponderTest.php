<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Http;

use App\Web\Http\ApiResponder;
use App\Web\Http\Response;
use PHPUnit\Framework\TestCase;

final class ApiResponderTest extends TestCase
{
    /** @return array<string, mixed> */
    private function decodeBody(Response $response): array
    {
        /** @var array<string, mixed> $body */
        $body = json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        return $body;
    }

    // ok()

    public function testOkReturnsSuccessResponse(): void
    {
        $response = ApiResponder::ok(['id' => 1]);

        self::assertSame(200, $response->getStatusCode());
        $body = $this->decodeBody($response);
        self::assertTrue($body['ok']);
        self::assertSame(['id' => 1], $body['data']);
        self::assertNull($body['error']);
    }

    public function testOkReturnsCustomStatusCode(): void
    {
        $response = ApiResponder::ok(['created' => true], 201);

        self::assertSame(201, $response->getStatusCode());
    }

    public function testOkReturnsEmptyDataByDefault(): void
    {
        $response = ApiResponder::ok();

        $body = $this->decodeBody($response);
        self::assertSame([], $body['data']);
    }

    // error()

    public function testErrorReturnsFailureResponse(): void
    {
        $response = ApiResponder::error('Something went wrong');

        self::assertSame(400, $response->getStatusCode());
        $body = $this->decodeBody($response);
        self::assertFalse($body['ok']);
        /** @var array{code: string, message: string, meta: array<string, mixed>} $error */
        $error = $body['error'];
        self::assertSame('bad_request', $error['code']);
        self::assertSame('Something went wrong', $error['message']);
    }

    public function testErrorReturnsCustomCode(): void
    {
        $response = ApiResponder::error('Not found', 404, 'not_found');

        $body = $this->decodeBody($response);
        self::assertSame(404, $response->getStatusCode());
        /** @var array{code: string, message: string, meta: array<string, mixed>} $error */
        $error = $body['error'];
        self::assertSame('not_found', $error['code']);
    }

    public function testErrorIncludesMeta(): void
    {
        $response = ApiResponder::error('Validation failed', 422, 'validation', ['fields' => ['name']]);

        $body = $this->decodeBody($response);
        /** @var array{code: string, message: string, meta: array<string, mixed>} $error */
        $error = $body['error'];
        self::assertSame(['fields' => ['name']], $error['meta']);
    }

    public function testErrorMetaIsEmptyByDefault(): void
    {
        $response = ApiResponder::error('Bad request');

        $body = $this->decodeBody($response);
        /** @var array{code: string, message: string, meta: array<string, mixed>} $error */
        $error = $body['error'];
        self::assertSame([], $error['meta']);
    }
}
