<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Registry;

use App\Connections\Registry\ConnectionProbe;
use App\Core\Http\HttpClient;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Tests\Support\Connections\ConnectionPorts;

/**
 * Drives ConnectionProbe over a mocked HttpClient, asserting the probe URL it
 * assembles from raw connection fields and the reachable / unreachable / auth-fail
 * mapping of the response onto the Result subtype and message. No real service is
 * contacted. Only the HTTP boundary is injected.
 */
final class ConnectionProbeTest extends TestCase
{
    private ?string $requestedUrl = null;
    /** @var array<array-key, mixed> Headers of the last request. */
    private array $requestedHeaders = [];

    /**
 * @param array{ok?: bool, status?: int, body?: string, error?: ?string} $response
 * @return HttpClient&MockObject
 */
    private function client(array $response): HttpClient
    {
        $full = [
            'ok'     => $response['ok'] ?? true,
            'status' => $response['status'] ?? 200,
            'body'   => $response['body'] ?? '{}',
            'error'  => $response['error'] ?? null,
            'errno'  => $response['errno'] ?? 0,
        ];

        /** @var HttpClient&MockObject $client */
        $client = self::createStub(HttpClient::class);
        $client->method('get')->willReturnCallback(
            function (string $url, array $headers = []) use ($full): array {
                // The first request is the one that proves the credential. Plex reads /identity after it.
                if ($this->requestedUrl === null) {
                    $this->requestedUrl = $url;
                    $this->requestedHeaders = $headers;
                }
                return $full;
            },
        );
        $client->method('post')->willReturn(['ok' => true, 'status' => 200, 'body' => '{"array":[],"totalCount":0}', 'error' => null]);

        return $client;
    }

    private function tester(HttpClient $client): ConnectionProbe
    {
        return ConnectionPorts::probe($client, self::createStub(LoggerInterface::class));
    }

    public function testSupportedTypesAreExplicit(): void
    {
        $probe = $this->tester($this->client([]));

        self::assertTrue($probe->supports(' Radarr '));
        self::assertTrue($probe->supports('JELLYFIN'));
        self::assertFalse($probe->supports('custom'));
    }

    public function testBackgroundHttpOptionsReachTheTransport(): void
    {
        $options = ['connect_timeout' => 2, 'timeout' => 5, 'log_failure' => false];
        $client = $this->createMock(HttpClient::class);
        $client->expects(self::once())
            ->method('get')
            ->with('http://host/api/v3/system/status', ['X-Api-Key: k'], $options)
            ->willReturn(['ok' => true, 'status' => 200, 'body' => '{"version":"5.1"}', 'error' => null]);

        $result = $this->tester($client)->test(
            ['type' => 'radarr', 'address' => 'host', 'api_key' => 'k'],
            $options,
        );

        self::assertTrue($result->isSuccess());
    }

    // URL assembly

    public function testProbesArrSystemStatusWithSchemePortAndBasePath(): void
    {
        $sut = $this->tester($this->client(['ok' => true, 'body' => '{"version":"4.0.5"}']));

        $result = $sut->test([
            'type'     => 'sonarr',
            'address'  => 'host',
            'port'     => 8989,
            'ssl'      => true,
            'base_url' => '/sonarr/',
            'api_key'  => 'k',
        ]);

        self::assertTrue($result->isSuccess());
        self::assertSame('https://host:8989/sonarr/api/v3/system/status', $this->requestedUrl);
        self::assertSame('Connected to Sonarr 4.0.5.', $result->getValue()->message);
    }

    public function testProbesTdarrStatusEndpoint(): void
    {
        $sut = $this->tester($this->client(['ok' => true, 'body' => '{"tdarrVersion":"2.0"}']));

        $result = $sut->test(['type' => 'tdarr', 'address' => 'box', 'port' => 8265]);

        self::assertTrue($result->isSuccess());
        self::assertSame('http://box:8265/api/v2/status', $this->requestedUrl);
        self::assertSame('Connected to Tdarr 2.0.', $result->getValue()->message);
    }

