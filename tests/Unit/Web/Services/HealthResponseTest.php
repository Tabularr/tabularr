<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Web\Services\HealthResponse;
use PHPUnit\Framework\TestCase;

/**
 * The shape of `/api/health`, whose status code is what an uptime monitor reads and whose
 * `service` is what the desktop window, the Windows launcher and the restart overlay match.
 */
final class HealthResponseTest extends TestCase
{
    public function testAServingAppAnswers200(): void
    {
        $response = HealthResponse::build('idle', false, 'ok');
        $body = json_decode($response->getBody(), true);

        self::assertSame(200, $response->getStatusCode());
        self::assertIsArray($body);
        self::assertSame(
            ['ok' => true, 'service' => 'tabularr', 'status' => 'idle', 'storage' => 'ok'],
            array_intersect_key($body, ['ok' => 1, 'service' => 1, 'status' => 1, 'storage' => 1]),
        );
        self::assertArrayHasKey('time', $body);
        self::assertArrayHasKey('launch', $body);
    }

    public function testAnAppThatWaitsForAPersonAnswers503AndStillNamesItself(): void
    {
        $response = HealthResponse::build('failed', true, 'ok');
        $body = json_decode($response->getBody(), true);

        self::assertSame(503, $response->getStatusCode());
        self::assertIsArray($body);
        self::assertSame([false, 'tabularr', 'failed'], [$body['ok'], $body['service'], $body['status']]);
    }

    /** Before the boot probe has run there is no storage verdict, and none is claimed. */
    public function testAnAnswerBeforeTheBootProbeCarriesNoStorage(): void
    {
        $body = json_decode(HealthResponse::build('config_incompatible', true, null)->getBody(), true);

        self::assertIsArray($body);
        self::assertArrayNotHasKey('storage', $body);
        self::assertSame('config_incompatible', $body['status']);
    }

    /** A cached 200 from before a restart would end the restart overlay's wait at once. */
    public function testTheAnswerIsNeverCached(): void
    {
        $headers = array_change_key_case(HealthResponse::build('idle', false, 'ok')->getHeaders());

        self::assertSame('no-store', $headers['cache-control'] ?? null);
    }
}
