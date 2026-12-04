<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Api\V1;

use App\Config\AppDataRoot;
use App\Web\Api\V1\Controllers\SpecController;
use App\Web\Http\Request;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\OpenApiResponseValidator;

/**
 * `GET /api/v1/openapi.json` serves the built description as it is, and an install missing
 * the file says so rather than answering an empty body.
 */
final class SpecControllerTest extends TestCase
{
    protected function tearDown(): void
    {
        AppDataRoot::setAppRootForTests(null);
    }

    public function testItServesTheBuiltDescription(): void
    {
        $response = (new SpecController())->openapi(new Request('GET', '/api/v1/openapi.json'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame((string) file_get_contents(dirname(__DIR__, 5) . '/api/openapi.json'), $response->getBody());
        OpenApiResponseValidator::assertMatches($response, '/openapi.json', 'GET');
    }

    public function testAMissingFileIsUnavailable(): void
    {
        AppDataRoot::setAppRootForTests(sys_get_temp_dir() . '/no-such-program-root-' . bin2hex(random_bytes(4)));

        $response = (new SpecController())->openapi(new Request('GET', '/api/v1/openapi.json'));

        self::assertSame(503, $response->getStatusCode());
        OpenApiResponseValidator::assertMatches($response, '/openapi.json', 'GET');
    }
}