    /**
     * Tdarr answers its status endpoint whatever the key, so the key is proved by the queue
     * read, which is what the file-use check asks. A refused queue read fails the test.
     */
    public function testTdarrProvesTheKeyWithTheQueueRead(): void
    {
        $posted = [];
        $client = self::createStub(HttpClient::class);
        $client->method('get')->willReturn(['ok' => true, 'status' => 200, 'body' => '{"version":"3.00.00"}', 'error' => null]);
        $client->method('post')->willReturnCallback(static function (string $url, array $headers, array $body) use (&$posted): array {
            $posted[] = [$url, $headers, $body];
            return ['ok' => false, 'status' => 401, 'body' => '{"status":401,"message":"Invalid API key"}', 'error' => 'HTTP 401'];
        });

        $wrong = $this->tester($client)->test(['type' => 'tdarr', 'address' => 'box', 'port' => 8265, 'api_key' => 'tapi_wrong']);
        $none = $this->tester($client)->test(['type' => 'tdarr', 'address' => 'box', 'port' => 8265]);

        self::assertSame(
            [
                [true, 'Tdarr at box:8265 refused the API key.'],
                [true, 'Tdarr requires authentication but no API key was provided (HTTP 401).'],
            ],
            [
                [$wrong->isInvalidArgumentFailure(), $wrong->getMessage()],
                [$none->isInvalidArgumentFailure(), $none->getMessage()],
            ],
        );
        self::assertSame([
            'http://box:8265/api/v2/client/status-tables',
            ['Accept: application/json', 'X-Api-Key: tapi_wrong'],
            ['data' => ['filters' => [], 'sorts' => [], 'opts' => ['table' => 'table1'], 'start' => 0, 'pageSize' => 1]],
        ], $posted[0]);
    }

    /** A Tdarr whose status answers and whose queue read does not is unreachable, not connected. */
    public function testTdarrQueueReadThatFailsIsUnreachable(): void
    {
        $client = self::createStub(HttpClient::class);
        $client->method('get')->willReturn(['ok' => true, 'status' => 200, 'body' => '{"version":"3.00.00"}', 'error' => null]);
        $client->method('post')->willReturn(['ok' => false, 'status' => 0, 'body' => '', 'error' => 'Connection refused', 'errno' => CURLE_COULDNT_CONNECT]);

        $result = $this->tester($client)->test(['type' => 'tdarr', 'address' => 'box', 'api_key' => 'tapi_key']);

        self::assertSame([true, 'Tdarr did not answer at box; nothing is accepting connections there.'], [$result->isInvalidArgumentFailure(), $result->getMessage()]);
    }

    /** A status read that fails stops the test before the queue read. */
    public function testTdarrStatusFailureSkipsTheQueueRead(): void
    {
        $client = $this->createMock(HttpClient::class);
        $client->method('get')->willReturn(['ok' => false, 'status' => 0, 'body' => '', 'error' => 'Connection refused', 'errno' => CURLE_COULDNT_CONNECT]);
        $client->expects(self::never())->method('post');

        $result = $this->tester($client)->test(['type' => 'tdarr', 'address' => 'box', 'api_key' => 'tapi_key']);

        self::assertSame([true, 'Tdarr did not answer at box; nothing is accepting connections there.'], [$result->isInvalidArgumentFailure(), $result->getMessage()]);
    }

    /** A thrown queue read is a failure that names the queue URL. */
    public function testTdarrQueueReadThatThrowsNamesTheUrl(): void
    {
        $client = self::createStub(HttpClient::class);
        $client->method('get')->willReturn(['ok' => true, 'status' => 200, 'body' => '{}', 'error' => null]);
        $client->method('post')->willThrowException(new \RuntimeException('Operation timed out'));

        $result = $this->tester($client)->test(['type' => 'tdarr', 'address' => 'box', 'api_key' => 'tapi_key']);

        self::assertSame(
            [true, 'Request to http://box/api/v2/client/status-tables failed: Operation timed out'],
            [$result->isInvalidArgumentFailure(), $result->getMessage()],
        );
    }

    public function testRadarrTypeUsesRadarrLabel(): void
    {
        $sut = $this->tester($this->client(['ok' => true, 'body' => '{"version":"5.1"}']));

        $result = $sut->test(['type' => 'radarr', 'address' => 'host', 'api_key' => 'k']);

        self::assertTrue($result->isSuccess());
        self::assertSame('Connected to Radarr 5.1.', $result->getValue()->message);
    }

    public function testLidarrProbesV1SystemStatusWithLidarrLabel(): void
    {
        // Lidarr is a v1 API. It must NOT be pinged on the v3 Sonarr/Radarr path.
        $sut = $this->tester($this->client(['ok' => true, 'body' => '{"version":"2.6"}']));

        $result = $sut->test(['type' => 'lidarr', 'address' => 'host', 'api_key' => 'k']);

        self::assertTrue($result->isSuccess());
        self::assertSame('http://host/api/v1/system/status', $this->requestedUrl);
        self::assertSame('Connected to Lidarr 2.6.', $result->getValue()->message);
    }

    public function testPlexProbesTheSectionListWhichNeedsTheToken(): void
    {
        // /identity answers without a token, so it cannot prove the key.
        $sut = $this->tester($this->client([
            'ok'   => true,
            'body' => '{"MediaContainer":{"size":3,"Directory":[{"key":"1"},{"key":"2"},{"key":"3"}]}}',
        ]));

        $result = $sut->test(['type' => 'plex', 'address' => 'host', 'port' => 32400, 'api_key' => 'tok']);

        self::assertTrue($result->isSuccess());
        self::assertSame('http://host:32400/library/sections', $this->requestedUrl);
        self::assertSame('Connected to Plex, with 3 libraries.', $result->getValue()->message);
    }

