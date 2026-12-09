<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Tdarr;

use App\Connections\Registry\ConnectionHttp;
use App\Connections\Tdarr\TdarrConnectionTester;
use App\Core\Http\HttpClient;
use PHPUnit\Framework\TestCase;
use Tests\Support\Http\ConnectionHttpFixture as Fixture;

/** The Tdarr tester reads the version from the status endpoint and proves the key on the queue read. */
final class TdarrConnectionTesterTest extends TestCase
{
    public function testItReadsTheStatusThenTheQueue(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('{"version":"3.00.00"}'), Fixture::response('{"array":[]}')]);
        $tester = new TdarrConnectionTester(new ConnectionHttp($fixture->http, $fixture->logger));
        $result = $tester->test('tdarr', ['address' => 'fixture.invalid', 'port' => 8265, 'api_key' => 'key'], []);

        self::assertSame(
            [['tdarr'], 'Connected to Tdarr 3.00.00.', [['get', 'http://fixture.invalid:8265/api/v2/status'], ['post', 'http://fixture.invalid:8265/api/v2/client/status-tables']]],
            [$tester->types(), $result->getValue()->message, array_map(static fn(array $request): array => array_slice($request, 0, 2), $fixture->requests)],
        );
    }

    public function testAQueueThatRefusesTheKeyFailsTheTestThoughTheStatusAnswered(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('{"version":"3.00.00"}'), Fixture::response('{}', 401)]);
        $result = (new TdarrConnectionTester(new ConnectionHttp($fixture->http, $fixture->logger)))->test('tdarr', ['address' => 'fixture.invalid', 'api_key' => 'wrong'], []);

        self::assertSame([false, 'Tdarr at fixture.invalid refused the API key.'], [$result->isSuccess(), $result->getMessage()]);
    }

    public function testMalformedStatusJsonKeepsTheAuthenticatedConnectionWithoutAVersion(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('{broken'), Fixture::response('{}')]);
        $result = (new TdarrConnectionTester(new ConnectionHttp($fixture->http, $fixture->logger)))
            ->test('tdarr', ['address' => 'fixture.invalid', 'api_key' => 'key'], []);
        self::assertTrue($result->isSuccess());
        self::assertSame('Connected to Tdarr.', $result->getValue()->message);
    }

}
