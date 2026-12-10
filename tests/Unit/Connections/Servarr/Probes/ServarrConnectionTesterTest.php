<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Probes;

use App\Connections\Registry\ConnectionHttp;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypeDescriptor;
use App\Connections\Registry\ConnectionTypes;
use App\Connections\Registry\ScanRequests;
use App\Connections\Servarr\Probes\ServarrConnectionTester;
use App\Core\Http\HttpClient;
use App\Kernel\Definitions\ConnectionsDefinitions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Connections\FakeConnectionModule;
use Tests\Support\Http\ConnectionHttpFixture as Fixture;

/**
 * The Servarr tester reads each type's API version and names the type in its message. A failed
 * status route on a service whose GET /api no longer names that version says so.
 *
 * @phpstan-import-type HttpResponse from HttpClient
 */
final class ServarrConnectionTesterTest extends TestCase
{
    public function testItServesTheThreeMediaManagers(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response()]);

        self::assertSame(['radarr', 'sonarr', 'lidarr'], (new ServarrConnectionTester(new ConnectionHttp($fixture->http, $fixture->logger)))->types());
    }

    public function testLidarrIsAskedOnApiVersionOne(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('{"version":"2.9"}')]);
        $result = (new ServarrConnectionTester(new ConnectionHttp($fixture->http, $fixture->logger)))
            ->test('lidarr', ['address' => 'fixture.invalid', 'api_key' => ' key '], []);

        self::assertSame(
            [true, 'Connected to Lidarr 2.9.', [['get', 'http://fixture.invalid/api/v1/system/status', ['X-Api-Key: key'], ['log_failure' => false]]]],
            [$result->isSuccess(), $result->getValue()->message, $fixture->requests],
        );
    }

    public function testATypeWithNoServarrMetadataIsRefusedWithoutARequest(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response()]);
        $result = (new ServarrConnectionTester(new ConnectionHttp($fixture->http, $fixture->logger)))
            ->test('plex', ['address' => 'fixture.invalid'], []);

        self::assertSame([true, 'Unsupported connection type "plex".', 'ConnectionTester', []], [$result->isFailure(), $result->getMessage(), $result->getCategory(), $fixture->requests]);
    }

    public function testConnectionMessageUsesTheCatalogLabel(): void
    {
        FakeConnectionModule::$descriptors = [
            new ConnectionTypeDescriptor('sonarr', ConnectionRole::MediaManager, 'Fake Server', 1234, null, ScanRequests::Off),
        ];
        ConnectionTypes::install([FakeConnectionModule::class]);
        try {
            $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('{}')]);
            $result = (new ServarrConnectionTester(new ConnectionHttp($fixture->http, $fixture->logger)))
                ->test('sonarr', ['address' => 'fixture.invalid', 'api_key' => 'key'], []);
            self::assertTrue($result->isSuccess());
            self::assertSame('Connected to Fake Server.', $result->getValue()->message);
        } finally {
            ConnectionTypes::install(ConnectionsDefinitions::MODULES);
        }
    }


    public function testMalformedStatusJsonOmitsTheVersion(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('{broken')]);
        $result = (new ServarrConnectionTester(new ConnectionHttp($fixture->http, $fixture->logger)))
            ->test('sonarr', ['address' => 'fixture.invalid', 'api_key' => 'key'], []);
        self::assertTrue($result->isSuccess());
        self::assertSame('Connected to Sonarr.', $result->getValue()->message);
    }

    /** Sonarr 4 and Sonarr 5 both answer the v3 status route, so neither is asked about /api. */
    #[DataProvider('sonarrVersions')]
    public function testASonarrThatServesV3ConnectsWithOneRequest(string $version): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('{"version":"' . $version . '"}')]);
        $result = self::tester($fixture)->test('sonarr', ['address' => 'fixture.invalid', 'api_key' => 'key'], []);

        self::assertSame(
            [true, 'Connected to Sonarr ' . $version . '.', ['http://fixture.invalid/api/v3/system/status']],
            [$result->isSuccess(), $result->getValue()->message, array_column($fixture->requests, 1)],
        );
    }

    /** @return array<string, array{string}> */
    public static function sonarrVersions(): array
    {
        return ['Sonarr 4' => ['4.0.20.3012'], 'Sonarr 5' => ['5.0.0.2742']];
    }

    public function testASonarrWhoseApiNoLongerNamesV3SaysWhichVersionItServes(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [
            Fixture::response('{"message":"Not found"}', 404, 'HTTP 404'),
            Fixture::response('{"current":"v6","deprecated":["v5"]}'),
        ]);
        $result = self::tester($fixture)->test('sonarr', ['address' => 'fixture.invalid', 'api_key' => 'key'], ['timeout' => 5]);

        self::assertSame([
            true,
            'Sonarr no longer serves API v3, the version Tabularr uses. It serves v6, so keep Sonarr on a release '
                . 'that still serves v3 until Tabularr supports v6.',
            'ConnectionTester',
            [
                ['get', 'http://fixture.invalid/api/v3/system/status', ['X-Api-Key: key'], ['timeout' => 5, 'log_failure' => false]],
                ['get', 'http://fixture.invalid/api', ['X-Api-Key: key'], ['timeout' => 5, 'log_failure' => false]],
            ],
        ], [$result->isInvalidArgumentFailure(), $result->getMessage(), $result->getCategory(), $fixture->requests]);
    }

    /**
     * A failed status route on a Sonarr that still names v3, current on Sonarr 4 and
     * deprecated on Sonarr 5, keeps the status failure. So does an /api answer that is an
     * error or carries no version lists.
     *
     * @param HttpResponse $api
     */
    #[DataProvider('apiAnswersThatGiveNoVerdict')]
    public function testAnApiAnswerThatStillNamesV3KeepsTheStatusFailure(array $api): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [
            Fixture::response('{"message":"Internal error"}', 500, 'HTTP 500'),
            $api,
        ]);
        $result = self::tester($fixture)->test('sonarr', ['address' => 'fixture.invalid', 'api_key' => 'key'], []);

        self::assertSame(
            [true, 'Sonarr at fixture.invalid answered with an error of its own.', ['http://fixture.invalid/api/v3/system/status', 'http://fixture.invalid/api']],
            [$result->isFailure(), $result->getMessage(), array_column($fixture->requests, 1)],
        );
    }

    /** @return array<string, array{HttpResponse}> */
    public static function apiAnswersThatGiveNoVerdict(): array
    {
        return [
            'Sonarr 4 capture' => [Fixture::response(self::capture('sonarr4-api-root.json'))],
            'Sonarr 5 capture' => [Fixture::response(self::capture('sonarr5-api-root.json'))],
            'an error' => [Fixture::response('{"current":"v6","deprecated":[]}', 503, 'HTTP 503')],
            'no lists' => [Fixture::response('{"current":"v6"}')],
            'not JSON' => [Fixture::response('<html>Bad gateway</html>')],
        ];
    }

    /**
     * A status route that gave no HTTP answer leaves nothing to ask /api about, and a refused
     * key would be refused there too.
     *
     * @param HttpResponse $status
     */
    #[DataProvider('statusFailuresWithNoSecondRequest')]
    public function testATransportFailureOrARefusedKeyMakesNoSecondRequest(array $status, string $message): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [$status, Fixture::response('{"current":"v6","deprecated":[]}')]);
        $result = self::tester($fixture)->test('sonarr', ['address' => 'fixture.invalid', 'api_key' => 'key'], []);

        self::assertSame([true, $message, 1], [$result->isFailure(), $result->getMessage(), count($fixture->requests)]);
    }

    /** @return array<string, array{HttpResponse, string}> */
    public static function statusFailuresWithNoSecondRequest(): array
    {
        return [
            'refused connection' => [Fixture::response('', 0, 'Connection refused'), 'Sonarr did not answer at fixture.invalid; nothing is accepting connections there.'],
            'a refused key' => [Fixture::response('{"message":"Unauthorized"}', 401, 'HTTP 401'), 'Sonarr at fixture.invalid refused the API key.'],
            'a forbidden key' => [Fixture::response('{"message":"Forbidden"}', 403, 'HTTP 403'), 'Sonarr at fixture.invalid refused the API key.'],
        ];
    }

    /** Lidarr is held to its own version, v1, which its /api names as current. */
    public function testLidarrIsHeldToApiVersionOne(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [
            Fixture::response('{"message":"Not found"}', 404, 'HTTP 404'),
            Fixture::response('{"current":"v1","deprecated":[]}'),
        ]);
        $result = self::tester($fixture)->test('lidarr', ['address' => 'fixture.invalid', 'api_key' => 'key'], []);

        self::assertSame([true, 'Lidarr at fixture.invalid answered with an error of its own. Check the address, the port, and the URL base.'], [$result->isFailure(), $result->getMessage()]);
    }

    private static function tester(Fixture $fixture): ServarrConnectionTester
    {
        return new ServarrConnectionTester(new ConnectionHttp($fixture->http, $fixture->logger));
    }

    private static function capture(string $name): string
    {
        $body = file_get_contents(dirname(__DIR__, 5) . '/tests/Fixtures/Servarr/' . $name);
        self::assertIsString($body);

        return $body;
    }
}