    public function testPlexAuthFailureWithTokenReportsRejectedToken(): void
    {
        $sut = $this->tester($this->client(['ok' => false, 'status' => 401, 'error' => 'Unauthorized']));

        $result = $sut->test(['type' => 'plex', 'address' => 'host', 'api_key' => 'bad']);

        self::assertTrue($result->isInvalidArgumentFailure());
        self::assertStringContainsString('Plex at host refused the token.', $result->getMessage());
    }

    public function testUnknownTypeIsRejectedWithoutHttp(): void
    {
        /** @var HttpClient&MockObject $client */
        $client = $this->createMock(HttpClient::class);
        $client->expects($this->never())->method('get');

        $sut = ConnectionPorts::probe($client, self::createStub(LoggerInterface::class));
        $result = $sut->test(['type' => 'whatever', 'address' => 'host']);

        self::assertTrue($result->isInvalidArgumentFailure());
        self::assertStringContainsString('Unsupported connection type "whatever"', $result->getMessage());
    }

    // Invalid input

    public function testBlankAddressYieldsInvalidUrlFailureWithoutHttp(): void
    {
        /** @var HttpClient&MockObject $client */
        $client = $this->createMock(HttpClient::class);
        $client->expects($this->never())->method('get');

        $sut = ConnectionPorts::probe($client, self::createStub(LoggerInterface::class));
        $result = $sut->test(['type' => 'sonarr', 'address' => '   ']);

        self::assertTrue($result->isInvalidArgumentFailure());
        self::assertStringContainsString('Invalid Sonarr URL', $result->getMessage());
    }

    // Reachability / auth mapping

    public function testAuthFailureWithApiKeyReportsRejectedKey(): void
    {
        $sut = $this->tester($this->client(['ok' => false, 'status' => 401, 'error' => 'Unauthorized']));

        $result = $sut->test(['type' => 'sonarr', 'address' => 'host', 'api_key' => 'wrong']);

        self::assertTrue($result->isInvalidArgumentFailure());
        self::assertStringContainsString('Sonarr at host refused the API key.', $result->getMessage());
    }

    public function testAuthFailureWithoutApiKeyReportsMissingKey(): void
    {
        $sut = $this->tester($this->client(['ok' => false, 'status' => 403, 'error' => 'Forbidden']));

        $result = $sut->test(['type' => 'sonarr', 'address' => 'host']);

        self::assertTrue($result->isInvalidArgumentFailure());
        self::assertStringContainsString('no API key was provided (HTTP 403)', $result->getMessage());
    }

    public function testARequestNothingAnsweredReportsUnreachable(): void
    {
        $sut = $this->tester($this->client(['ok' => false, 'status' => 0, 'error' => 'Connection refused', 'errno' => CURLE_COULDNT_CONNECT]));

        $result = $sut->test(['type' => 'sonarr', 'address' => 'host', 'api_key' => 'k']);

        self::assertTrue($result->isInvalidArgumentFailure());
        self::assertStringContainsString('Sonarr did not answer at host; nothing is accepting connections there.', $result->getMessage());
    }

    public function testTdarrAuthFailureRejectedKey(): void
    {
        $sut = $this->tester($this->client(['ok' => false, 'status' => 401, 'error' => 'nope']));

        $result = $sut->test(['type' => 'tdarr', 'address' => 'box', 'api_key' => 'x']);

        self::assertTrue($result->isInvalidArgumentFailure());
        self::assertStringContainsString('Tdarr at box refused the API key.', $result->getMessage());
    }

    public function testThrownTransportErrorIsCaughtAsFailure(): void
    {
        /** @var HttpClient&MockObject $client */
        $client = self::createStub(HttpClient::class);
        $client->method('get')->willThrowException(new \RuntimeException('socket blew up'));

        $sut = ConnectionPorts::probe($client, self::createStub(LoggerInterface::class));
        $result = $sut->test(['type' => 'sonarr', 'address' => 'host', 'api_key' => 'k']);

        self::assertTrue($result->isInvalidArgumentFailure());
        self::assertStringContainsString('failed: socket blew up', $result->getMessage());
    }

    public function testOkResponseCarryingErrorFieldIsTreatedAsUnreachable(): void
    {
        // ok=true but a non-null error must still map to a failure (the || guard).
        $sut = $this->tester($this->client(['ok' => true, 'status' => 200, 'error' => 'partial read']));

        $result = $sut->test(['type' => 'sonarr', 'address' => 'host', 'api_key' => 'k']);

        self::assertTrue($result->isInvalidArgumentFailure());
        self::assertStringContainsString('Sonarr at host sent an answer Tabularr could not read.', $result->getMessage());
    }

