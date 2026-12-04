<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Unmanic;

use App\Connections\Registry\ConnectionHttp;
use App\Connections\Unmanic\UnmanicConnectionTester;
use App\Core\Http\HttpClient;
use PHPUnit\Framework\TestCase;
use Tests\Support\Http\ConnectionHttpFixture as Fixture;

/** The Unmanic tester reads the version, then the worker status the file-use check starts with. */
final class UnmanicConnectionTesterTest extends TestCase
{
    public function testItReadsTheVersionThenTheWorkers(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('{"version": "0.4.1~1c324b8"}'), Fixture::response('{"workers_status": []}')]);
        $tester = new UnmanicConnectionTester(new ConnectionHttp($fixture->http, $fixture->logger));
        $result = $tester->test('unmanic', ['address' => 'fixture.invalid', 'port' => 8888], []);

        self::assertSame(
            [['unmanic'], 'Connected to Unmanic 0.4.1~1c324b8.', [
                ['get', 'http://fixture.invalid:8888/unmanic/api/v2/version/read'],
                ['get', 'http://fixture.invalid:8888/unmanic/api/v2/workers/status'],
            ]],
            [$tester->types(), $result->getValue()->message, array_map(static fn(array $request): array => array_slice($request, 0, 2), $fixture->requests)],
        );
    }

    public function testAProxyAskingForAuthenticationFailsTheTest(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('{}', 401)]);
        $result = (new UnmanicConnectionTester(new ConnectionHttp($fixture->http, $fixture->logger)))->test('unmanic', ['address' => 'fixture.invalid'], []);

        self::assertSame([false, 'Unmanic requires authentication, which this connection does not support (HTTP 401).'], [$result->isSuccess(), $result->getMessage()]);
    }

    public function testAnUnreadableVersionStillConnects(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('{broken'), Fixture::response('{}')]);
        $result = (new UnmanicConnectionTester(new ConnectionHttp($fixture->http, $fixture->logger)))->test('unmanic', ['address' => 'fixture.invalid'], []);

        self::assertTrue($result->isSuccess());
        self::assertSame('Connected to Unmanic.', $result->getValue()->message);
    }
}