    // Jellyfin and Emby

    /**
 * With an API key, the probe must hit `/System/Info`. The AUTHENTICATED endpoint.
 *
 * `/System/Info/Public` looks like the probe, but probed live on 2026-08-06 that endpoint answers
 * 200 with no key, a good key AND a deliberately wrong key on both servers, so it would report
 * "Connected" for a connection whose key is wrong. `/System/Info` answers 401 for a bad key, so one
 * call proves reachability and the credential together.
 */
    public function testProbesMediaServerAuthenticatedInfoWhenAKeyIsGiven(): void
    {
        $sut = $this->tester($this->client(['ok' => true, 'body' => '{"Version":"10.11.11","ServerName":"Home"}']));

        $result = $sut->test(['type' => 'jellyfin', 'address' => 'box', 'port' => 8096, 'api_key' => 'k']);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame('http://box:8096/System/Info', $this->requestedUrl);
        self::assertSame('Connected to Jellyfin 10.11.11 (Home).', $result->getValue()->message);
        // Jellyfin 12.0 removed `X-Emby-Token`, so without the Authorization scheme this
        // probe would report every valid key as rejected; pre-12 and Emby still read the
        // legacy header (see \App\Connections\Jellyfin\Support\JellyfinFamilyAuth).
        self::assertContains('Authorization: MediaBrowser Token="k"', $this->requestedHeaders);
        self::assertContains('X-Emby-Token: k', $this->requestedHeaders);
    }

    /** Emby speaks the same API on the same paths. Only the label differs. */
    public function testEmbyUsesTheSameProbeAsJellyfin(): void
    {
        $sut = $this->tester($this->client(['ok' => true, 'body' => '{"Version":"4.9.5.0","ServerName":"Emby"}']));

        $result = $sut->test(['type' => 'emby', 'address' => 'box', 'port' => 8097, 'api_key' => 'k']);

        self::assertTrue($result->isSuccess());
        self::assertSame('http://box:8097/System/Info', $this->requestedUrl);
        self::assertSame('Connected to Emby 4.9.5.0 (Emby).', $result->getValue()->message);
    }

    /**
 * Without a key there is nothing to validate, so it falls back to the public banner
 *. And says the credential is unverified rather than implying the connection works.
 */
    public function testFallsBackToPublicInfoAndSaysSoWhenNoKeyIsGiven(): void
    {
        $sut = $this->tester($this->client(['ok' => true, 'body' => '{"Version":"10.11.11"}']));

        $result = $sut->test(['type' => 'jellyfin', 'address' => 'box', 'port' => 8096]);

        self::assertTrue($result->isSuccess());
        self::assertSame('http://box:8096/System/Info/Public', $this->requestedUrl);
        self::assertStringContainsString('unverified', $result->getValue()->message);
        // No key must mean NO credential header at all. An empty token would turn the
        // honest "unverified" banner probe into a 401 reported as a broken connection.
        self::assertSame(['Accept: application/json'], $this->requestedHeaders);
    }

    public function testMediaServerRejectedKeyIsReportedAsAnAuthFailure(): void
    {
        $sut = $this->tester($this->client(['ok' => false, 'status' => 401, 'error' => 'Unauthorized']));

        $result = $sut->test(['type' => 'emby', 'address' => 'box', 'port' => 8097, 'api_key' => 'wrong']);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('refused the API key', $result->getMessage());
    }

    public function testMediaServerUnreachableIsNotReportedAsAnAuthFailure(): void
    {
        $sut = $this->tester($this->client(['ok' => false, 'status' => 0, 'error' => 'Connection refused', 'errno' => CURLE_COULDNT_CONNECT]));

        $result = $sut->test(['type' => 'jellyfin', 'address' => 'box', 'port' => 8096, 'api_key' => 'k']);

        self::assertTrue($result->isFailure());
        self::assertSame('Jellyfin did not answer at box:8096; nothing is accepting connections there.', $result->getMessage());
    }

    /** Every media-server type the config accepts must be testable. No silent default branch. */
    public function testEveryMediaServerTypeIsDispatched(): void
    {
        foreach (\App\MediaServer\MediaServerService::cases() as $service) {
            $sut = $this->tester($this->client(['ok' => true, 'body' => '{"Version":"1","MediaContainer":{"version":"1"}}']));
            $result = $sut->test(['type' => $service->value, 'address' => 'box', 'port' => 1234, 'api_key' => 'k']);

            self::assertTrue($result->isSuccess(), $service->value . ' must be dispatched: ' . $result->getMessage());
            self::assertStringNotContainsString('Unsupported connection type', $result->getMessage());
        }
    }
}
